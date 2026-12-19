<?php

use App\Exports\Leads\LeadColumns;
use App\Interfaces\LeadRepositoryInterface;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $permissions = ['leads-menu', 'leads-list', 'leads-edit', 'leads-search', 'leads-setting'];
    foreach ($permissions as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    Role::firstOrCreate(['name' => 'sales', 'guard_name' => 'sanctum'])->givePermissionTo($permissions);
    $this->user = User::factory()->create();
    $this->user->assignRole('sales');
    Sanctum::actingAs($this->user);
});

function sourceLead(array $attrs = []): Lead
{
    static $n = 0;
    $n++;

    return Lead::create($attrs + ['place_id' => "S{$n}", 'name' => "Lead {$n}", 'category' => 'Ship chandler', 'source' => 'google_maps', 'has_website' => true, 'first_seen_at' => now()]);
}

function csvFile(string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'src').'.csv';
    file_put_contents($path, $content);

    return new UploadedFile($path, 'leads.csv', 'text/csv', null, true);
}

test('the source is filled in from where the lead came from and never overwritten', function () {
    $repo = app(LeadRepositoryInterface::class);
    $repo->upsertScraped([
        ['place_id' => 'ChIJmaps', 'name' => 'Dari Maps'],
        ['place_id' => 'serper:kapal.id', 'name' => 'Dari Google'],
    ], 'Ship chandler', 'Batam');
    expect(Lead::where('place_id', 'ChIJmaps')->value('source'))->toBe('google_maps')
        ->and(Lead::where('place_id', 'serper:kapal.id')->value('source'))->toBe('google_search');

    $csv = "Nama Bisnis,Telepon,Sumber\n"
        ."Kapal Satu,0811,\n"
        ."Kapal Dua,0812,Referensi\n"
        ."Kapal Tiga,0813,Pameran Maritim 2026\n";
    $this->post('/api/v1/leads/import-csv', ['file' => csvFile($csv)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.new', 3);
    expect(Lead::where('name', 'Kapal Satu')->value('source'))->toBe('import')
        ->and(Lead::where('name', 'Kapal Dua')->value('source'))->toBe('referral')
        ->and(Lead::where('name', 'Kapal Tiga')->value('source'))->toBe('Pameran Maritim 2026');

    // Sales corrected it by hand: a re-upload or a rerun keeps it.
    Lead::where('name', 'Kapal Satu')->first()->update(['source' => 'instagram']);
    $this->post('/api/v1/leads/import-csv', ['file' => csvFile(str_replace('Kapal Satu,0811,', 'Kapal Satu,0811,Website', $csv))], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.updated', 3);
    $repo->upsertScraped([['place_id' => 'ChIJmaps', 'name' => 'Dari Maps']], null, null);
    expect(Lead::where('name', 'Kapal Satu')->value('source'))->toBe('instagram')
        ->and(Lead::where('place_id', 'ChIJmaps')->value('source'))->toBe('google_maps');
});

test('a lost lead keeps why and since when, and drops it when it comes back', function () {
    Carbon::setTestNow('2026-12-21 03:00');
    $lead = sourceLead(['status' => 'contacted']);

    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'not_interested', 'lost_reason' => 'has_vendor', 'lost_note' => 'Pakai sistem dari grup'])
        ->assertOk()
        ->assertJsonPath('data.lost_reason', 'has_vendor')
        ->assertJsonPath('data.lost_note', 'Pakai sistem dari grup');
    expect($lead->refresh()->lost_at->toDateTimeString())->toBe('2026-12-21 03:00:00');

    // Free text is fine too (dynamic, not a fixed list).
    $this->putJson("/api/v1/leads/{$lead->id}", ['lost_reason' => 'Kantor pusat yang putuskan'])->assertOk()->assertJsonPath('data.lost_reason', 'Kantor pusat yang putuskan');

    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'interested'])
        ->assertOk()->assertJsonPath('data.lost_reason', null)->assertJsonPath('data.lost_note', null)->assertJsonPath('data.lost_at', null);

    // Bulk: mark several as lost with one reason.
    $other = sourceLead(['status' => 'contacted']);
    $this->postJson('/api/v1/leads/bulk-update', ['ids' => [$lead->id, $other->id], 'data' => ['status' => 'not_interested', 'lost_reason' => 'no_response']])->assertOk();
    expect(Lead::whereIn('id', [$lead->id, $other->id])->where('lost_reason', 'no_response')->whereNotNull('lost_at')->count())->toBe(2);

    // A reason on a lead that is not lost is meaningless: it is dropped.
    $open = sourceLead(['status' => 'interested']);
    $this->putJson("/api/v1/leads/{$open->id}", ['lost_reason' => 'budget'])->assertOk()->assertJsonPath('data.lost_reason', null);
});

