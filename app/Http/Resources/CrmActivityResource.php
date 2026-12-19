<?php

namespace App\Http\Resources;

use App\Models\CrmActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CrmActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'occurred_at' => $this->occurred_at?->toIso8601String(),
            'notes' => $this->notes,
            'follow_up_at' => $this->follow_up_at?->toIso8601String(),
            'follow_up_note' => $this->follow_up_note,
            'follow_up_done_at' => $this->follow_up_done_at?->toIso8601String(),
            'follow_up_state' => $this->followUpState(),
            'subject' => $this->subject(),
            'created_by' => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** overdue | today | upcoming | done, in office time; null without a follow-up. */
    private function followUpState(): ?string
    {
        if (! $this->follow_up_at) {
            return null;
        }
        if ($this->follow_up_done_at) {
            return 'done';
        }
        $due = $this->follow_up_at->copy()->setTimezone(CrmActivity::TIMEZONE)->startOfDay();
        $today = now(CrmActivity::TIMEZONE)->startOfDay();

        return $due->lt($today) ? 'overdue' : ($due->eq($today) ? 'today' : 'upcoming');
    }

    private function subject(): ?array
    {
        if ($this->lead_id && $this->relationLoaded('lead') && $this->lead) {
            $lead = $this->lead;

            return [
                'type' => 'lead',
                'id' => $lead->id,
                'name' => $lead->name,
                // The decision maker, when known (same shape as a client's PIC).
                'contact' => $lead->contact_name,
                'phone' => $lead->contact_phone ?: $lead->phone,
                'whatsapp' => $lead->contact_whatsapp ?: $lead->whatsapp_number,
                'client_id' => $lead->client_id,
                'status' => $lead->status,
                'status_changed_at' => $lead->status_changed_at?->toIso8601String(),
            ];
        }
        if ($this->client_id && $this->relationLoaded('client') && $this->client) {
            $client = $this->client;

            return [
                'type' => 'client',
                'id' => $client->id,
                'name' => $client->name,
                'contact' => $client->pic_name,
                'phone' => $client->pic_phone,
                'whatsapp' => self::whatsapp($client->pic_phone),
            ];
        }

        return null;
    }

    /** Same rule as Lead::whatsapp_number: Indonesian mobile numbers only. */
    private static function whatsapp(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return str_starts_with($digits, '628') ? $digits : null;
    }
}
