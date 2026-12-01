<?php

use App\Models\BankAccount;
use App\Models\CompanyAbout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $permissions = ['company-about-menu', 'company-about-create', 'company-about-edit'];
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'sanctum']);
    }
    Role::firstOrCreate(['name' => 'admin-company', 'guard_name' => 'sanctum'])->givePermissionTo($permissions);
    $user = User::factory()->create();
    $user->assignRole('admin-company');
    Sanctum::actingAs($user);
});

test('KBLI rows are saved with the company, trimmed, and empty rows dropped', function () {
    $this->postJson('/api/v1/company-about', [
        'name' => 'Jendela Cakra Digital',
        'kbli' => [
            ['code_2020' => ' 62024 ', 'title_2020' => 'Aktivitas Konsultasi dan Perancangan Internet of Things (IoT)', 'code_2025' => '62204', 'title_2025' => 'Aktivitas Konsultansi dan Perancangan Internet of Things (IoT)'],
            ['code_2020' => '', 'title_2020' => ' ', 'code_2025' => null, 'title_2025' => ''],
        ],
    ])->assertSuccessful();

    $company = CompanyAbout::sole();
    expect($company->kbli)->toHaveCount(1)
        ->and($company->kbli[0]['code_2020'])->toBe('62024')
        ->and($company->kbli[0]['code_2025'])->toBe('62204');

    $this->getJson("/api/v1/company-about/{$company->id}")->assertOk()
        ->assertJsonPath('data.kbli.0.title_2025', 'Aktivitas Konsultansi dan Perancangan Internet of Things (IoT)');
});

test('an update replaces the KBLI rows only when they are sent, and codes are digits', function () {
    $company = CompanyAbout::create(['name' => 'JCD', 'kbli' => [['code_2020' => '62019', 'title_2020' => 'Aktivitas Pemrograman Komputer Lainnya', 'code_2025' => null, 'title_2025' => null]]]);

    $this->putJson("/api/v1/company-about/{$company->id}", ['phone' => '0812'])->assertOk();
    expect($company->fresh()->kbli)->toHaveCount(1);

    $this->putJson("/api/v1/company-about/{$company->id}", ['kbli' => [['code_2020' => '62O24']]])
        ->assertUnprocessable()->assertJsonValidationErrors('kbli.0.code_2020');

    $this->putJson("/api/v1/company-about/{$company->id}", ['kbli' => []])->assertOk()->assertJsonPath('data.kbli', []);
    expect($company->fresh()->kbli)->toBeNull();
});

test('the company profile lists the bank accounts from the Bank Accounts master', function () {
    $company = CompanyAbout::create(['name' => 'JCD']);
    BankAccount::create(['bank_name' => 'Bank Mandiri', 'bank_code' => '008', 'account_number' => '1234567890', 'swift_code' => 'BMRIIDJA']);
    BankAccount::create(['bank_name' => 'BCA', 'account_number' => '0987654321']);

    $this->getJson("/api/v1/company-about/{$company->id}")->assertOk()
        ->assertJsonCount(2, 'data.bank_accounts')
        ->assertJsonPath('data.bank_accounts.0.bank_name', 'BCA')
        ->assertJsonPath('data.bank_accounts.1.account_number', '1234567890')
        ->assertJsonPath('data.bank_accounts.1.swift_code', 'BMRIIDJA');
});