test('the list filters on source and lost reason; options include typed-in values', function () {
    sourceLead(['name' => 'Ref', 'source' => 'referral']);
    sourceLead(['name' => 'Expo', 'source' => 'Pameran Maritim 2026', 'status' => 'not_interested', 'lost_reason' => 'budget']);
    sourceLead(['name' => 'Maps']);

    $this->getJson('/api/v1/leads/all/paginated?row_per_page=25&source=referral')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.name', 'Ref');
    $this->getJson('/api/v1/leads/all/paginated?row_per_page=25&lost_reason=budget')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.name', 'Expo');

    $options = $this->getJson('/api/v1/leads/filter-options')->assertOk()->json('data');
    expect($options['sources'])->toContain('google_maps', 'referral', 'Pameran Maritim 2026')
        ->and($options['sources'][0])->toBe('google_maps')
        ->and($options['lost_reasons'])->toContain('no_response', 'budget');
});

test('the report shows which sources bring qualified leads and why leads are lost', function () {
    Carbon::setTestNow('2026-12-21 03:00');
    sourceLead(['source' => 'referral', 'status' => 'qualified']);
    sourceLead(['source' => 'referral', 'status' => 'deal']);
    sourceLead(['status' => 'contacted']);
    sourceLead(['status' => 'contacted']);
    sourceLead();
    sourceLead(['status' => 'not_interested', 'lost_reason' => 'no_response']); // lost right after the first contact
    $lost = sourceLead(['status' => 'interested']);
    $lost->update(['status' => 'not_interested', 'lost_reason' => 'budget']);
    sourceLead(['status' => 'not_interested']); // no reason given

    $report = $this->getJson('/api/v1/leads/report?days=30')->assertOk()->json('data');

    expect($report['by_source'][0])->toBe(['source' => 'referral', 'total' => 2, 'contacted' => 2, 'qualified' => 2, 'deal' => 1, 'rate' => 100])
        ->and($report['by_source'][1])->toMatchArray(['source' => 'google_maps', 'total' => 6, 'contacted' => 5, 'qualified' => 0, 'rate' => 0.0]);

    expect($report['lost']['total'])->toBe(3)
        ->and($report['lost']['without_reason'])->toBe(1)
        ->and(collect($report['lost']['reasons'])->keyBy('reason')->all())->toMatchArray([
            'budget' => ['reason' => 'budget', 'total' => 1, 'share' => 33.3, 'after_interest' => 1],
            'no_response' => ['reason' => 'no_response', 'total' => 1, 'share' => 33.3, 'after_interest' => 0],
        ])
        ->and(collect($report['lost']['by_stage'])->pluck('total', 'stage')->all())->toBe(['contacted' => 2, 'interested' => 1]);
});

test('the export carries the source and lost reason, and the template offers the source', function () {
    sourceLead(['name' => 'Kapal Ref', 'source' => 'referral', 'status' => 'not_interested', 'lost_reason' => 'timing', 'lost_note' => 'Tahun depan']);

    $response = $this->get('/api/v1/leads/export', ['Accept' => 'application/json'])->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $rows = IOFactory::load($path)->getSheet(0)->toArray();
    $row = array_combine($rows[0], $rows[1]);
    expect($row['Sumber'])->toBe('Referensi')->and($row['Alasan Gagal'])->toBe('Belum waktunya — Tahun depan');

    $template = $this->get('/api/v1/leads/import-template', ['Accept' => 'application/json'])->assertOk();
    file_put_contents($path, $template->streamedContent());
    $sheet = IOFactory::load($path)->getSheet(0);
    $col = LeadColumns::letter(LeadColumns::TEMPLATE, 'Sumber');
    expect($sheet->getCell("{$col}1")->getValue())->toBe('Sumber')
        ->and($sheet->getCell("{$col}2")->getDataValidation()->getFormula1())->toContain('Referensi');
});

test('migration backfills the source from the place id', function () {
    Lead::query()->insert([
        ['place_id' => 'serper:a.id', 'name' => 'A', 'status' => 'new', 'has_website' => true, 'review_count' => 0, 'created_at' => now(), 'updated_at' => now()],
        ['place_id' => 'manual-abc', 'name' => 'B', 'status' => 'not_interested', 'has_website' => false, 'review_count' => 0, 'created_at' => now(), 'updated_at' => now()],
        ['place_id' => 'ChIJx', 'name' => 'C', 'status' => 'new', 'has_website' => false, 'review_count' => 0, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $migration = require database_path('migrations/2026_12_21_000001_add_source_and_lost_reason_to_leads.php');
    $migration->down();
    $migration->up();

    expect(Lead::pluck('source', 'name')->all())->toBe(['A' => 'google_search', 'B' => 'import', 'C' => 'google_maps'])
        ->and(Lead::where('name', 'B')->value('lost_at'))->not->toBeNull();
});
