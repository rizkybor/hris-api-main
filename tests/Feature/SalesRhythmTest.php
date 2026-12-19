<?php

use App\Models\CrmActivity;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $permissions = ['leads-menu', 'leads-list', 'leads-edit', 'leads-setting'];
    foreach ($permissions as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    Role::firstOrCreate(['name' => 'sales', 'guard_name' => 'sanctum'])->givePermissionTo($permissions);
    $this->user = User::factory()->create();
    $this->user->assignRole('sales');
    Sanctum::actingAs($this->user);
});

function rhythmLead(array $attrs = []): Lead
{
    static $n = 0;
    $n++;

    return Lead::create($attrs + ['place_id' => "R{$n}", 'name' => "Ship Chandler {$n}", 'category' => 'Ship chandler', 'has_website' => true, 'first_seen_at' => now()]);
}

function logContact($test, Lead $lead, array $extra = [])
{
    return $test->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call'] + $extra)->assertCreated();
}

// --- Follow-up sequence -------------------------------------------------------

test('each unanswered contact schedules the next step of the sequence, then it stops', function () {
    Carbon::setTestNow('2026-12-21 03:00'); // Mon 10:00 WIB
    $lead = rhythmLead();

    logContact($this, $lead)
        ->assertJsonPath('data.follow_up_at', '2026-12-24T02:00:00+00:00') // day 3, 09:00 WIB
        ->assertJsonPath('data.follow_up_note', 'Urutan 1/3: Tanyakan apakah pesan sudah sempat dibaca; tawarkan audit alur order 30 menit, gratis.');
    expect($lead->refresh()->status)->toBe('contacted');

    Carbon::setTestNow('2026-12-24 03:00');
    logContact($this, $lead)->assertJsonPath('data.follow_up_at', '2026-12-28T02:00:00+00:00'); // day 7 = 4 days on

    Carbon::setTestNow('2026-12-28 03:00');
    logContact($this, $lead)
        ->assertJsonPath('data.follow_up_at', '2027-01-04T02:00:00+00:00') // day 14 = 7 days on
        ->assertJsonPath('data.follow_up_note', fn ($note) => str_starts_with($note, 'Urutan 3/3: Terakhir'));

    Carbon::setTestNow('2027-01-04 03:00');
    logContact($this, $lead)->assertJsonPath('data.follow_up_at', null); // steps ran out

    // Each contact closed the previous follow-up: only one is ever open.
    expect(CrmActivity::where('lead_id', $lead->id)->whereNotNull('follow_up_at')->whereNull('follow_up_done_at')->count())->toBe(0);
});

test('the sequence stops once the lead answers, and skips notes', function () {
    $answered = rhythmLead(['status' => 'interested']);
    logContact($this, $answered)->assertJsonPath('data.follow_up_at', null);

    $fresh = rhythmLead();
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $fresh->id, 'type' => 'note', 'notes' => 'Cek website'])
        ->assertCreated()->assertJsonPath('data.follow_up_at', null);
});

test('a chosen follow-up wins, and the sequence can be switched off per contact', function () {
    $lead = rhythmLead();
    logContact($this, $lead, ['follow_up_at' => '2026-12-30T03:00:00Z', 'follow_up_note' => 'Telepon pak Budi'])
        ->assertJsonPath('data.follow_up_at', '2026-12-30T03:00:00+00:00')
        ->assertJsonPath('data.follow_up_note', 'Telepon pak Budi');

    logContact($this, rhythmLead(), ['auto_follow_up' => false])->assertJsonPath('data.follow_up_at', null);
});

test('the sequence and weekly targets are editable; an empty sequence turns it off', function () {
    $this->getJson('/api/v1/leads/settings')->assertOk()
        ->assertJsonPath('data.rhythm.cadence.0.day', 3)
        ->assertJsonPath('data.rhythm.targets', ['contacts' => 7, 'follow_ups' => 8, 'proposals' => 1]);

    $this->putJson('/api/v1/leads/settings/rhythm', ['cadence' => [['day' => 5, 'note' => 'B'], ['day' => 2, 'note' => 'A']], 'targets' => ['contacts' => 10, 'follow_ups' => 12, 'proposals' => 2]])
        ->assertOk()
        ->assertJsonPath('data.cadence', [['day' => 2, 'note' => 'A'], ['day' => 5, 'note' => 'B']]) // sorted by day
        ->assertJsonPath('data.targets.contacts', 10);

    $this->putJson('/api/v1/leads/settings/rhythm', ['cadence' => [['day' => 3], ['day' => 3]], 'targets' => ['contacts' => 1, 'follow_ups' => 1, 'proposals' => 1]])
        ->assertUnprocessable();

    $this->putJson('/api/v1/leads/settings/rhythm', ['cadence' => [], 'targets' => ['contacts' => 7, 'follow_ups' => 8, 'proposals' => 1]])->assertOk();
    logContact($this, rhythmLead())->assertJsonPath('data.follow_up_at', null);
});

// --- Weekly targets --------------------------------------------------------------

test('weekly progress counts new contacts, follow-ups and offers for this week (WIB)', function () {
    Carbon::setTestNow('2026-12-15 03:00'); // last week (Tue)
    $old = rhythmLead();
    logContact($this, $old);

    Carbon::setTestNow('2026-12-21 03:00'); // Mon this week
    logContact($this, $old); // follow-up
    logContact($this, $a = rhythmLead()); // new contact
    $this->travel(2)->hours();
    logContact($this, $a); // follow-up of a lead first contacted this week
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $a->id, 'type' => 'note', 'notes' => 'x'])->assertCreated(); // notes don't count
    $this->putJson("/api/v1/leads/{$old->id}", ['status' => 'proposal'])->assertOk();

    Carbon::setTestNow('2026-12-24 05:00'); // Thu 12:00 WIB
    $this->getJson('/api/v1/leads/weekly-progress')->assertOk()
        ->assertJsonPath('data.week_start', '2026-12-21')
        ->assertJsonPath('data.week_end', '2026-12-27')
        ->assertJsonPath('data.days_left', 4)
        ->assertJsonPath('data.items', [
            ['key' => 'contacts', 'done' => 1, 'target' => 7, 'last_week' => 1],
            ['key' => 'follow_ups', 'done' => 2, 'target' => 8, 'last_week' => 0],
            ['key' => 'proposals', 'done' => 1, 'target' => 1, 'last_week' => 0],
        ]);
});

// --- Decision maker --------------------------------------------------------------

test('a lead keeps its decision maker, searchable, with their own WhatsApp', function () {
    $lead = rhythmLead(['phone' => '021 5551234']);

    $this->putJson("/api/v1/leads/{$lead->id}", [
        'contact_name' => 'Budi Santoso', 'contact_role' => 'Purchasing Manager',
        'contact_phone' => '0812-3456-7890', 'contact_email' => 'budi@chandler.co.id',
        'contact_linkedin' => 'https://www.linkedin.com/in/budi',
    ])->assertOk()
        ->assertJsonPath('data.contact_name', 'Budi Santoso')
        ->assertJsonPath('data.contact_whatsapp', '6281234567890')
        ->assertJsonPath('data.whatsapp_number', null); // the office line is a landline

    $this->putJson("/api/v1/leads/{$lead->id}", ['contact_linkedin' => 'bukan-url'])->assertUnprocessable();
    $this->getJson('/api/v1/leads/all/paginated?search=Budi&row_per_page=25')->assertOk()->assertJsonPath('data.data.0.id', $lead->id);
});
