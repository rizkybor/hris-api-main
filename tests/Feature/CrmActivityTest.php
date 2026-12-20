<?php

use App\Models\Client;
use App\Models\CrmActivity;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\CrmFollowUpDue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const CRM_PERMISSIONS = ['leads-menu', 'leads-list', 'leads-edit', 'clients-menu', 'clients-list', 'clients-edit'];

beforeEach(function () {
    $role = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
    foreach ([...CRM_PERMISSIONS, 'widget-follow-ups'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    $role->givePermissionTo(CRM_PERMISSIONS);
    $this->user = User::factory()->create();
    $this->user->assignRole('manager');
});

function crmLead(array $attrs = []): Lead
{
    static $n = 0;
    $n++;

    return Lead::create(array_merge([
        'place_id' => "crm{$n}",
        'name' => "Toko {$n}",
        'phone' => '0812-1111-222',
        'has_website' => false,
        'status' => 'new',
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ], $attrs));
}

function crmClient(): Client
{
    return Client::create(['name' => 'PT Maju', 'pic_name' => 'Budi', 'pic_phone' => '0813 2222 333']);
}

afterEach(fn () => Carbon::setTestNow());

test('guests and users without lead/client access are refused', function () {
    $lead = crmLead();
    $this->getJson('/api/v1/crm/activities?lead_id='.$lead->id)->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v1/crm/activities?lead_id='.$lead->id)->assertForbidden();
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call'])->assertForbidden();
    $this->getJson('/api/v1/crm/follow-ups')->assertForbidden();
});

test('view-only users can read but not log', function () {
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('leads-list');
    Sanctum::actingAs($viewer);
    $lead = crmLead();

    $this->getJson('/api/v1/crm/activities?lead_id='.$lead->id)->assertOk();
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call'])->assertForbidden();
});

test('logs an activity on a lead and moves a new lead to contacted', function () {
    Sanctum::actingAs($this->user);
    $lead = crmLead();

    $res = $this->postJson('/api/v1/crm/activities', [
        'lead_id' => $lead->id,
        'type' => 'whatsapp',
        'notes' => 'Kirim penawaran website',
        'follow_up_at' => now()->addDays(3)->toIso8601String(),
        'follow_up_note' => 'Tanya keputusan',
    ])->assertCreated();

    $res->assertJsonPath('data.type', 'whatsapp')
        ->assertJsonPath('data.follow_up_state', 'upcoming')
        ->assertJsonPath('data.subject.type', 'lead')
        ->assertJsonPath('data.subject.whatsapp', '628121111222')
        ->assertJsonPath('data.subject.status', 'contacted')
        ->assertJsonPath('data.created_by.id', $this->user->id);
    expect($lead->fresh()->status)->toBe('contacted');

    // A note is not a contact: status stays as it is.
    $other = crmLead();
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $other->id, 'type' => 'note', 'notes' => 'Cek IG dulu'])->assertCreated();
    expect($other->fresh()->status)->toBe('new');

    // Only "new" moves; a later status is never overwritten.
    $interested = crmLead(['status' => 'interested']);
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $interested->id, 'type' => 'call'])->assertCreated();
    expect($interested->fresh()->status)->toBe('interested');
});

test('validates type, notes on a note, and one subject only', function () {
    Sanctum::actingAs($this->user);
    $lead = crmLead();
    $client = crmClient();

    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'fax'])->assertJsonValidationErrors('type');
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'note'])->assertJsonValidationErrors('notes');
    $this->postJson('/api/v1/crm/activities', ['type' => 'call'])->assertJsonValidationErrors(['lead_id', 'client_id']);
    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'client_id' => $client->id, 'type' => 'call'])->assertJsonValidationErrors('lead_id');
});

test('a new activity closes the earlier open follow-up unless told not to', function () {
    Sanctum::actingAs($this->user);
    $lead = crmLead();

    $first = $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call', 'follow_up_at' => now()->addDay()->toIso8601String()])->json('data.id');
    $second = $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call', 'follow_up_at' => now()->addDays(2)->toIso8601String()])->json('data.id');

    expect(CrmActivity::find($first)->follow_up_done_at)->not->toBeNull()
        ->and(CrmActivity::find($second)->follow_up_done_at)->toBeNull();

    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'note', 'notes' => 'info tambahan', 'close_previous' => false])->assertCreated();
    expect(CrmActivity::find($second)->follow_up_done_at)->toBeNull();
});

