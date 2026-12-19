<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\CrmActivityResource;
use App\Models\Client;
use App\Models\CrmActivity;
use App\Models\Lead;
use App\Services\Leads\SalesRhythm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Middleware\PermissionMiddleware;

/**
 * CRM stage 1: contact history and follow-ups on leads and clients.
 *
 * No permissions of its own: an activity on a lead needs the Leads
 * permissions (view: menu/list, write: edit), one on a client the Clients
 * permissions -- whoever may see or edit the lead/client may see or log
 * its contact history.
 */
class CrmActivityController extends Controller implements HasMiddleware
{
    private const LEAD_VIEW = ['leads-menu', 'leads-list', 'leads-edit', 'leads-delete'];

    private const CLIENT_VIEW = ['clients-menu', 'clients-list', 'clients-create', 'clients-edit', 'clients-delete'];

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using([implode('|', [...self::LEAD_VIEW, ...self::CLIENT_VIEW, 'widget-follow-ups'])]), only: ['followUps']),
        ];
    }

    /** History of one lead, or of one client (including the lead(s) it came from). */
    public function index(Request $request)
    {
        $data = $request->validate([
            'lead_id' => ['required_without:client_id', 'nullable', 'integer'],
            'client_id' => ['required_without:lead_id', 'nullable', 'integer'],
        ]);

        if (! empty($data['lead_id'])) {
            $lead = Lead::find($data['lead_id']);
            if (! $lead) {
                return ResponseHelper::jsonResponse(false, 'Lead Not Found', null, 404);
            }
            if (! $this->canView('lead')) {
                return $this->forbidden();
            }
            $query = CrmActivity::where('lead_id', $lead->id);
        } else {
            $client = Client::find($data['client_id']);
            if (! $client) {
                return ResponseHelper::jsonResponse(false, 'Client Not Found', null, 404);
            }
            if (! $this->canView('client')) {
                return $this->forbidden();
            }
            $query = $this->clientScope(CrmActivity::query(), $client->id);
        }

        $activities = $query->with(['lead:id,name,phone,contact_name,contact_phone,client_id', 'client:id,name,pic_name,pic_phone', 'creator:id,name'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        return ResponseHelper::jsonResponse(true, 'Activities Retrieved Successfully', CrmActivityResource::collection($activities), 200);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'lead_id' => ['required_without:client_id', 'nullable', 'integer', 'exists:leads,id', 'prohibits:client_id'],
            'client_id' => ['required_without:lead_id', 'nullable', 'integer', 'exists:clients,id'],
            ...$this->fieldRules(),
            // Logging the result of a follow-up closes the subject's earlier
            // open follow-ups (on by default; the form can switch it off).
            'close_previous' => ['sometimes', 'boolean'],
            // A lead contact without a follow-up date gets the next step of
            // the follow-up sequence (on by default; see SalesRhythm).
            'auto_follow_up' => ['sometimes', 'boolean'],
        ], $this->messages());

        $subject = ! empty($data['lead_id']) ? 'lead' : 'client';
        if (! $this->canWrite($subject)) {
            return $this->forbidden();
        }

        $activity = DB::transaction(function () use ($data, $subject) {
            if ($data['close_previous'] ?? true) {
                $open = CrmActivity::openFollowUp();
                $subject === 'lead'
                    ? $open->where('lead_id', $data['lead_id'])
                    : $this->clientScope($open, (int) $data['client_id']);
                $open->update(['follow_up_done_at' => now()]);
            }

            $activity = CrmActivity::create([
                'lead_id' => $subject === 'lead' ? $data['lead_id'] : null,
                'client_id' => $subject === 'client' ? $data['client_id'] : null,
                'type' => $data['type'],
                'occurred_at' => isset($data['occurred_at']) ? $this->moment($data['occurred_at']) : now(),
                'notes' => $data['notes'] ?? null,
                'follow_up_at' => isset($data['follow_up_at']) ? $this->moment($data['follow_up_at']) : null,
                'follow_up_note' => $data['follow_up_note'] ?? null,
                'created_by' => Auth::id(),
            ]);

            // First real contact with a new lead moves it to "Contacted".
            if ($subject === 'lead' && $activity->type !== 'note') {
                $lead = Lead::find($activity->lead_id);
                if ($lead && $lead->status === 'new') {
                    $lead->update(['status' => 'contacted']);
                }
                if ($lead && ! $activity->follow_up_at && ($data['auto_follow_up'] ?? true) && ($next = SalesRhythm::nextStep($lead))) {
                    $activity->update(['follow_up_at' => $next['at'], 'follow_up_note' => $activity->follow_up_note ?: $next['note']]);
                }
            }

            return $activity;
        });

        $activity->load(['lead:id,name,phone,contact_name,contact_phone,client_id,status,status_changed_at', 'client:id,name,pic_name,pic_phone', 'creator:id,name']);

        return ResponseHelper::jsonResponse(true, 'Aktivitas dicatat', new CrmActivityResource($activity), 201);
    }

    public function update(Request $request, string $id)
    {
        $activity = CrmActivity::find($id);
        if (! $activity) {
            return ResponseHelper::jsonResponse(false, 'Activity Not Found', null, 404);
        }
        if (! $this->canWrite($activity->lead_id ? 'lead' : 'client')) {
            return $this->forbidden();
        }

        $data = $request->validate($this->fieldRules(), $this->messages());

        $activity->fill([
            'type' => $data['type'],
            'notes' => $data['notes'] ?? null,
            'follow_up_note' => $data['follow_up_note'] ?? null,
        ]);
        if (! empty($data['occurred_at'])) {
            $activity->occurred_at = $this->moment($data['occurred_at']);
        }
        $followUp = isset($data['follow_up_at']) ? $this->moment($data['follow_up_at']) : null;
        if (! $this->sameMoment($activity->follow_up_at, $followUp)) {
            // A new date is a new reminder: open again and notify again.
            $activity->follow_up_at = $followUp;
            $activity->follow_up_done_at = null;
            $activity->follow_up_notified_at = null;
        }
        $activity->save();
        $activity->load(['lead:id,name,phone,contact_name,contact_phone,client_id', 'client:id,name,pic_name,pic_phone', 'creator:id,name']);

        return ResponseHelper::jsonResponse(true, 'Aktivitas diperbarui', new CrmActivityResource($activity), 200);
    }

    public function destroy(string $id)
    {
        $activity = CrmActivity::find($id);
        if (! $activity) {
            return ResponseHelper::jsonResponse(false, 'Activity Not Found', null, 404);
        }
        if (! $this->canWrite($activity->lead_id ? 'lead' : 'client')) {
            return $this->forbidden();
        }
        $activity->delete();

        return ResponseHelper::jsonResponse(true, 'Aktivitas dihapus', null, 200);
    }

    /** Mark a follow-up done (or open it again with done=false). */
    public function completeFollowUp(Request $request, string $id)
    {
        $data = $request->validate(['done' => ['sometimes', 'boolean']]);

        $activity = CrmActivity::find($id);
        if (! $activity || ! $activity->follow_up_at) {
            return ResponseHelper::jsonResponse(false, 'Follow-up Not Found', null, 404);
        }
        if (! $this->canWrite($activity->lead_id ? 'lead' : 'client')) {
            return $this->forbidden();
        }

        $activity->update(['follow_up_done_at' => ($data['done'] ?? true) ? now() : null]);
        $activity->load(['lead:id,name,phone,contact_name,contact_phone,client_id', 'client:id,name,pic_name,pic_phone', 'creator:id,name']);

        return ResponseHelper::jsonResponse(true, 'Follow-up diperbarui', new CrmActivityResource($activity), 200);
    }

    /**
     * Every open follow-up the user may see, soonest first, with counts per
     * bucket (overdue / today / upcoming, in office time).
     */
    public function followUps(Request $request)
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:500']]);

        $leads = $this->canView('lead');
        $clients = $this->canView('client');

        $query = CrmActivity::openFollowUp()->where(function (Builder $q) use ($leads, $clients) {
            $q->whereRaw('1 = 0');
            if ($leads) {
                $q->orWhereHas('lead'); // a deleted lead's follow-ups drop out
            }
            if ($clients) {
                $q->orWhereHas('client');
            }
        });

        [$todayStart, $todayEnd] = $this->todayBounds();
        $counts = [
            'overdue' => (clone $query)->where('follow_up_at', '<', $todayStart)->count(),
            'today' => (clone $query)->whereBetween('follow_up_at', [$todayStart, $todayEnd])->count(),
            'upcoming' => (clone $query)->where('follow_up_at', '>', $todayEnd)->count(),
        ];

        $items = $query->with(['lead:id,name,phone,contact_name,contact_phone,client_id,status', 'client:id,name,pic_name,pic_phone', 'creator:id,name'])
            ->orderBy('follow_up_at')
            ->limit((int) $request->input('limit', 200))
            ->get();

        return ResponseHelper::jsonResponse(true, 'Follow-ups Retrieved Successfully', [
            'counts' => $counts,
            'items' => CrmActivityResource::collection($items),
        ], 200);
    }

    // ---------------------------------------------------------------------

    private function fieldRules(): array
    {
        return [
            'type' => ['required', Rule::in(CrmActivity::TYPES)],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'required_if:type,note', 'string', 'max:5000'],
            'follow_up_at' => ['nullable', 'date'],
            'follow_up_note' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function messages(): array
    {
        return [
            'notes.required_if' => 'Catatan wajib diisi.',
            'lead_id.prohibits' => 'Pilih lead atau klien, bukan keduanya.',
        ];
    }

    /** A client's own activities plus those of the lead(s) converted into it. */
    private function clientScope(Builder $query, int $clientId): Builder
    {
        return $query->where(function (Builder $q) use ($clientId) {
            $q->where('client_id', $clientId)
                ->orWhereIn('lead_id', Lead::select('id')->where('client_id', $clientId));
        });
    }

    private function canView(string $subject): bool
    {
        $user = Auth::user();

        return collect($subject === 'lead' ? self::LEAD_VIEW : self::CLIENT_VIEW)->contains(fn ($p) => $user->can($p));
    }

    private function canWrite(string $subject): bool
    {
        return Auth::user()->can($subject === 'lead' ? 'leads-edit' : 'clients-edit');
    }

    private function forbidden()
    {
        return ResponseHelper::jsonResponse(false, 'Anda tidak punya akses untuk aktivitas ini.', null, 403);
    }

    /** Start and end of today in office time, as UTC moments. */
    private function todayBounds(): array
    {
        $now = now(CrmActivity::TIMEZONE);

        return [$now->copy()->startOfDay()->utc(), $now->copy()->endOfDay()->utc()];
    }

    /**
     * Stored as UTC: Eloquent writes a date's wall-clock time as is, so a
     * "+07:00" value has to be converted first or it lands 7 hours off.
     */
    private function moment(string $value): Carbon
    {
        return Carbon::parse($value)->utc();
    }

    private function sameMoment(?Carbon $a, ?Carbon $b): bool
    {
        if (! $a || ! $b) {
            return ! $a && ! $b;
        }

        return $a->getTimestamp() === $b->getTimestamp();
    }
}
