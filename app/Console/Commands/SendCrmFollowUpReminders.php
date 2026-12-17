<?php

namespace App\Console\Commands;

use App\Models\CrmActivity;
use App\Notifications\CrmFollowUpDue;
use Illuminate\Console\Command;

/**
 * Bell reminder to whoever logged the activity once its follow-up time has
 * come. Each follow-up is reminded once; rescheduling it arms it again.
 */
class SendCrmFollowUpReminders extends Command
{
    protected $signature = 'crm:send-follow-up-reminders';

    protected $description = 'Notify users of lead/client follow-ups that are now due';

    public function handle(): int
    {
        $sent = 0;

        CrmActivity::openFollowUp()
            ->whereNull('follow_up_notified_at')
            ->where('follow_up_at', '<=', now())
            // Leads/clients deleted since are not chased any more.
            ->where(fn ($q) => $q->whereHas('lead')->orWhereHas('client'))
            ->with(['creator', 'lead:id,name', 'client:id,name'])
            ->orderBy('id')
            ->chunkById(100, function ($activities) use (&$sent) {
                foreach ($activities as $activity) {
                    if ($activity->creator && $activity->creator->is_active !== false) {
                        $activity->creator->notify(new CrmFollowUpDue($activity));
                        $sent++;
                    }
                    $activity->forceFill(['follow_up_notified_at' => now()])->saveQuietly();
                }
            });

        $this->info("Sent {$sent} follow-up reminder(s).");

        return self::SUCCESS;
    }
}
