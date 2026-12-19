<?php

namespace App\Http\Resources;

use App\Models\Lead;
use App\Support\WebsitePlatform;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'place_id' => $this->place_id,
            'name' => $this->name,
            'category' => $this->category,
            'location' => $this->location,
            'address' => $this->address,
            'phone' => $this->phone,
            'whatsapp_number' => $this->whatsapp_number,
            'email' => $this->email,
            'email_source' => $this->email_source,
            'email_checked_at' => $this->email_checked_at,
            // The decision maker (owner / purchasing manager) to talk to.
            'contact_name' => $this->contact_name,
            'contact_role' => $this->contact_role,
            'contact_phone' => $this->contact_phone,
            'contact_whatsapp' => $this->contact_whatsapp,
            'contact_email' => $this->contact_email,
            'contact_linkedin' => $this->contact_linkedin,
            'website' => $this->website,
            'has_website' => $this->has_website,
            // e.g. ['label' => 'Tokopedia', 'type' => 'marketplace'] when the "website" is a platform page
            'website_platform' => WebsitePlatform::detect($this->website),
            'rating' => $this->rating,
            'review_count' => $this->review_count,
            'business_status' => $this->business_status,
            'maps_url' => $this->maps_url,
            'status' => $this->status,
            'source' => $this->source,
            'lost_reason' => $this->lost_reason,
            'lost_note' => $this->lost_note,
            'lost_at' => $this->lost_at,
            'status_changed_at' => $this->status_changed_at,
            'qualification' => (object) array_map('boolval', array_intersect_key($this->qualification ?? [], array_flip(Lead::QUALIFICATION))),
            'qualification_score' => $this->qualificationScore(),
            // Only on the report's follow-up priority list: why this lead is there.
            'priority_reason' => $this->when(array_key_exists('priority_reason', $this->resource->getAttributes()), fn () => $this->resource->getAttributes()['priority_reason']),
            'stage_dates' => collect(Lead::FUNNEL)->map(fn ($column) => $this->{$column})->all(),
            'notes' => $this->notes,
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn () => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null),
            'first_seen_at' => $this->first_seen_at,
            'last_seen_at' => $this->last_seen_at,
            'website_detected_at' => $this->website_detected_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
