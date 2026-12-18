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

test('follow-up priority: cold proposals and qualified first, then interested, then new from top categories', function () {
    Carbon::setTestNow('2026-12-18 09:00');
    $at = function (string $status, int $daysAgo, array $attrs = []) {
        Carbon::setTestNow(now()->subDays($daysAgo));
        $lead = qualityLead($attrs);
        if ($status !== 'new') {
            $lead->update(['status' => $status]);
        }
        Carbon::setTestNow('2026-12-18 09:00');

        return $lead;
    };

    $qualifiedCold = $at('qualified', 10, ['name' => 'Q cold']);
    $proposalCold = $at('proposal', 8, ['name' => 'P cold']);
    $at('proposal', 2, ['name' => 'P warm']); // contacted recently: not yet
    $talked = $at('qualified', 20, ['name' => 'Q talked']);
    $talked->activities()->create(['type' => 'call', 'occurred_at' => now()->subDay(), 'notes' => 'Diskusi demo']);
    $planned = $at('proposal', 30, ['name' => 'P planned']);
    $planned->activities()->create(['type' => 'call', 'occurred_at' => now()->subDays(30), 'follow_up_at' => now()->addDays(2)]);
    $interested = $at('interested', 4, ['name' => 'Interested']);

    // Shipyards turn into qualified leads, distributors don't (yet).
    $at('deal', 40, ['category' => 'Galangan Kapal']);
    $at('not_interested', 40, ['category' => 'Distributor']);
    $at('not_interested', 40, ['category' => 'Distributor']);
    $distributor = $at('new', 1, ['name' => 'Distributor baru', 'category' => 'Distributor', 'review_count' => 500]);
    $shipyard = $at('new', 60, ['name' => 'Galangan lama', 'category' => 'Galangan Kapal', 'review_count' => 3]); // found long ago, still listed

    $rows = collect($this->getJson('/api/v1/leads/report?days=7')->assertOk()->json('data.priority'));

    expect($rows->pluck('name')->take(5)->all())->toBe(['P cold', 'Q cold', 'Interested', 'Galangan lama', 'Distributor baru'])
        ->and($rows->pluck('name'))->not->toContain('P warm', 'Q talked', 'P planned')
        ->and($rows[0]['priority_reason'])->toBe(['type' => 'stale_proposal', 'days' => 8])
        ->and($rows[2]['priority_reason']['type'])->toBe('qualify')
        ->and($rows[3]['priority_reason'])->toBe(['type' => 'top_category'])
        ->and($rows[4]['priority_reason'])->toBe(['type' => 'new']);
    Carbon::setTestNow();
});
