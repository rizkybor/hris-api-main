<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Jobs\RunLeadSearchJob;
use App\Jobs\RunSerperSearchJob;
use App\Models\LeadCategory;
use App\Models\LeadFinderSetting;
use App\Models\LeadLocation;
use App\Models\LeadSearchRun;
use App\Services\Leads\ApifyService;
use App\Services\Leads\SerperService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;

class LeadSearchController extends Controller implements HasMiddleware
{
    /** provider => niche of the categories/locations it searches. */
    private const NICHE_BY_PROVIDER = ['apify' => 'sme', 'serper' => 'b2b'];

    public function __construct(private ApifyService $apify, private SerperService $serper) {}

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

    /** What a new run would do + free credit/quota left + the run in progress (for polling), per provider. */
    public function overview()
    {
        try {
            $maxPlaces = LeadFinderSetting::maxPlacesPerSearch();
            $smeCategories = LeadCategory::where('niche', 'sme')->where('is_active', true)->count();
            $smeLocations = LeadLocation::where('niche', 'sme')->where('is_active', true)->count();
            $b2bCategories = LeadCategory::where('niche', 'b2b')->where('is_active', true)->count();
            $b2bLocations = LeadLocation::where('niche', 'b2b')->where('is_active', true)->count();

            return ResponseHelper::jsonResponse(true, 'Lead Search Overview Retrieved Successfully', [
                'apify' => [
                    'configured' => $this->apify->isConfigured(),
                    'credit' => $this->apify->isConfigured() ? $this->apify->credit() : null,
                    'active_categories' => $smeCategories,
                    'active_locations' => $smeLocations,
                    'queries_total' => $smeCategories * $smeLocations,
                    'max_places_per_search' => $maxPlaces,
                    'max_places_total' => $smeCategories * $smeLocations * $maxPlaces,
                ],
                'serper' => [
                    'configured' => $this->serper->isConfigured(),
                    'usage' => $this->serper->isConfigured() ? $this->serper->usageSummary() : null,
                    'active_categories' => $b2bCategories,
                    'active_locations' => $b2bLocations,
                    'queries_total' => $b2bCategories * $b2bLocations,
                ],
                'active_run' => LeadSearchRun::whereIn('status', LeadSearchRun::ACTIVE_STATUSES)->latest('id')->first()?->makeHidden('queries'),
            ], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Internal Server Error: '.$e->getMessage(), null, 500);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'provider' => 'nullable|string|in:apify,serper',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer',
            'location_ids' => 'nullable|array',
            'location_ids.*' => 'integer',
            'limit' => 'nullable|integer|min:1|max:1000',
        ]);

        $provider = $validated['provider'] ?? 'apify';
        $niche = self::NICHE_BY_PROVIDER[$provider];

        if ($provider === 'serper' ? ! $this->serper->isConfigured() : ! $this->apify->isConfigured()) {
            $where = $provider === 'serper' ? 'Serper API key' : 'Token Apify';

            return ResponseHelper::jsonResponse(false, "{$where} belum diisi. Isi di Pencarian & Pengaturan.", null, 422);
        }
        if (LeadSearchRun::whereIn('status', LeadSearchRun::ACTIVE_STATUSES)->exists()) {
            return ResponseHelper::jsonResponse(false, 'Masih ada pencarian yang berjalan. Tunggu selesai atau batalkan dulu.', null, 409);
        }

        $categories = LeadCategory::where('niche', $niche)->where('is_active', true)
            ->when($validated['category_ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))->get();
        $locations = LeadLocation::where('niche', $niche)->where('is_active', true)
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
                'provider' => $provider,
                'queries' => $queries,
                'queries_total' => count($queries),
                'max_places_per_search' => $provider === 'serper' ? 0 : LeadFinderSetting::maxPlacesPerSearch(),
                'started_by' => $request->user()?->id,
            ]);
            LeadController::dispatchInBackground(
                $provider === 'serper' ? new RunSerperSearchJob($run->id) : new RunLeadSearchJob($run->id)
            );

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