test('client history includes the lead it was converted from', function () {
    Sanctum::actingAs($this->user);
    $client = crmClient();
    $lead = crmLead(['client_id' => $client->id, 'status' => 'deal']);
    crmLead(); // unrelated

    $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call', 'occurred_at' => now()->subDays(5)->toIso8601String()])->assertCreated();
    $this->postJson('/api/v1/crm/activities', ['client_id' => $client->id, 'type' => 'meeting', 'notes' => 'Kick-off'])->assertCreated()
        ->assertJsonPath('data.subject.type', 'client')
        ->assertJsonPath('data.subject.whatsapp', '628132222333');

    $rows = $this->getJson('/api/v1/crm/activities?client_id='.$client->id)->assertOk()->json('data');
    expect($rows)->toHaveCount(2)
        ->and($rows[0]['type'])->toBe('meeting') // newest first
        ->and($rows[1]['subject']['type'])->toBe('lead');

    $this->getJson('/api/v1/crm/activities?lead_id='.$lead->id)->assertOk()->assertJsonCount(1, 'data');
});

test('follow-ups list buckets by office day and hides what the user cannot see', function () {
    Sanctum::actingAs($this->user);
    // 23:30 WIB on 18 Dec = 16:30 UTC: "today" must be the Jakarta day.
    Carbon::setTestNow(Carbon::parse('2026-12-18 16:30:00', 'UTC'));
    $lead = crmLead();
    $client = crmClient();

    $mk = fn (array $a) => CrmActivity::create(array_merge(['type' => 'call', 'occurred_at' => now(), 'created_by' => $this->user->id], $a));
    $mk(['lead_id' => $lead->id, 'follow_up_at' => Carbon::parse('2026-12-17 09:00', 'Asia/Jakarta')->utc()]); // overdue
    $mk(['lead_id' => $lead->id, 'follow_up_at' => Carbon::parse('2026-12-18 08:00', 'Asia/Jakarta')->utc()]); // today (passed, still today)
    $mk(['client_id' => $client->id, 'follow_up_at' => Carbon::parse('2026-12-18 23:50', 'Asia/Jakarta')->utc()]); // today
    $mk(['client_id' => $client->id, 'follow_up_at' => Carbon::parse('2026-12-19 00:10', 'Asia/Jakarta')->utc()]); // upcoming
    $mk(['lead_id' => $lead->id, 'follow_up_at' => Carbon::parse('2026-12-10 09:00', 'Asia/Jakarta')->utc(), 'follow_up_done_at' => now()]); // done: hidden
    $mk(['lead_id' => $lead->id]); // no follow-up: hidden

    $res = $this->getJson('/api/v1/crm/follow-ups')->assertOk();
    $res->assertJsonPath('data.counts', ['overdue' => 1, 'today' => 2, 'upcoming' => 1]);
    expect(collect($res->json('data.items'))->pluck('follow_up_state')->all())->toBe(['overdue', 'today', 'today', 'upcoming']);

    // Leads-only user: client follow-ups are left out.
    $leadsOnly = User::factory()->create();
    $leadsOnly->givePermissionTo('leads-list');
    Sanctum::actingAs($leadsOnly);
    $this->getJson('/api/v1/crm/follow-ups')->assertOk()->assertJsonPath('data.counts', ['overdue' => 1, 'today' => 1, 'upcoming' => 0]);
});

