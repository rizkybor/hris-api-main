<?php

namespace App\Services\Leads;

use App\Models\CrmActivity;
use App\Models\Lead;
use App\Models\Screening;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enquiries that come to us (the website's "Konsultasi Kebutuhan" form,
 * opened from Instagram or elsewhere) land in Leads as "Tertarik" with a
 * follow-up due now: answering fast is what wins inbound leads.
 * Someone already in the list is updated instead of added twice.
 */
class InboundLead
{
    /** "?ref=" / utm_source / referrer from the website => lead source. */
    private const REFS = [
        'instagram' => 'instagram', 'ig' => 'instagram', 'l.instagram.com' => 'instagram', 'instagram.com' => 'instagram',
        'whatsapp' => 'whatsapp', 'wa' => 'whatsapp',
        'google' => 'website', 'website' => 'website', 'direct' => 'website',
    ];

    public static function source(?string $ref): string
    {
        $ref = mb_strtolower(trim((string) $ref));
        if ($ref === '') {
            return 'website';
        }
        if (isset(self::REFS[$ref])) {
            return self::REFS[$ref];
        }

        // Any other campaign tag (e.g. "linkedin", "pameran-2027") is kept,
        // short and plain only: it comes from a public form.
        return preg_match('/^[a-z0-9][a-z0-9._-]{0,29}$/', $ref) ? $ref : 'website';
    }

    public static function fromScreening(Screening $screening, ?string $ref = null): Lead
    {
        return DB::transaction(function () use ($screening, $ref) {
            $needs = implode(', ', $screening->needsLabels());
            $lead = Lead::findByContact($screening->phone, $screening->email);

            if ($lead) {
                // Back in touch: a lost or not yet answered lead is warm again.
                $lead->fill([
                    'contact_name' => $lead->contact_name ?: $screening->contact_name,
                    'contact_phone' => $lead->contact_phone ?: $screening->phone,
                    'contact_email' => $lead->contact_email ?: $screening->email,
                ]);
                if (in_array($lead->status, ['new', 'contacted', 'not_interested'], true)) {
                    $lead->status = 'interested';
                }
                $lead->save();
            } else {
                $lead = Lead::create([
                    'place_id' => 'inbound-'.Str::lower(Str::random(24)),
                    'name' => mb_substr($screening->company ?: $screening->contact_name, 0, 255),
                    'phone' => $screening->phone,
                    'email' => $screening->email,
                    'email_source' => $screening->email ? 'manual' : null,
                    'contact_name' => $screening->contact_name,
                    'contact_phone' => $screening->phone,
                    'contact_email' => $screening->email,
                    'source' => self::source($ref),
                    'status' => 'interested',
                    'has_website' => false,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                    'notes' => $needs ? "Kebutuhan (form website): {$needs}" : null,
                ]);
            }

            CrmActivity::where('lead_id', $lead->id)->openFollowUp()->update(['follow_up_done_at' => now()]);
            CrmActivity::create([
                'lead_id' => $lead->id,
                'type' => 'note',
                'occurred_at' => now(),
                'notes' => mb_substr("Mengisi form Konsultasi Kebutuhan di website ({$screening->code})".($needs ? ". Kebutuhan: {$needs}." : '.'), 0, 5000),
                'follow_up_at' => now(),
                'follow_up_note' => 'Lead masuk dari website: balas secepatnya (idealnya < 1 jam). Detail di Screening '.$screening->code.'.',
            ]);

            $screening->update(['lead_id' => $lead->id]);

            return $lead;
        });
    }
}
