<?php

namespace App\Repositories;

use App\Interfaces\ClientRepositoryInterface;
use App\Interfaces\LeadRepositoryInterface;
use App\Models\Lead;
use App\Models\LeadFinderSetting;
use App\Services\Leads\LeadMessageTemplates;
use App\Support\WebsitePlatform;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeadRepository implements LeadRepositoryInterface
{
    public const SORT_FIELDS = ['name', 'review_count', 'rating', 'first_seen_at', 'last_seen_at', 'status'];

    public function __construct(private ClientRepositoryInterface $clientRepository) {}

    public function getAllPaginated(array $filters, int $rowPerPage)
    {
        return $this->filteredQuery($filters)->paginate($rowPerPage);
    }

    /**
     * The list's query for the given filters and sort, also used by the
     * Excel export so it holds exactly what the list shows. `ids` limits it
     * to selected leads.
     */
    public function filteredQuery(array $filters)
    {
        $query = Lead::query()->with('client:id,name');

        if (! empty($filters['ids'])) {
            $query->whereIn('id', $filters['ids']);
        }

        if (! empty($filters['search'])) {
            $query->search($filters['search']);
        }
        foreach (['status', 'category', 'location', 'source', 'lost_reason'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if (isset($filters['has_website']) && $filters['has_website'] !== '') {
            $query->where('has_website', filter_var($filters['has_website'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['has_email']) && $filters['has_email'] !== '') {
            filter_var($filters['has_email'], FILTER_VALIDATE_BOOLEAN) ? $query->whereNotNull('email') : $query->whereNull('email');
        }
        if (! empty($filters['new_days'])) {
            $query->where('first_seen_at', '>=', now()->subDays((int) $filters['new_days']));
        }

        $sortBy = $filters['sort_by'] ?? null;
        if ($sortBy && in_array($sortBy, self::SORT_FIELDS, true)) {
            $query->orderBy($sortBy, $filters['sort_dir'] ?? 'desc');
        } else {
            // Default = sales priority (Leads settings): leads matching the
            // priority rule first, then most reviewed.
            $this->orderByPriority($query, LeadFinderSetting::priorityRule());
            $query->orderByDesc('review_count');
        }

        return $query->orderBy('id');
    }

    public function getById(string $id)
    {
        return Lead::with('client:id,name')->findOrFail($id);
    }

    public function update(string $id, array $data)
    {
        $lead = Lead::findOrFail($id);
        $lead->update($data);

        return $lead->fresh('client:id,name');
    }

    public function delete(string $id)
    {
        return Lead::findOrFail($id)->delete();
    }

    public function bulkUpdate(array $ids, array $data): int
    {
        // Per model (not a mass query update) so the activity log records
        // every status change.
        $count = 0;
        Lead::whereIn('id', $ids)->each(function (Lead $lead) use ($data, &$count) {
            $lead->update($data);
            $count++;
        });

        return $count;
    }

    public function bulkDelete(array $ids): int
    {
        $count = 0;
        Lead::whereIn('id', $ids)->each(function (Lead $lead) use (&$count) {
            $lead->delete();
            $count++;
        });

        return $count;
    }

    public function deleteAll(): int
    {
        $count = Lead::count();
        Lead::withTrashed()->forceDelete();

        return $count;
    }

    public function filterOptions(): array
    {
        return [
            'statuses' => Lead::STATUSES,
            'categories' => Lead::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            'locations' => Lead::query()->whereNotNull('location')->distinct()->orderBy('location')->pluck('location'),
            // Suggestions first, then any other text sales typed in.
            'sources' => collect(Lead::SOURCES)->merge(Lead::query()->whereNotNull('source')->distinct()->orderBy('source')->pluck('source'))->unique()->values(),
            'lost_reasons' => collect(Lead::LOST_REASONS)->merge(Lead::query()->whereNotNull('lost_reason')->distinct()->orderBy('lost_reason')->pluck('lost_reason'))->unique()->values(),
            // WhatsApp/email text per category, filled in by the list.
            'message_templates' => LeadMessageTemplates::forLeads(),
        ];
    }

    public function getReport(int $days): array
    {
        $since = now()->subDays($days);
        $new = Lead::query()->where('first_seen_at', '>=', $since);

        $countBy = fn ($base, string $column) => (clone $base)
            ->select($column, DB::raw('COUNT(*) as total'))
            ->groupBy($column)->orderByDesc('total')->get()
            ->map(fn ($r) => ['label' => $r->{$column} ?? '-', 'total' => (int) $r->total])->values();

        // Weekly trend of newly found leads, last 8 weeks (bucketed in PHP so
        // it works the same on MySQL and on the sqlite test database).
        $rule = LeadFinderSetting::priorityRule();

        $weeks = collect(range(7, 0))->map(function ($i) {
            $start = now()->startOfWeek()->subWeeks($i);

            return ['start' => $start, 'label' => $start->format('d M'), 'total' => 0, 'no_website' => 0, 'priority' => 0];
        });
        Lead::query()->where('first_seen_at', '>=', $weeks->first()['start'])
            ->get(['first_seen_at', 'has_website', 'phone', 'email'])
            ->each(function ($lead) use (&$weeks, $rule) {
                $weeks = $weeks->map(function ($w) use ($lead, $rule) {
                    if ($lead->first_seen_at->between($w['start'], $w['start']->copy()->endOfWeek())) {
                        $w['total']++;
                        $w['no_website'] += $lead->has_website ? 0 : 1;
                        $w['priority'] += self::matchesPriority($lead, $rule) ? 1 : 0;
                    }

                    return $w;
                });
            });

        $priority = $this->followUpPriority($rule);

        return [
            'days' => $days,
            'summary' => [
                'total' => Lead::count(),
                'no_website' => Lead::where('has_website', false)->count(),
                'new' => (clone $new)->count(),
                'new_no_website' => (clone $new)->where('has_website', false)->count(),
                'new_priority' => $this->wherePriority((clone $new), $rule)->count(),
                'now_has_website' => Lead::where('website_detected_at', '>=', $since)->count(),
                'converted' => Lead::whereNotNull('client_id')->count(),
                'with_email' => Lead::whereNotNull('email')->count(),
            ],
            'by_status' => $countBy(Lead::query(), 'status'),
            'funnel' => $this->funnel($since),
            'by_source' => $this->bySource($since),
            'lost' => $this->lostReasons($since),
            'new_by_category' => $countBy($new, 'category'),
            'new_by_location' => $countBy($new, 'location'),
            'weekly_trend' => $weeks->map(fn ($w) => ['label' => $w['label'], 'total' => $w['total'], 'no_website' => $w['no_website'], 'priority' => $w['priority']])->values(),
            'priority_rule' => $rule,
            'priority' => $priority,
            'now_has_website' => Lead::where('website_detected_at', '>=', $since)->orderByDesc('website_detected_at')->limit(100)->get(),
        ];
    }

    /** Days without contact before a Berkualitas / Penawaran lead counts as going cold. */
    public const STALE_DAYS = 7;

    /**
     * Who to contact next, most valuable first (max 100):
     * 1. Penawaran/Demo, then Berkualitas, quiet for STALE_DAYS+ (closest to a deal, going cold);
     * 2. Tertarik, not qualified yet (find out need, decision maker, budget, timeline);
     * 3. Belum dihubungi matching the priority rule, any age: leads from categories
     *    that bring qualified leads first, then most reviewed.
     * Leads with an open follow-up are left out: they are on the Follow-up page.
     * Each lead carries `priority_reason` {type, days?} for the label.
     */
    private function followUpPriority(array $rule, int $limit = 100): Collection
    {
        $base = fn () => Lead::query()
            ->whereDoesntHave('activities', fn ($q) => $q->whereNotNull('follow_up_at')->whereNull('follow_up_done_at'))
            ->withMax('activities as last_activity_at', 'occurred_at');
        $lastTouch = fn (Lead $lead) => collect([$lead->last_activity_at ? Carbon::parse($lead->last_activity_at) : null, $lead->status_changed_at])->filter()->max();
        $quietDays = fn (Lead $lead) => ($touch = $lastTouch($lead)) ? (int) $touch->diffInDays(now()) : null;

        $stale = $base()->whereIn('status', ['proposal', 'qualified'])->get()
            ->map(function (Lead $lead) use ($quietDays) {
                $days = $quietDays($lead);

                return $days === null || $days >= self::STALE_DAYS
                    ? $lead->setAttribute('priority_reason', ['type' => "stale_{$lead->status}", 'days' => $days])
                    : null;
            })
            ->filter()
            ->sortBy(fn (Lead $l) => [$l->status === 'proposal' ? 0 : 1, -($l->priority_reason['days'] ?? PHP_INT_MAX)])
            ->values();

        $qualify = $base()->where('status', 'interested')->get()
            ->map(fn (Lead $lead) => $lead->setAttribute('priority_reason', ['type' => 'qualify', 'days' => $quietDays($lead)]))
            ->sortByDesc(fn (Lead $l) => $l->priority_reason['days'] ?? PHP_INT_MAX)
            ->values();

        $room = max(0, $limit - $stale->count() - $qualify->count());
        $top = $this->topCategories();
        $fresh = collect();
        if ($room > 0) {
            $query = $this->wherePriority($base()->where('status', 'new'), $rule);
            if ($top) {
                // Leads from the best categories first (CASE keeps their order).
                $cases = collect($top)->values()->map(fn ($c, $i) => 'WHEN LOWER(category) = ? THEN '.$i)->implode(' ');
                $query->orderByRaw("CASE {$cases} ELSE ".count($top).' END', array_map('mb_strtolower', array_values($top)));
            }
            $fresh = $query->orderByDesc('review_count')->orderByDesc('first_seen_at')->limit($room)->get()
                ->map(fn (Lead $lead) => $lead->setAttribute('priority_reason', [
                    'type' => in_array(mb_strtolower((string) $lead->category), array_map('mb_strtolower', $top), true) ? 'top_category' : 'new',
                ]));
        }

        return $stale->concat($qualify)->concat($fresh)->take($limit)->values();
    }

    /**
     * Categories that bring qualified leads at least as often as average
     * (all contacted leads, at least one qualified), best first.
     *
     * @return array<int, string>
     */
    private function topCategories(): array
    {
        $rows = Lead::query()->whereNotNull('contacted_at')->whereNotNull('category')
            ->select('category', DB::raw('COUNT(*) as contacted'), DB::raw('COUNT(qualified_at) as qualified'))
            ->groupBy('category')->get();
        $contacted = $rows->sum('contacted');
        if (! $contacted) {
            return [];
        }
        $average = $rows->sum('qualified') / $contacted;

        return $rows->filter(fn ($r) => $r->qualified > 0 && $r->qualified / $r->contacted >= $average)
            ->sortByDesc(fn ($r) => [$r->qualified / $r->contacted, $r->qualified])
            ->pluck('category')->values()->all();
    }

    /**
     * Lead quality funnel for leads first contacted since $since: how many
     * reached each stage (even if lost later), the step-to-step rate, the
     * median days between stages, and which categories bring qualified leads.
     */
    private function funnel($since): array
    {
        $stages = Lead::FUNNEL;
        $leads = Lead::query()->where('contacted_at', '>=', $since)
            ->get(['id', 'category', 'status', ...array_values($stages)]);

        $reached = fn ($rows, string $column) => $rows->filter(fn ($l) => $l->{$column} !== null)->count();

        $steps = [];
        $previous = null;
        foreach ($stages as $stage => $column) {
            $count = $reached($leads, $column);
            $steps[] = [
                'stage' => $stage,
                'total' => $count,
                // Share of the previous stage that made it here.
                'rate' => $previous === null ? null : ($previous > 0 ? round($count / $previous * 100, 1) : 0.0),
            ];
            $previous = $count;
        }

        $medianDays = function (string $from, string $to) use ($leads): ?float {
            $days = $leads->filter(fn ($l) => $l->{$from} && $l->{$to})
                ->map(fn ($l) => $l->{$from}->diffInHours($l->{$to}) / 24)->sort()->values();
            if ($days->isEmpty()) {
                return null;
            }
            $mid = intdiv($days->count(), 2);

            return round($days->count() % 2 ? $days[$mid] : ($days[$mid - 1] + $days[$mid]) / 2, 1);
        };

        $byCategory = $leads->groupBy(fn ($l) => $l->category ?: '-')
            ->map(fn ($rows, $category) => [
                'label' => $category,
                'contacted' => $rows->count(),
                'qualified' => $reached($rows, 'qualified_at'),
                'deal' => $reached($rows, 'won_at'),
                'rate' => round($reached($rows, 'qualified_at') / $rows->count() * 100, 1),
            ])
            ->sortByDesc(fn ($r) => [$r['qualified'], $r['contacted']])->values();

        return [
            'steps' => $steps,
            'lost' => $leads->where('status', 'not_interested')->count(),
            'qualified_rate' => $leads->count() ? round($reached($leads, 'qualified_at') / $leads->count() * 100, 1) : null,
            'median_days' => [
                'contacted_to_qualified' => $medianDays('contacted_at', 'qualified_at'),
                'qualified_to_deal' => $medianDays('qualified_at', 'won_at'),
            ],
            'by_category' => $byCategory,
        ];
    }

    /**
     * Which sources bring leads that buy: leads found since $since per
     * source, how many were contacted, qualified and closed, and the share
     * of contacted leads that became qualified.
     */
    private function bySource($since): array
    {
        return Lead::query()->where('first_seen_at', '>=', $since)
            ->select('source', DB::raw('COUNT(*) as total'), DB::raw('COUNT(contacted_at) as contacted'),
                DB::raw('COUNT(qualified_at) as qualified'), DB::raw('COUNT(won_at) as deal'))
            ->groupBy('source')->get()
            ->map(fn ($r) => [
                'source' => $r->source,
                'total' => (int) $r->total,
                'contacted' => (int) $r->contacted,
                'qualified' => (int) $r->qualified,
                'deal' => (int) $r->deal,
                'rate' => $r->contacted ? round($r->qualified / $r->contacted * 100, 1) : null,
            ])
            ->sortByDesc(fn ($r) => [$r['deal'], $r['qualified'], $r['total']])->values()->all();
    }

    /**
     * Leads lost since $since: why (reason, null = not filled in) and how
     * far they got first (the last funnel stage reached).
     */
    private function lostReasons($since): array
    {
        $leads = Lead::query()->where('status', 'not_interested')->where('lost_at', '>=', $since)
            ->get(['id', 'lost_reason', ...array_values(Lead::FUNNEL)]);
        $total = $leads->count();
        $stageOf = function (Lead $lead) {
            $stage = 'new';
            foreach (Lead::FUNNEL as $name => $column) {
                if ($lead->{$column}) {
                    $stage = $name;
                }
            }

            return $stage;
        };

        return [
            'total' => $total,
            'without_reason' => $leads->whereNull('lost_reason')->count(),
            'reasons' => $leads->whereNotNull('lost_reason')->groupBy('lost_reason')
                ->map(fn ($rows, $reason) => [
                    'reason' => $reason,
                    'total' => $rows->count(),
                    'share' => round($rows->count() / $total * 100, 1),
                    // Lost after showing interest hurts more than a cold "no".
                    'after_interest' => $rows->filter(fn ($l) => $l->interested_at !== null)->count(),
                ])
                ->sortByDesc('total')->values()->all(),
            'by_stage' => collect(['new', ...array_keys(Lead::FUNNEL)])
                ->map(fn ($stage) => ['stage' => $stage, 'total' => $leads->filter(fn ($l) => $stageOf($l) === $stage)->count()])
                ->filter(fn ($r) => $r['total'] > 0)->values()->all(),
        ];
    }

    /** Only leads matching the priority rule (website any|without|with, contact any|phone|email). */
    private function wherePriority(Builder $query, array $rule): Builder
    {
        if ($rule['website'] !== 'any') {
            $query->where('has_website', $rule['website'] === 'with');
        }
        if ($rule['contact'] === 'phone') {
            $query->whereNotNull('phone')->where('phone', '!=', '');
        } elseif ($rule['contact'] === 'email') {
            $query->whereNotNull('email')->where('email', '!=', '');
        }

        return $query;
    }

    /** Leads matching the priority rule sort first (the rest still follow). */
    private function orderByPriority(Builder $query, array $rule): void
    {
        if ($rule['website'] !== 'any') {
            $query->orderBy('has_website', $rule['website'] === 'with' ? 'desc' : 'asc');
        }
        if ($rule['contact'] !== 'any') {
            $column = $rule['contact'] === 'email' ? 'email' : 'phone';
            $query->orderByRaw("CASE WHEN {$column} IS NULL OR {$column} = '' THEN 1 ELSE 0 END");
        }
    }

    private static function matchesPriority(Lead $lead, array $rule): bool
    {
        return ($rule['website'] === 'any' || $lead->has_website === ($rule['website'] === 'with'))
            && match ($rule['contact']) {
                'phone' => filled($lead->phone),
                'email' => filled($lead->email),
                default => true,
            };
    }

    public function convertToClient(string $id, array $clientData)
    {
        return DB::transaction(function () use ($id, $clientData) {
            $lead = Lead::lockForUpdate()->findOrFail($id);
            if ($lead->client_id) {
                throw new \DomainException('Lead ini sudah dijadikan Client.');
            }

            $client = $this->clientRepository->create($clientData);
            $lead->update(['client_id' => $client->id, 'status' => 'deal']);

            return $lead->fresh('client:id,name');
        });
    }

    public function upsertScraped(array $places, ?string $category, ?string $location): array
    {
        // Bulk upsert (a few queries per 500 rows instead of several per row):
        // a 1,000+ row CSV must finish well inside the web server timeout.
        $now = now();
        $new = 0;
        $updated = 0;
        $rows = [];

        $places = collect($places)->keyBy('place_id')->all(); // last one wins on duplicates
        $existing = Lead::withTrashed()->whereIn('place_id', array_keys($places))->get()->keyBy('place_id');

        foreach ($places as $placeId => $place) {
            $lead = $existing->get($placeId);
            // A deleted lead stays deleted: sales removed it on purpose, a
            // rerun must not bring it back.
            if ($lead?->trashed()) {
                continue;
            }

            $hasWebsite = WebsitePlatform::countsAsWebsite($place['website'] ?? null);
            $row = [
                'place_id' => $placeId,
                'name' => $place['name'],
                'address' => $place['address'] ?? null,
                'phone' => $place['phone'] ?? null,
                'website' => $place['website'] ?? null,
                'rating' => $place['rating'] ?? null,
                'review_count' => (int) ($place['review_count'] ?? 0),
                'business_status' => $place['business_status'] ?? null,
                'maps_url' => $place['maps_url'] ?? null,
                'has_website' => $hasWebsite,
                'last_seen_at' => $now,
                'updated_at' => $now,
            ];

            if ($lead) {
                $justGotWebsite = ! $lead->has_website && $hasWebsite;
                $row += [
                    // kept as they are (not in the update list below)
                    'category' => $lead->category,
                    'location' => $lead->location,
                    'status' => $lead->status,
                    'status_changed_at' => $lead->status_changed_at,
                    'source' => $lead->source ?? ($place['source'] ?? Lead::sourceForPlaceId($placeId)),
                    'lost_at' => $lead->lost_at,
                    // sales' notes stay; an empty one gets the new note
                    'notes' => filled($lead->notes) ? $lead->notes : ($place['notes'] ?? null),
                    'first_seen_at' => $lead->first_seen_at,
                    'created_at' => $lead->created_at,
                    // updated, but never overwriting what is already there
                    'email' => $lead->email ?? ($place['email'] ?? null),
                    'email_source' => $lead->email ? $lead->email_source : (isset($place['email']) ? 'manual' : null),
                    'website_detected_at' => $justGotWebsite ? $now : $lead->website_detected_at,
                    'email_checked_at' => $justGotWebsite ? null : $lead->email_checked_at, // new website: scan it for an email
                ];
                $updated++;
            } else {
                $row += [
                    'category' => $category,
                    'location' => $location,
                    'status' => $place['status'] ?? 'new',
                    'status_changed_at' => ($place['status'] ?? 'new') !== 'new' ? $now : null,
                    'source' => $place['source'] ?? Lead::sourceForPlaceId($placeId),
                    'lost_at' => ($place['status'] ?? null) === 'not_interested' ? $now : null,
                    'notes' => $place['notes'] ?? null,
                    'first_seen_at' => $place['first_seen_at'] ?? $now,
                    'created_at' => $now,
                    'email' => $place['email'] ?? null,
                    'email_source' => isset($place['email']) ? 'manual' : null,
                    'website_detected_at' => null,
                    'email_checked_at' => null,
                ];
                $new++;
            }
            $rows[] = $row;
        }

        $updateColumns = ['name', 'address', 'phone', 'website', 'rating', 'review_count', 'business_status', 'maps_url',
            'has_website', 'last_seen_at', 'updated_at', 'notes', 'source', 'email', 'email_source', 'website_detected_at', 'email_checked_at'];
        foreach (array_chunk($rows, 500) as $chunk) {
            Lead::upsert($chunk, ['place_id'], $updateColumns);
        }

        return ['new' => $new, 'updated' => $updated];
    }
}