test('marks a follow-up done and reschedules it', function () {
    Sanctum::actingAs($this->user);
    $lead = crmLead();
    $id = $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call', 'follow_up_at' => now()->subHour()->toIso8601String()])->json('data.id');
    CrmActivity::whereKey($id)->update(['follow_up_notified_at' => now()]);

    $this->postJson("/api/v1/crm/activities/{$id}/follow-up-done")->assertOk()->assertJsonPath('data.follow_up_state', 'done');
    $this->postJson("/api/v1/crm/activities/{$id}/follow-up-done", ['done' => false])->assertOk()->assertJsonPath('data.follow_up_done_at', null);

    // Same date kept: the reminder is not armed again.
    $current = CrmActivity::find($id)->follow_up_at->toIso8601String();
    $this->putJson("/api/v1/crm/activities/{$id}", ['type' => 'call', 'notes' => 'diedit', 'follow_up_at' => $current])->assertOk();
    expect(CrmActivity::find($id)->follow_up_notified_at)->not->toBeNull();

    // New date: open again and remind again.
    $this->putJson("/api/v1/crm/activities/{$id}", ['type' => 'call', 'follow_up_at' => now()->addDays(2)->toIso8601String()])->assertOk()
        ->assertJsonPath('data.follow_up_state', 'upcoming');
    expect(CrmActivity::find($id)->follow_up_notified_at)->toBeNull();

    $this->deleteJson("/api/v1/crm/activities/{$id}")->assertOk();
    expect(CrmActivity::count())->toBe(0);
});

test('reminder command notifies the creator once per due follow-up', function () {
    Notification::fake();
    $lead = crmLead(['name' => 'Klinik Senyum']);
    $mk = fn (array $a) => CrmActivity::create(array_merge(['lead_id' => $lead->id, 'type' => 'call', 'occurred_at' => now(), 'created_by' => $this->user->id], $a));
    $due = $mk(['follow_up_at' => now()->subMinutes(2), 'follow_up_note' => 'Tanya budget']);
    $mk(['follow_up_at' => now()->addHour()]); // not yet
    $mk(['follow_up_at' => now()->subDay(), 'follow_up_done_at' => now()]); // done
    // Made by the system (website enquiry): goes to everyone who can edit leads.
    $mk(['follow_up_at' => now()->subDay(), 'created_by' => null]);

    $this->artisan('crm:send-follow-up-reminders')->assertSuccessful();
    Notification::assertSentToTimes($this->user, CrmFollowUpDue::class, 2);
    Notification::assertSentTo($this->user, CrmFollowUpDue::class, function ($n) use ($due) {
        $data = $n->toArray($this->user);

        return $data['crm_activity_id'] === $due->id
            && $data['title'] === 'Waktunya follow-up: Klinik Senyum'
            && str_starts_with($data['message'], 'Tanya budget');
    });

    $this->artisan('crm:send-follow-up-reminders')->assertSuccessful();
    Notification::assertSentToTimes($this->user, CrmFollowUpDue::class, 2); // each reminded once
});

test('the API stores +07:00 times as the same moment', function () {
    Sanctum::actingAs($this->user);
    $lead = crmLead();
    $id = $this->postJson('/api/v1/crm/activities', ['lead_id' => $lead->id, 'type' => 'call', 'occurred_at' => '2026-12-18T09:00:00+07:00', 'follow_up_at' => '2026-12-20T14:30:00+07:00'])->json('data.id');

    $a = CrmActivity::find($id);
    expect($a->occurred_at->utc()->format('Y-m-d H:i'))->toBe('2026-12-18 02:00')
        ->and($a->follow_up_at->utc()->format('Y-m-d H:i'))->toBe('2026-12-20 07:30');
    $this->getJson('/api/v1/crm/activities?lead_id='.$lead->id)->assertJsonPath('data.0.follow_up_at', '2026-12-20T07:30:00+00:00');
});

test('follow-ups of a deleted lead are no longer listed or reminded', function () {
    Sanctum::actingAs($this->user);
    Notification::fake();
    $lead = crmLead();
    CrmActivity::create(['lead_id' => $lead->id, 'type' => 'call', 'occurred_at' => now(), 'follow_up_at' => now()->subHour(), 'created_by' => $this->user->id]);
    $lead->delete();

    $this->getJson('/api/v1/crm/follow-ups')->assertOk()->assertJsonPath('data.counts.overdue', 0)->assertJsonCount(0, 'data.items');
    $this->artisan('crm:send-follow-up-reminders')->assertSuccessful();
    Notification::assertNothingSent();
});
