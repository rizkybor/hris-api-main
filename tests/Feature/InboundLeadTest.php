<?php

use App\Models\CrmActivity;
use App\Models\Lead;
use App\Models\Screening;
use App\Models\ScreeningTemplate;
use App\Models\User;
use App\Notifications\CrmFollowUpDue;
use App\Support\ScreeningDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $permissions = ['leads-menu', 'leads-list', 'leads-edit'];
    foreach ($permissions as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    Role::firstOrCreate(['name' => 'sales', 'guard_name' => 'sanctum'])->givePermissionTo($permissions);
    Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
    $this->sales = User::factory()->create();
    $this->sales->assignRole('sales');

    // The default questions, all optional so a short answer can be sent.
    $definition = ScreeningDefaults::template();
    foreach ($definition['sections'] as &$section) {
        foreach ($section['questions'] as &$question) {
            $question['required'] = false;
        }
    }
    ScreeningTemplate::create(['name' => 'Default', 'definition' => $definition, 'is_default' => true]);
});

function sendScreening($test, array $contact, array $extra = [])
{
    return $test->postJson('/api/v1/public/screening', ['lang' => 'id', 'contact' => $contact, 'answers' => ['needs' => ['system']]] + $extra)->assertCreated();
}

test('a website enquiry becomes a warm lead with a follow-up due now', function () {
    sendScreening($this, ['name' => 'Budi Santoso', 'company' => 'PT Bahari Supply', 'email' => 'budi@bahari.co.id', 'phone' => '0812-3456-7890'], ['ref' => 'instagram']);

    $lead = Lead::sole();
    expect($lead->name)->toBe('PT Bahari Supply')
        ->and($lead->status)->toBe('interested')
        ->and($lead->source)->toBe('instagram')
        ->and($lead->contact_name)->toBe('Budi Santoso')
        ->and($lead->contact_whatsapp)->toBe('6281234567890')
        ->and($lead->email)->toBe('budi@bahari.co.id')
        ->and($lead->interested_at)->not->toBeNull()
        ->and(Screening::sole()->lead_id)->toBe($lead->id);

    $followUp = CrmActivity::where('lead_id', $lead->id)->openFollowUp()->sole();
    expect($followUp->type)->toBe('note')
        ->and($followUp->follow_up_at->lte(now()))->toBeTrue()
        ->and($followUp->notes)->toContain(Screening::sole()->code);

    // The bell reminder reaches whoever can edit leads (no one logged it).
    $this->artisan('crm:send-follow-up-reminders')->assertSuccessful();
    Notification::assertSentTo($this->sales, CrmFollowUpDue::class);
});

test('someone already in the list is updated, not added twice', function () {
    $known = Lead::create(['place_id' => 'ChIJknown', 'name' => 'Bahari Supply', 'phone' => '+62 812 3456 7890', 'status' => 'not_interested', 'source' => 'google_maps', 'has_website' => false, 'first_seen_at' => now()]);

    sendScreening($this, ['name' => 'Budi', 'phone' => '081234567890']);

    expect(Lead::count())->toBe(1)
        ->and($known->refresh()->status)->toBe('interested')
        ->and($known->source)->toBe('google_maps') // where it was found first
        ->and($known->contact_name)->toBe('Budi')
        ->and($known->lost_reason)->toBeNull();
});

test('the ref tag maps to a lead source, plain tags kept, anything else is the website', function () {
    sendScreening($this, ['name' => 'A', 'email' => 'a@x.id']);
    sendScreening($this, ['name' => 'B', 'email' => 'b@x.id'], ['ref' => 'l.instagram.com']);
    sendScreening($this, ['name' => 'C', 'email' => 'c@x.id'], ['ref' => 'linkedin']);
    sendScreening($this, ['name' => 'D', 'email' => 'd@x.id'], ['ref' => '<script>']);

    expect(Lead::orderBy('id')->pluck('source')->all())->toBe(['website', 'instagram', 'linkedin', 'website']);
});

test('sales can add a lead by hand, with a duplicate check that can be overridden', function () {
    Sanctum::actingAs($this->sales);

    $this->postJson('/api/v1/leads', [
        'name' => 'CV Kapal Jaya', 'category' => 'Ship chandler', 'source' => 'instagram', 'status' => 'interested',
        'contact_name' => 'Rina', 'contact_phone' => '0813 1111 2222', 'notes' => 'DM IG tanya sistem order',
    ])->assertCreated()
        ->assertJsonPath('data.source', 'instagram')
        ->assertJsonPath('data.status', 'interested')
        ->assertJsonPath('data.contact_whatsapp', '6281311112222');

    $this->postJson('/api/v1/leads', ['name' => 'Kapal Jaya lagi', 'phone' => '+6281311112222'])
        ->assertStatus(409)->assertJsonPath('data.name', 'CV Kapal Jaya');
    $this->postJson('/api/v1/leads', ['name' => 'Kapal Jaya cabang', 'phone' => '+6281311112222', 'force' => true])->assertCreated();
    expect(Lead::count())->toBe(2);

    $this->postJson('/api/v1/leads', ['category' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('name');

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/v1/leads', ['name' => 'X'])->assertForbidden();
});
