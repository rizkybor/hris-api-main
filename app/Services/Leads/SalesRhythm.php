<?php

namespace App\Services\Leads;

use App\Models\CrmActivity;
use App\Models\Lead;
use App\Models\LeadFinderSetting;
use Illuminate\Support\Carbon;

/**
 * The sales habit around leads, set in Leads › Pencarian & Pengaturan:
 *
 * - Follow-up sequence: after a first contact, while the lead has not
 *   answered (still "Sudah dihubungi"), each logged contact schedules the
 *   next step (day 3, 7, 14 after the first contact by default) with a hint
 *   of what to say. It stops once the lead moves on or the steps run out.
 * - Weekly targets: new contacts, follow-ups and offers/demos per week.
 */
class SalesRhythm
{
    public const DEFAULT_CADENCE = [
        ['day' => 3, 'note' => 'Tanyakan apakah pesan sudah sempat dibaca; tawarkan audit alur order 30 menit, gratis.'],
        ['day' => 7, 'note' => 'Kirim studi kasus sistem order klien maritim; tanyakan kendala order/pengadaan saat ini.'],
        ['day' => 14, 'note' => 'Terakhir: tanyakan apakah topik ini relevan. Tanpa respon → tandai Tidak tertarik atau hubungi lagi 3 bulan lagi.'],
    ];

    public const DEFAULT_TARGETS = ['contacts' => 7, 'follow_ups' => 8, 'proposals' => 1];

    /** Hour (WIB) a scheduled follow-up is set to. */
    public const FOLLOW_UP_HOUR = 9;

    /** @return list<array{day: int, note: string}> */
    public static function cadence(): array
    {
        $saved = rescue(fn () => LeadFinderSetting::current()->follow_up_cadence, null, false);

        return is_array($saved) ? array_values($saved) : self::DEFAULT_CADENCE;
    }

    /** @return array{contacts: int, follow_ups: int, proposals: int} */
    public static function targets(): array
    {
        $saved = rescue(fn () => LeadFinderSetting::current()->weekly_targets, null, false);

        return array_map('intval', [...self::DEFAULT_TARGETS, ...array_intersect_key((array) $saved, self::DEFAULT_TARGETS)]);
    }

    public static function settings(): array
    {
        return ['cadence' => self::cadence(), 'targets' => self::targets()];
    }

    public static function rules(): array
    {
        return [
            'cadence' => ['present', 'array', 'max:6'],
            'cadence.*.day' => ['required', 'integer', 'min:1', 'max:90', 'distinct'],
            'cadence.*.note' => ['nullable', 'string', 'max:200'],
            'targets' => ['required', 'array'],
            'targets.contacts' => ['required', 'integer', 'min:0', 'max:200'],
            'targets.follow_ups' => ['required', 'integer', 'min:0', 'max:500'],
            'targets.proposals' => ['required', 'integer', 'min:0', 'max:50'],
        ];
    }

    public static function save(array $data, ?int $userId): void
    {
        $steps = collect($data['cadence'])
            ->map(fn ($s) => ['day' => (int) $s['day'], 'note' => trim((string) ($s['note'] ?? ''))])
            ->sortBy('day')->values()->all();

        $setting = LeadFinderSetting::current();
        $setting->follow_up_cadence = $steps;
        $setting->weekly_targets = array_map('intval', array_intersect_key($data['targets'], self::DEFAULT_TARGETS));
        $setting->updated_by = $userId;
        $setting->save();
    }

