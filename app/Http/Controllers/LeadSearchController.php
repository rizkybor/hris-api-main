<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Jobs\RunLeadSearchJob;
use App\Models\LeadCategory;
use App\Models\LeadFinderSetting;
use App\Models\LeadLocation;
use App\Models\LeadSearchRun;
use App\Services\Leads\ApifyService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;

class LeadSearchController extends Controller implements HasMiddleware
{
    public function __construct(private ApifyService $apify) {}

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['leads-search|leads-setting']), only: ['index', 'overview']),
            new Middleware(PermissionMiddleware::using(['leads-search']), only: ['store', 'cancel']),
        ];
    }

    /** Search history (latest first). */
    public function index()
    {
        try {
            $runs = LeadSearchRun::with('starter:id,name')->latest('id')->limit(20)->get()
                ->map(fn ($run) => collect($run->toArray())->except('queries'));

            return ResponseHelper::jsonResponse(true, 'Lead Search Runs Retrieved Successfully', $runs, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    /** What a new run would do + free credit left + the run in progress (for polling). */
    public function overview()
    {
        try {
            $categories = LeadCategory::where('is_active', true)->count();
            $locations = LeadLocation::where('is_active', true)->count();
            $maxPlaces = LeadFinderSetting::maxPlacesPerSearch();

            return ResponseHelper::jsonResponse(true, 'Lead Search Overview Retrieved Successfully', [
                'configured' => $this->apify->isConfigured(),
                'credit' => $this->apify->isConfigured() ? $this->apify->credit() : null,
                'active_categories' => $categories,
                'active_locations' => $locations,
                'queries_total' => $categories * $locations,
                'max_places_per_search' => $maxPlaces,
                'max_places_total' => $categories * $locations * $maxPlaces,
                'active_run' => LeadSearchRun::whereIn('status', LeadSearchRun::ACTIVE_STATUSES)->latest('id')->first()?->makeHidden('queries'),
            ], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer',
            'location_ids' => 'nullable|array',
            'location_ids.*' => 'integer',
            'limit' => 'nullable|integer|min:1|max:1000',
        ]);

        if (! $this->apify->isConfigured()) {
            return ResponseHelper::jsonResponse(false, 'Token Apify belum diisi. Isi di Pencarian & Pengaturan.', null, 422);
        }
        if (LeadSearchRun::whereIn('status', LeadSearchRun::ACTIVE_STATUSES)->exists()) {
            return ResponseHelper::jsonResponse(false, 'Masih ada pencarian yang berjalan. Tunggu selesai atau batalkan dulu.', null, 409);
        }

        $categories = LeadCategory::where('is_active', true)
            ->when($validated['category_ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))->get();
        $locations = LeadLocation::where('is_active', true)
            ->when($validated['location_ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))->get();

        $queries = [];
        foreach ($locations as $loc) {
            foreach ($categories as $cat) {
                $queries[] = ['text' => "{$cat->keyword} di {$loc->name}", 'category' => $cat->label, 'location' => $loc->name];
            }
        }
        if (! empty($validated['limit'])) {
            $queries = array_slice($queries, 0, $validated['limit']);
        }
        if (empty($queries)) {
            return ResponseHelper::jsonResponse(false, 'Tidak ada kategori/area aktif untuk dicari.', null, 422);
        }

        try {
            $run = LeadSearchRun::create([
                'status' => 'queued',
                'queries' => $queries,
                'queries_total' => count($queries),
                'max_places_per_search' => LeadFinderSetting::maxPlacesPerSearch(),
                'started_by' => $request->user()?->id,
            ]);
            LeadController::dispatchInBackground(new RunLeadSearchJob($run->id));

            return ResponseHelper::jsonResponse(true, 'Pencarian leads dimulai', $run->fresh()->makeHidden('queries'), 201);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function cancel(string $id)
    {
        $run = LeadSearchRun::find($id);
        if (! $run) {
            return ResponseHelper::jsonResponse(false, 'Lead Search Run Not Found', null, 404);
        }
        if (! in_array($run->status, LeadSearchRun::ACTIVE_STATUSES, true)) {
            return ResponseHelper::jsonResponse(false, 'Pencarian ini sudah tidak berjalan.', null, 422);
        }
        $run->update(['status' => 'stopped', 'message' => 'Dibatalkan dari backoffice.', 'finished_at' => now()]);

        return ResponseHelper::jsonResponse(true, 'Pencarian dibatalkan', $run->makeHidden('queries'), 200);
    }
}
