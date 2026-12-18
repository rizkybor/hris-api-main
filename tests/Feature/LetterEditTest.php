<?php

use App\Models\DivisionCode;
use App\Models\Letter;
use App\Models\LetterCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['letter-create', 'letter-edit', 'letter-list'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'sanctum']);
    }
    Role::firstOrCreate(['name' => 'letters', 'guard_name' => 'sanctum'])->givePermissionTo(['letter-create', 'letter-edit', 'letter-list']);
    $user = User::factory()->create();
    $user->assignRole('letters');
    Sanctum::actingAs($user);

    $this->bast = LetterCode::firstOrCreate(['code' => 'BAST'], ['name' => 'Berita Acara Serah Terima']);
    $this->division = DivisionCode::firstOrCreate(['code' => 'OPS'], ['name' => 'Operasional']);

    $this->createLetter = fn (array $extra = []) => $this->postJson('/api/v1/letters', [
        'letter_code_id' => $this->bast->id,
        'division_code_id' => $this->division->id,
        'type' => 'E',
        'date' => '2026-12-10',
        'subject' => 'Serah terima aplikasi',
        'body' => '<p>Isi BAST</p>',
        'signatory_name' => 'Rizky',
        'signatory_title' => 'Direktur Utama',
        ...$extra,
    ])->assertCreated()->json('data');
});

test('the date of an issued letter can be edited; the number follows the new month', function () {
    $letter = ($this->createLetter)();
    expect($letter['letter_number'])->toBe('001/E/BAST-JCD/OPS/XII/2026');

    $this->putJson("/api/v1/letters/{$letter['id']}", ['date' => '2026-11-28'])
        ->assertOk()
        ->assertJsonPath('data.letter_number', '001/E/BAST-JCD/OPS/XI/2026')
        ->assertJsonPath('data.sequence', 1);

    expect(Letter::find($letter['id'])->date->toDateString())->toBe('2026-11-28');
});

test('moving a letter to another year takes that year\'s next number', function () {
    $letter = ($this->createLetter)();

    $this->putJson("/api/v1/letters/{$letter['id']}", ['date' => '2027-01-04'])
        ->assertOk()
        ->assertJsonPath('data.letter_number', '001/E/BAST-JCD/OPS/I/2027')
        ->assertJsonPath('data.year', 2027);

    // The 2026 sequence is not reused: the next 2026 BAST is 002.
    expect(($this->createLetter)()['letter_number'])->toBe('002/E/BAST-JCD/OPS/XII/2026');
});

test('an edit without a date leaves the number alone', function () {
    $letter = ($this->createLetter)();

    $this->putJson("/api/v1/letters/{$letter['id']}", ['subject' => 'Judul baru'])
        ->assertOk()
        ->assertJsonPath('data.letter_number', '001/E/BAST-JCD/OPS/XII/2026')
        ->assertJsonPath('data.subject', 'Judul baru');
});

test('a two-party BAST prints both signature blocks', function () {
    $letter = Letter::with(['letterCode', 'divisionCode'])->find(($this->createLetter)([
        'second_party_name' => 'PT Klien Maju',
        'second_party_signatory_name' => 'Budi Santoso',
        'second_party_signatory_title' => 'Direktur',
    ])['id']);

    $html = view('pdf.bast', ['letter' => $letter])->render();

    expect($html)->toContain('PIHAK PERTAMA', 'PIHAK KEDUA', 'PT Klien Maju', 'Budi Santoso', 'Direktur');
});

test('a BAST without a second party keeps the single company signature', function () {
    $letter = Letter::with(['letterCode', 'divisionCode'])->find(($this->createLetter)()['id']);

    $html = view('pdf.bast', ['letter' => $letter])->render();

    expect($html)->toContain('Direktur Utama,')->not->toContain('PIHAK KEDUA');
});
