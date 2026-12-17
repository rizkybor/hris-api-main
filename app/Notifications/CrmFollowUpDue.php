<?php

namespace App\Notifications;

use App\Models\CrmActivity;
use Illuminate\Notifications\Notification;

/** Bell notification when a lead/client follow-up comes due. */
class CrmFollowUpDue extends Notification
{
    private const TYPE_LABELS = [
        'call' => 'Telepon',
        'whatsapp' => 'WhatsApp',
        'email' => 'Email',
        'meeting' => 'Meeting',
        'note' => 'Catatan',
    ];

    public function __construct(private CrmActivity $activity) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $a = $this->activity;
        $name = $a->lead?->name ?? $a->client?->name ?? 'Lead/klien';
        $when = $a->follow_up_at->copy()->setTimezone(CrmActivity::TIMEZONE)->translatedFormat('d M, H.i');
        $what = $a->follow_up_note ?: 'Lanjutan dari '.strtolower(self::TYPE_LABELS[$a->type] ?? $a->type);

        return [
            'title' => 'Waktunya follow-up: '.$name,
            'message' => $what.' · jadwal '.$when,
            'url' => '/admin/leads/follow-ups',
            'crm_activity_id' => $a->id,
        ];
    }
}
