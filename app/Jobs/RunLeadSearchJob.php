<?php

namespace App\Jobs;

use App\Interfaces\LeadRepositoryInterface;
use App\Models\LeadSearchRun;
use App\Services\Leads\ApifyService;
use App\Services\Leads\LeadAutoNote;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Processes one batch of a Leads search run, then queues the next batch.
 * Batching keeps each job short (an Apify run takes minutes) and lets a run
 * stop cleanly as soon as the free Apify credit is used up.
 */
class RunLeadSearchJob implements ShouldQueue
{
    use Queueable;

    public const BATCH_SIZE = 10;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $runId, public int $offset = 0) {}

    public function handle(ApifyService $apify, LeadRepositoryInterface $leads): void
    {
        $run = LeadSearchRun::find($this->runId);
        if (! $run || ! in_array($run->status, LeadSearchRun::ACTIVE_STATUSES, true)) {
            return; // deleted or cancelled meanwhile
        }

        $batch = array_slice($run->queries, $this->offset, self::BATCH_SIZE);
        if (empty($batch)) {
            $this->finish($run, 'succeeded', null);

            return;
        }

        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now()]);

        try {
            // Hard cap = remaining free credit, so the account is never charged.
            $maxCharge = null;
            if (! config('services.apify.allow_paid_usage')) {
                $credit = $apify->credit();
                $maxCharge = $credit ? $credit['remaining'] - ApifyService::CREDIT_BUFFER_USD : 0.5;
                if ($maxCharge <= 0) {
                    $this->finish($run, 'stopped', 'Kredit gratis Apify bulan ini sudah habis. Kredit reset otomatis tiap bulan.');

                    return;
                }
            }

            $texts = array_column($batch, 'text');
            $apifyRun = $apify->startRun($texts, $run->max_places_per_search, $maxCharge);
            while (in_array($apifyRun['status'] ?? '', ['READY', 'RUNNING'], true)) {
                $apifyRun = $apify->waitForRun($apifyRun['id']);
                if (! LeadSearchRun::whereKey($run->id)->whereIn('status', LeadSearchRun::ACTIVE_STATUSES)->exists()) {
                    return; // cancelled from the backoffice while waiting
                }
            }

            // An aborted run (cost cap reached) still keeps what it scraped.
            $status = $apifyRun['status'] ?? 'UNKNOWN';
            if (! in_array($status, ['SUCCEEDED', 'ABORTED', 'TIMED-OUT'], true)) {
                throw new \RuntimeException("Run Apify berakhir dengan status {$status}");
            }

            $byQuery = collect($apify->datasetItems($apifyRun['defaultDatasetId']))
                ->map(fn ($item) => ApifyService::normalize($item))
                ->filter()
                ->groupBy('search_string');

            $found = 0;
            $new = 0;
            foreach ($batch as $q) {
                // Each new lead starts with a note on where it was found and why it is a prospect.
                $places = $byQuery->get($q['text'], collect())
                    ->map(fn (array $place) => $place + ['notes' => LeadAutoNote::forPlace($place, $q['text'])])
                    ->all();
                $found += count($places);
                $new += $leads->upsertScraped($places, $q['category'], $q['location'])['new'];
            }

            $run->increment('queries_done', count($batch));
            $run->increment('places_found', $found);
            $run->increment('leads_new', $new);

            if ($status !== 'SUCCEEDED') {
                $this->finish($run, 'stopped', 'Batas kredit gratis Apify tercapai. Sisa query bisa dijalankan bulan depan.');

                return;
            }

            if ($this->offset + self::BATCH_SIZE < count($run->queries)) {
                self::dispatch($run->id, $this->offset + self::BATCH_SIZE);
            } else {
                $this->finish($run, 'succeeded', null);
            }
        } catch (\Throwable $e) {
            Log::error('Leads search batch failed', ['run_id' => $run->id, 'offset' => $this->offset, 'error' => $e->getMessage()]);
            $this->finish($run, 'failed', $e->getMessage());
        }
    }

    private function finish(LeadSearchRun $run, string $status, ?string $message): void
    {
        $run->update(['status' => $status, 'message' => $message, 'finished_at' => now()]);

        // New leads with a website: look for their contact email next.
        if ($status !== 'failed' && FindLeadEmailsJob::pendingQuery()->exists()) {
            FindLeadEmailsJob::dispatch();
        }
    }
}
