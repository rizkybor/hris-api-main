<?php

namespace App\Jobs;

use App\Interfaces\LeadRepositoryInterface;
use App\Models\LeadSearchRun;
use App\Services\Leads\LeadAutoNote;
use App\Services\Leads\SerperService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Processes one batch of a B2B/niche Leads search run (Serper.dev / Google
 * Search), then queues the next batch. Unlike RunLeadSearchJob (Apify), each
 * query here is a quick synchronous HTTP call — no actor run to poll — so a
 * batch can cover more queries per job. Stops as soon as Serper's one-time
 * free quota (not a monthly reset like Apify/Google) runs out.
 */
class RunSerperSearchJob implements ShouldQueue
{
    use Queueable;

    public const BATCH_SIZE = 20;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $runId, public int $offset = 0) {}

    public function handle(SerperService $serper, LeadRepositoryInterface $leads): void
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
            $found = 0;
            $new = 0;
            foreach ($batch as $q) {
                if (! LeadSearchRun::whereKey($run->id)->whereIn('status', LeadSearchRun::ACTIVE_STATUSES)->exists()) {
                    return; // cancelled from the backoffice mid-batch
                }

                $budget = $serper->canSpend();
                if (! $budget['allowed']) {
                    $this->finish($run, 'stopped', 'Kuota gratis Serper (sekali seumur akun) sudah hampir/habis terpakai. Top-up saldo Serper untuk melanjutkan.');

                    return;
                }

                try {
                    $places = $serper->search($q['text']);
                    $serper->recordSpend();
                } catch (\Throwable $e) {
                    Log::warning('Serper query gagal', ['query' => $q['text'], 'error' => $e->getMessage()]);

                    continue;
                }

                // Each new lead starts with a note on where it was found and why it is a prospect.
                $places = collect($places)
                    ->map(fn (array $place) => $place + ['notes' => LeadAutoNote::forPlace($place, $q['text'], source: 'pencarian Google')])
                    ->all();
                $found += count($places);
                $new += $leads->upsertScraped($places, $q['category'], $q['location'])['new'];
            }

            $run->increment('queries_done', count($batch));
            $run->increment('places_found', $found);
            $run->increment('leads_new', $new);

            if ($this->offset + self::BATCH_SIZE < count($run->queries)) {
                self::dispatch($run->id, $this->offset + self::BATCH_SIZE);
            } else {
                $this->finish($run, 'succeeded', null);
            }
        } catch (\Throwable $e) {
            Log::error('Serper leads search batch failed', ['run_id' => $run->id, 'offset' => $this->offset, 'error' => $e->getMessage()]);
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
