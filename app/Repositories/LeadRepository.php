<?php

namespace App\Repositories;

use App\Interfaces\ClientRepositoryInterface;
use App\Interfaces\LeadRepositoryInterface;
use App\Models\Lead;
use App\Support\WebsitePlatform;
use Illuminate\Support\Facades\DB;

class LeadRepository implements LeadRepositoryInterface
{
    public const SORT_FIELDS = ['name', 'review_count', 'rating', 'first_seen_at', 'last_seen_at', 'status'];

    public function __construct(private ClientRepositoryInterface $clientRepository) {}

    public function getAllPaginated(array $filters, int $rowPerPage)
    {
        $query = Lead::query()->with('client:id,name');

        if (! empty($filters['search'])) {
            $query->search($filters['search']);
        }
        foreach (['status', 'category', 'location'] as $column) {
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
            // Default = sales priority: no website first, then most reviewed.
            $query->orderBy('has_website')->orderByDesc('review_count');
        }

        return $query->orderBy('id')->paginate($rowPerPage);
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
        $weeks = collect(range(7, 0))->map(function ($i) {
            $start = now()->startOfWeek()->subWeeks($i);

            return ['start' => $start, 'label' => $start->format('d M'), 'total' => 0, 'no_website' => 0];
        });
        Lead::query()->where('first_seen_at', '>=', $weeks->first()['start'])
            ->get(['first_seen_at', 'has_website'])
            ->each(function ($lead) use (&$weeks) {
                $weeks = $weeks->map(function ($w) use ($lead) {
                    if ($lead->first_seen_at->between($w['start'], $w['start']->copy()->endOfWeek())) {
                        $w['total']++;
                        $w['no_website'] += $lead->has_website ? 0 : 1;
                    }

                    return $w;
                });
            });

        $priority = (clone $new)->where('has_website', false)->where('status', 'new')
            ->orderByDesc('review_count')->limit(25)->get();

        return [
            'days' => $days,
            'summary' => [
                'total' => Lead::count(),
                'no_website' => Lead::where('has_website', false)->count(),
                'new' => (clone $new)->count(),
                'new_no_website' => (clone $new)->where('has_website', false)->count(),
                'now_has_website' => Lead::where('website_detected_at', '>=', $since)->count(),
                'converted' => Lead::whereNotNull('client_id')->count(),
                'with_email' => Lead::whereNotNull('email')->count(),
            ],
            'by_status' => $countBy(Lead::query(), 'status'),
            'new_by_category' => $countBy($new, 'category'),
            'new_by_location' => $countBy($new, 'location'),
            'weekly_trend' => $weeks->map(fn ($w) => ['label' => $w['label'], 'total' => $w['total'], 'no_website' => $w['no_website']])->values(),
            'priority' => $priority,
            'now_has_website' => Lead::where('website_detected_at', '>=', $since)->orderByDesc('website_detected_at')->limit(50)->get(),
        ];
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
        $now = now();
        $new = 0;
        $updated = 0;

        $existing = Lead::withTrashed()->whereIn('place_id', array_column($places, 'place_id'))->get()->keyBy('place_id');

        foreach ($places as $place) {
            // A Tokopedia/Shopee shop link is not a website of their own.
            $hasWebsite = WebsitePlatform::countsAsWebsite($place['website'] ?? null);
            $data = collect($place)->only(['name', 'address', 'phone', 'website', 'rating', 'review_count', 'business_status', 'maps_url'])
                ->put('has_website', $hasWebsite)->put('last_seen_at', $now)->all();

            $lead = $existing->get($place['place_id']);
            if (! $lead) {
                Lead::create($data + [
                    'place_id' => $place['place_id'],
                    'category' => $category,
                    'location' => $location,
                    'status' => 'new',
                    'first_seen_at' => $place['first_seen_at'] ?? $now,
                ]);
                $new++;

                continue;
            }

            // A deleted lead stays deleted: sales removed it on purpose, a
            // rerun must not bring it back.
            if ($lead->trashed()) {
                continue;
            }
            if (! $lead->has_website && $hasWebsite) {
                $data['website_detected_at'] = $now;
                $data['email_checked_at'] = null; // new website: scan it for an email
            }
            $lead->update($data);
            $updated++;
        }

        return ['new' => $new, 'updated' => $updated];
    }
}
