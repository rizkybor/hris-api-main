<?php

use App\Models\InfrastructureTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('lists infrastructure tools by latest expiry year first, undated last', function () {
    $this->seed();
    $user = User::factory()->create();
    $user->assignRole(Role::where('name', 'admin')->first() ?? Role::first());
    Sanctum::actingAs($user);

    foreach (['2026-05-01' => 'A', null => 'None', '2028-01-10' => 'C', '2027-12-31' => 'B'] as $date => $name) {
        InfrastructureTool::create([
            'tech_stack_component' => $name,
            'vendor' => 'V',
            'monthly_fee' => 0,
            'annual_fee' => 0,
            'expired_date' => $date ?: null,
            'status' => 'active',
        ]);
    }

    $names = collect($this->getJson('/api/v1/infrastructure-tools/all/paginated?row_per_page=50')->assertOk()->json('data.data'))
        ->pluck('tech_stack_component')->all();

    expect($names)->toBe(['C', 'B', 'A', 'None']);
});
