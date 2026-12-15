<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Services\Leads\LeadEmailFinder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Scans lead websites for a contact email, a chunk at a time, then queues
 * the next chunk. Only leads with a website, no email yet and never scanned
 * are picked, so a manual email is never overwritten and a site is not
 * fetched twice.
 */
class FindLeadEmailsJob implements ShouldQueue
{
    use Queueable;

    public const CHUNK = 25;

    public int $tries = 1;

    public int $timeout = 900;

    /** @param  array<int>|null  $ids  limit to these leads (null = all pending) */
    public function __construct(public ?array $ids = null) {}

    public static function pendingQuery(?array $ids = null)
    {
        return Lead::query()
            ->where('has_website', true)->whereNotNull('website')
            ->whereNull('email')->whereNull('email_checked_at')
            ->when($ids, fn ($q) => $q->whereIn('id', $ids));
    }

    public function handle(LeadEmailFinder $finder): void
    {
        $leads = self::pendingQuery($this->ids)->orderBy('id')->limit(self::CHUNK)->get();

        foreach ($leads as $lead) {
            $email = $finder->find($lead->website);
            $lead->forceFill([
                'email' => $email,
                'email_source' => $email ? 'website' : null,
                'email_checked_at' => now(),
            ])->save();
        }

        if ($leads->count() === self::CHUNK && self::pendingQuery($this->ids)->exists()) {
            self::dispatch($this->ids);
        }
    }
}