    /**
     * Catch-up for "Sudah dihubungi" leads without a follow-up (e.g. the
     * status was changed by hand, so no contact was logged): schedules the
     * step they are due for, counted from the first contact date. A step
     * already past is due now. Each schedule is a "note" activity, so it
     * does not count as a contact.
     *
     * @param  array<int, int>  $ids
     * @return array{scheduled: int, skipped: array{not_contacted: int, has_follow_up: int, sequence_done: int}}
     */
    public static function scheduleMissing(array $ids, ?int $userId): array
    {
        $steps = self::cadence();
        $result = ['scheduled' => 0, 'skipped' => ['not_contacted' => 0, 'has_follow_up' => 0, 'sequence_done' => 0]];

        Lead::whereIn('id', $ids)
            ->withCount([
                'activities as touches' => fn ($q) => $q->where('type', '!=', 'note'),
                'activities as open_follow_ups' => fn ($q) => $q->openFollowUp(),
            ])
            ->withMin(['activities as first_touch_at' => fn ($q) => $q->where('type', '!=', 'note')], 'occurred_at')
            ->each(function (Lead $lead) use ($steps, $userId, &$result) {
                if ($lead->status !== 'contacted') {
                    $result['skipped']['not_contacted']++;

                    return;
                }
                if ($lead->open_follow_ups > 0) {
                    $result['skipped']['has_follow_up']++;

                    return;
                }
                // A status changed by hand counts as the first contact.
                $touches = max(1, (int) $lead->touches);
                if (! isset($steps[$touches - 1])) {
                    $result['skipped']['sequence_done']++;

                    return;
                }

                $first = collect([$lead->contacted_at, $lead->first_touch_at ? Carbon::parse($lead->first_touch_at) : null, $lead->status_changed_at])->filter()->min() ?? now();
                $at = $first->copy()->timezone(CrmActivity::TIMEZONE)->startOfDay()
                    ->addDays($steps[$touches - 1]['day'])->setTime(self::FOLLOW_UP_HOUR, 0)->utc();

                CrmActivity::create([
                    'lead_id' => $lead->id,
                    'type' => 'note',
                    'occurred_at' => now(),
                    'notes' => 'Follow-up dijadwalkan dari urutan (jadwalkan massal).',
                    'follow_up_at' => $at->isPast() ? now() : $at,
                    'follow_up_note' => self::stepNote($steps, $touches),
                    'created_by' => $userId,
                ]);
                $result['scheduled']++;
            });

        return $result;
    }

    private static function stepNote(array $steps, int $step): string
    {
        return mb_substr("Urutan {$step}/".count($steps).': '.($steps[$step - 1]['note'] ?: 'Follow-up'), 0, 255);
    }

    /**
     * The step to schedule after the lead's latest contact, or null when the
     * lead has answered (moved past "Sudah dihubungi") or the steps ran out.
     *
     * @return array{step: int, total: int, at: Carbon, note: string}|null
     */
    public static function nextStep(Lead $lead): ?array
    {
        if ($lead->status !== 'contacted') {
            return null;
        }
        $steps = self::cadence();
        $touches = $lead->activities()->where('type', '!=', 'note')->count();
        if ($touches < 1 || ! isset($steps[$touches - 1])) {
            return null;
        }

        $gap = $steps[$touches - 1]['day'] - ($touches > 1 ? $steps[$touches - 2]['day'] : 0);
        $total = count($steps);

        return [
            'step' => $touches,
            'total' => $total,
            'at' => Carbon::now(CrmActivity::TIMEZONE)->addDays(max(1, $gap))->setTime(self::FOLLOW_UP_HOUR, 0)->utc(),
            'note' => self::stepNote($steps, $touches),
        ];
    }

    /**
     * This week's (Mon–Sun, WIB) progress against the targets, with last
     * week's numbers for comparison.
     *
     * - contacts: leads first contacted in the week;
     * - follow_ups: contacts (not notes) with a lead that was already
     *   contacted before (an earlier contact is logged);
     * - proposals: leads reaching "Penawaran/Demo" in the week.
     */
    public static function weeklyProgress(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy()->setTimezone(CrmActivity::TIMEZONE);
        $start = $now->copy()->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->endOfWeek(Carbon::SUNDAY);
        $count = fn (Carbon $from, Carbon $to) => self::counts($from->copy()->utc(), $to->copy()->utc());

        $this_ = $count($start, $end);
        $last = $count($start->copy()->subWeek(), $end->copy()->subWeek());
        $targets = self::targets();

        return [
            'week_start' => $start->toDateString(),
            'week_end' => $end->toDateString(),
            'days_left' => (int) $now->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1,
            'items' => collect($targets)->map(fn ($target, $key) => [
                'key' => $key,
                'done' => $this_[$key],
                'target' => $target,
                'last_week' => $last[$key],
            ])->values()->all(),
        ];
    }

    /** @return array{contacts: int, follow_ups: int, proposals: int} */
    private static function counts(Carbon $from, Carbon $to): array
    {
        return [
            'contacts' => Lead::query()->whereBetween('contacted_at', [$from, $to])->count(),
            'follow_ups' => CrmActivity::query()
                ->whereNotNull('lead_id')->whereHas('lead')
                ->where('type', '!=', 'note')
                ->whereBetween('occurred_at', [$from, $to])
                ->whereExists(fn ($q) => $q->from('crm_activities as earlier')
                    ->whereColumn('earlier.lead_id', 'crm_activities.lead_id')
                    ->where('earlier.type', '!=', 'note')
                    ->whereColumn('earlier.occurred_at', '<', 'crm_activities.occurred_at'))
                ->count(),
            'proposals' => Lead::query()->whereBetween('proposal_at', [$from, $to])->count(),
        ];
    }
}
