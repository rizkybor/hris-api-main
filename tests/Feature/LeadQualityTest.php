<?php

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $permissions = ['leads-menu', 'leads-list', 'leads-edit'];
    foreach ($permissions as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    Role::firstOrCreate(['name' => 'sales', 'guard_name' => 'sanctum'])->givePermissionTo($permissions);
    $user = User::factory()->create();
    $user->assignRole('sales');
    Sanctum::actingAs($user);
});

function qualityLead(array $attrs = []): Lead
{
    static $n = 0;
    $n++;

    return Lead::create($attrs + ['place_id' => "Q{$n}", 'name' => "Distributor {$n}", 'category' => 'Distributor', 'has_website' => true, 'first_seen_at' => now()]);
}

test('reaching a stage dates it and every stage before it, once', function () {
    $lead = qualityLead();
    Carbon::setTestNow('2026-12-01 09:00');
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'contacted'])->assertOk();

    Carbon::setTestNow('2026-12-05 09:00');
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'qualified'])
        ->assertOk()
        ->assertJsonPath('data.stage_dates.contacted', '2026-12-01T09:00:00.000000Z')
        ->assertJsonPath('data.stage_dates.interested', '2026-12-05T09:00:00.000000Z') // skipped, dated when passed
        ->assertJsonPath('data.stage_dates.proposal', null);

    // Lost later: the funnel still knows it was qualified.
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'not_interested'])->assertOk();
    expect($lead->refresh()->qualified_at)->not->toBeNull()->and($lead->won_at)->toBeNull();
    Carbon::setTestNow();
});

test('the qualification checklist is saved and scored, unknown items rejected', function () {
    $lead = qualityLead();

    $this->putJson("/api/v1/leads/{$lead->id}", ['qualification' => ['need' => true, 'decision_maker' => true, 'budget' => false, 'timeline' => true]])
        ->assertOk()
        ->assertJsonPath('data.qualification_score', 3)
        ->assertJsonPath('data.qualification.budget', false);

    $this->putJson("/api/v1/leads/{$lead->id}", ['qualification' => ['vibes' => true]])->assertStatus(422);
});

test('the report shows the funnel for leads contacted in the period, by category', function () {
    Carbon::setTestNow('2026-12-10 09:00');
    $make = function (string $category, string $status, int $daysAgo = 2) {
        Carbon::setTestNow(now()->subDays($daysAgo));
        $lead = qualityLead(['category' => $category]);
        $lead->update(['status' => 'contacted']);
        Carbon::setTestNow(now()->addDays($daysAgo));
        if ($status !== 'contacted') {
            $lead->update(['status' => $status]);
        }

        return $lead;
    };
    $make('Galangan Kapal', 'deal');
    $make('Galangan Kapal', 'qualified');
    $make('Distributor', 'interested');
    $make('Distributor', 'not_interested');
    $make('Distributor', 'contacted');
    $make('Distributor', 'qualified', 60); // contacted outside the 30-day period

    $funnel = $this->getJson('/api/v1/leads/report?days=30')->assertOk()->json('data.funnel');

    expect(collect($funnel['steps'])->pluck('total', 'stage')->all())->toBe(['contacted' => 5, 'interested' => 3, 'qualified' => 2, 'proposal' => 1, 'deal' => 1])
        ->and($funnel['steps'][2]['rate'])->toEqual(66.7)
        ->and($funnel['lost'])->toBe(1)
        ->and($funnel['qualified_rate'])->toEqual(40)
        ->and($funnel['median_days']['contacted_to_qualified'])->toEqual(2)
        ->and($funnel['by_category'][0])->toMatchArray(['label' => 'Galangan Kapal', 'contacted' => 2, 'qualified' => 2, 'deal' => 1, 'rate' => 100])
        ->and($funnel['by_category'][1])->toMatchArray(['label' => 'Distributor', 'contacted' => 3, 'qualified' => 0]);
    Carbon::setTestNow();
});

test('new pipeline statuses are accepted and bulk edit cannot touch the checklist', function () {
    $lead = qualityLead();
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'proposal'])->assertOk()->assertJsonPath('data.status', 'proposal');

    $this->postJson('/api/v1/leads/bulk-update', ['ids' => [$lead->id], 'data' => ['status' => 'deal', 'qualification' => ['need' => true]]])->assertOk();
    expect($lead->refresh()->status)->toBe('deal')->and($lead->qualification)->toBeNull()->and($lead->won_at)->not->toBeNull();
});
