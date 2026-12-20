<?php

namespace App\Http\Controllers;

use App\Exports\Leads\LeadsExport;
use App\Exports\Leads\LeadTemplateExport;
use App\Helpers\ResponseHelper;
use App\Http\Resources\LeadResource;
use App\Http\Resources\PaginateResource;
use App\Interfaces\LeadRepositoryInterface;
use App\Jobs\FindLeadEmailsJob;
use App\Models\Lead;
use App\Repositories\LeadRepository;
use App\Services\Leads\LeadCsvImportService;
use App\Services\Leads\SalesRhythm;
use App\Support\WebsitePlatform;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Permission\Middleware\PermissionMiddleware;

class LeadController extends Controller implements HasMiddleware
{
    public function __construct(private LeadRepositoryInterface $leadRepository) {}

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['leads-menu|leads-list|leads-edit|leads-delete']), only: ['getAllPaginated', 'show', 'filterOptions', 'report', 'export', 'weeklyProgress']),
            new Middleware(PermissionMiddleware::using(['leads-edit']), only: ['store', 'update', 'bulkUpdate', 'bulkScheduleFollowUps']),
            new Middleware(PermissionMiddleware::using(['leads-delete']), only: ['destroy', 'bulkDelete', 'deleteAll']),
            new Middleware(PermissionMiddleware::using(['leads-convert']), only: ['convertToClient']),
            new Middleware(PermissionMiddleware::using(['leads-search']), only: ['importCsv', 'findEmails', 'importTemplate']),
        ];
    }

    public function getAllPaginated(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string',
            'row_per_page' => 'required|integer|min:1|max:200',
            'status' => ['nullable', Rule::in(Lead::STATUSES)],
            'category' => 'nullable|string',
            'location' => 'nullable|string',
            'source' => 'nullable|string|max:50',
            'lost_reason' => 'nullable|string|max:50',
            'has_website' => 'nullable|in:0,1,true,false',
            'has_email' => 'nullable|in:0,1,true,false',
            'new_days' => 'nullable|integer|min:1|max:365',
            'sort_by' => ['nullable', Rule::in(LeadRepository::SORT_FIELDS)],
            'sort_dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        try {
            $leads = $this->leadRepository->getAllPaginated($filters, (int) $filters['row_per_page']);

            return ResponseHelper::jsonResponse(true, 'Leads Retrieved Successfully', PaginateResource::make($leads, LeadResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /** Excel of the leads the list shows (same filters and order), or only the selected ones. */
    public function export(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string',
            'status' => ['nullable', Rule::in(Lead::STATUSES)],
            'category' => 'nullable|string',
            'location' => 'nullable|string',
            'source' => 'nullable|string|max:50',
            'lost_reason' => 'nullable|string|max:50',
            'has_website' => 'nullable|in:0,1,true,false',
            'has_email' => 'nullable|in:0,1,true,false',
            'new_days' => 'nullable|integer|min:1|max:365',
            'sort_by' => ['nullable', Rule::in(LeadRepository::SORT_FIELDS)],
            'sort_dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'ids' => 'nullable|array|max:5000',
            'ids.*' => 'integer',
        ]);

        try {
            $filename = 'leads-'.now('Asia/Jakarta')->format('Ymd-Hi').'.xlsx';

            return Excel::download(new LeadsExport($this->leadRepository->filteredQuery($filters)), $filename);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /** Empty Excel to fill by hand and upload (with a dropdown for the follow-up status). */
    public function importTemplate()
    {
        return Excel::download(new LeadTemplateExport, 'template-leads.xlsx');
    }

    public function filterOptions()
    {
        try {
            return ResponseHelper::jsonResponse(true, 'Lead Filter Options Retrieved Successfully', $this->leadRepository->filterOptions(), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function show(string $id)
    {
        try {
            return ResponseHelper::jsonResponse(true, 'Lead Retrieved Successfully', new LeadResource($this->leadRepository->getById($id)), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Lead Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /**
     * A lead typed in by sales: someone who sent an Instagram DM or a
     * WhatsApp, a referral, a contact met at an event. Someone already in
     * the list (same phone or email) is returned with 409 instead, unless
     * `force` says it is really someone else.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            ...$this->editableRules(),
            'name' => ['required', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(Lead::STATUSES)],
            'website' => ['nullable', 'url:http,https', 'max:500'],
            'force' => ['sometimes', 'boolean'],
        ]);

        // Checked on the contact person's and the business' phone/email.
        $existing = empty($data['force'])
            ? (Lead::findByContact($data['contact_phone'] ?? null, $data['contact_email'] ?? null) ?? Lead::findByContact($data['phone'] ?? null, $data['email'] ?? null))
            : null;
        if ($existing) {
            return ResponseHelper::jsonResponse(false, "Sudah ada lead dengan nomor/email ini: {$existing->name}", new LeadResource($existing->load('client:id,name')), 409);
        }

        try {
            $website = $data['website'] ?? null;
            $lead = Lead::create([
                ...collect($data)->except(['force'])->all(),
                ...$this->withEmailSource(['email' => $data['email'] ?? null]),
                'place_id' => 'added-'.Str::lower(Str::random(24)),
                'status' => $data['status'] ?? 'new',
                'source' => $data['source'] ?? 'other',
                'has_website' => WebsitePlatform::countsAsWebsite($website),
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);

            return ResponseHelper::jsonResponse(true, 'Lead Created Successfully', new LeadResource($lead->fresh('client:id,name')), 201);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function update(Request $request, string $id)
    {
        $data = $this->withEmailSource($request->validate($this->editableRules()));

        try {
            return ResponseHelper::jsonResponse(true, 'Lead Updated Successfully', new LeadResource($this->leadRepository->update($id, $data)), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Lead Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            $this->leadRepository->delete($id);

            return ResponseHelper::jsonResponse(true, 'Lead Deleted Successfully', null, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Lead Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function bulkUpdate(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
            'data' => 'required|array|min:1',
        ]);
        $data = validator($validated['data'], collect($this->editableRules())->except(['email', 'name', 'phone', 'qualification', 'qualification.*', 'contact_name', 'contact_role', 'contact_phone', 'contact_email', 'contact_linkedin'])->all())->validate();

        try {
            $count = $this->leadRepository->bulkUpdate($validated['ids'], $data);

            return ResponseHelper::jsonResponse(true, "{$count} lead diperbarui", ['updated' => $count], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /** Schedule the due follow-up step for selected "Sudah dihubungi" leads that have none. */
    public function bulkScheduleFollowUps(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
        ]);
        if (! SalesRhythm::cadence()) {
            return ResponseHelper::jsonResponse(false, 'Urutan follow-up masih kosong. Isi dulu di Pencarian & Pengaturan › Ritme penjualan.', null, 422);
        }

        try {
            $result = SalesRhythm::scheduleMissing($validated['ids'], Auth::id());

            return ResponseHelper::jsonResponse(true, "{$result['scheduled']} follow-up dijadwalkan", $result, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function bulkDelete(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
        ]);

        try {
            $count = $this->leadRepository->bulkDelete($validated['ids']);

            return ResponseHelper::jsonResponse(true, "{$count} lead dihapus", ['deleted' => $count], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /**
     * Wipe all leads, e.g. before uploading a fresh CSV. The caller must
     * send confirm = "HAPUS SEMUA" so it can't happen by accident.
     */
    public function deleteAll(Request $request)
    {
        $request->validate(['confirm' => 'required|in:HAPUS SEMUA']);

        try {
            $count = $this->leadRepository->deleteAll();

            return ResponseHelper::jsonResponse(true, "{$count} lead dihapus permanen", ['deleted' => $count], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /** This week's contacts, follow-ups and offers against the weekly targets. */
    public function weeklyProgress()
    {
        return ResponseHelper::jsonResponse(true, 'Weekly Progress Retrieved Successfully', SalesRhythm::weeklyProgress(), 200);
    }

    public function report(Request $request)
    {
        $validated = $request->validate(['days' => 'nullable|integer|min:1|max:365']);

        try {
            $report = $this->leadRepository->getReport((int) ($validated['days'] ?? 7));
            $report['priority'] = LeadResource::collection($report['priority']);
            $report['now_has_website'] = LeadResource::collection($report['now_has_website']);

            return ResponseHelper::jsonResponse(true, 'Lead Report Retrieved Successfully', $report, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function convertToClient(Request $request, string $id)
    {
        // Same rules as ClientStoreRequest's required fields.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'pic_name' => ['required', 'string', 'max:255'],
            'pic_phone' => ['required', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255', 'unique:clients,email'],
            'address' => ['nullable', 'string'],
            'type' => ['nullable', 'string', 'max:100'],
            'field' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $lead = $this->leadRepository->convertToClient($id, $data);

            return ResponseHelper::jsonResponse(true, 'Lead berhasil dijadikan Client', new LeadResource($lead), 201);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Lead Not Found', null, 404);
        } catch (\DomainException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /**
     * Upload the CSV made by the jcd-leads-finder tool (or its Google Sheet
     * export). Leads are matched on place_id, so re-uploading is safe.
     */
    public function importCsv(Request $request, LeadCsvImportService $importer)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx',
                'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/octet-stream'],
            'replace' => ['nullable', 'boolean'],
        ]);
        // Replacing wipes leads; that needs delete permission too.
        if ($request->boolean('replace') && ! $request->user()?->can('leads-delete')) {
            return ResponseHelper::jsonResponse(false, 'Tidak punya izin menghapus leads.', null, 403);
        }

        try {
            // .xlsx (the template or an export) is read as CSV.
            $file = $request->file('file');
            $path = $importer->toCsv($file->getRealPath(), $file->getClientOriginalExtension());
            // Validate the file first, so a broken file never wipes existing leads.
            $importer->assertReadable($path);
            // Bulk import: no per-row activity log entries (they'd only say
            // "created by import" a thousand times and slow the request down).
            $logStatus = app(ActivityLogStatus::class);
            $logStatus->disable();
            try {
                $result = DB::transaction(function () use ($request, $importer, $path) {
                    $deleted = $request->boolean('replace') ? $this->leadRepository->deleteAll() : 0;

                    return ['replaced' => $deleted] + $importer->import($path);
                });
            } finally {
                $logStatus->enable();
            }
            // Look for emails on the new leads' websites, never inside this request.
            $result['email_scan_queued'] = FindLeadEmailsJob::pendingQuery()->exists();
            if ($result['email_scan_queued']) {
                self::dispatchInBackground(new FindLeadEmailsJob);
            }

            return ResponseHelper::jsonResponse(true, "{$result['new']} lead baru, {$result['updated']} diperbarui", $result, 200);
        } catch (\RuntimeException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /**
     * Scan lead websites for a contact email (background job). With ids: only
     * those leads; their earlier "nothing found" scan is retried.
     */
    public function findEmails(Request $request)
    {
        $validated = $request->validate(['ids' => 'nullable|array|max:500', 'ids.*' => 'integer']);
        $ids = $validated['ids'] ?? null;

        if ($ids) {
            Lead::whereIn('id', $ids)->whereNull('email')->update(['email_checked_at' => null]);
        }
        $pending = FindLeadEmailsJob::pendingQuery($ids)->count();
        if ($pending > 0) {
            self::dispatchInBackground(new FindLeadEmailsJob($ids));
        }

        return ResponseHelper::jsonResponse(true, "{$pending} website akan dicek", ['queued' => $pending], 200);
    }

    /**
     * Queue a long job. With QUEUE_CONNECTION=sync a plain dispatch would run
     * it inside the HTTP request (minutes of website/Apify calls -> gateway
     * timeout), so it runs after the response is sent instead.
     */
    public static function dispatchInBackground(object $job): void
    {
        config('queue.default') === 'sync' ? dispatch($job)->afterResponse() : dispatch($job);
    }

    /** A hand-typed email is marked manual; clearing it resets the source. */
    private function withEmailSource(array $data): array
    {
        if (array_key_exists('email', $data)) {
            $data['email_source'] = filled($data['email']) ? 'manual' : null;
        }

        return $data;
    }

    /** Fields sales may edit (scraped fields are refreshed by search runs). */
    private function editableRules(): array
    {
        return [
            'status' => ['sometimes', 'required', Rule::in(Lead::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'qualification' => ['sometimes', 'nullable', 'array:'.implode(',', Lead::QUALIFICATION)],
            'qualification.*' => ['boolean'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:255'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_role' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'contact_linkedin' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
            // Suggestion lists in the form, but any short text is fine.
            'source' => ['sometimes', 'nullable', 'string', 'max:50'],
            'lost_reason' => ['sometimes', 'nullable', 'string', 'max:50'],
            'lost_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
