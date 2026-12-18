<?php

use App\Exports\Leads\LeadColumns;
use App\Interfaces\LeadRepositoryInterface;
use App\Jobs\FindLeadEmailsJob;
use App\Jobs\RunLeadSearchJob;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadCategory;
use App\Models\LeadFinderSetting;
use App\Models\LeadSearchRun;
use App\Models\User;
use App\Services\Leads\ApifyService;
use App\Services\Leads\LeadEmailFinder;
use App\Services\Leads\LeadMessageTemplates;
use App\Support\WebsitePlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const LEAD_PERMISSIONS = ['leads-menu', 'leads-list', 'leads-edit', 'leads-delete', 'leads-search', 'leads-convert', 'leads-setting'];

beforeEach(function () {
    $role = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
    foreach (LEAD_PERMISSIONS as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    $role->givePermissionTo(LEAD_PERMISSIONS);
    $this->user = User::factory()->create();
    $this->user->assignRole('manager');
});

function makeLead(array $attrs = []): Lead
{
    static $n = 0;
    $n++;

    return Lead::create(array_merge([
        'place_id' => "ChIJ{$n}",
        'name' => "Bisnis {$n}",
        'category' => 'Klinik Gigi',
        'location' => 'Jakarta Selatan',
        'phone' => '0812-3456-789',
        'has_website' => false,
        'review_count' => $n,
        'status' => 'new',
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ], $attrs));
}

test('unauthenticated user cannot list leads', function () {
    $this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->assertStatus(401);
});

test('user without leads permission is forbidden', function () {
    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->assertStatus(403);
});

test('list is paginated, filterable and sorted by the priority rule', function () {
    Sanctum::actingAs($this->user);
    makeLead(['has_website' => true, 'website' => 'https://a.id', 'review_count' => 999]);
    makeLead(['review_count' => 5]);
    makeLead(['review_count' => 50, 'category' => 'Bengkel Motor']);

    // Default priority rule ignores the website: most reviewed first.
    $res = $this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->assertOk();
    expect(collect($res->json('data.data'))->pluck('review_count')->all())->toBe([999, 50, 5]);

    // Website pitch (Leads settings): no website first, then most reviewed.
    LeadFinderSetting::query()->create(['priority_website' => 'without', 'priority_contact' => 'any']);
    $res = $this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->assertOk();
    expect(collect($res->json('data.data'))->pluck('review_count')->all())->toBe([50, 5, 999]);
    expect($res->json('data.data.0.whatsapp_number'))->toBe('628123456789');

    $res = $this->getJson('/api/v1/leads/all/paginated?row_per_page=10&category=Bengkel%20Motor')->assertOk();
    expect($res->json('data.meta.total'))->toBe(1);

    $res = $this->getJson('/api/v1/leads/all/paginated?row_per_page=10&has_website=1')->assertOk();
    expect($res->json('data.meta.total'))->toBe(1);
});

test('lead can be updated and deleted', function () {
    Sanctum::actingAs($this->user);
    $lead = makeLead();

    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'contacted', 'notes' => 'telp senin'])
        ->assertOk()->assertJsonPath('data.status', 'contacted');
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'bogus'])->assertStatus(422);

    $this->deleteJson("/api/v1/leads/{$lead->id}")->assertOk();
    expect(Lead::find($lead->id))->toBeNull();
    $this->deleteJson("/api/v1/leads/{$lead->id}")->assertStatus(404);
});

test('bulk update and bulk delete', function () {
    Sanctum::actingAs($this->user);
    $a = makeLead();
    $b = makeLead();
    $c = makeLead();

    $this->postJson('/api/v1/leads/bulk-update', ['ids' => [$a->id, $b->id], 'data' => ['status' => 'interested']])
        ->assertOk()->assertJsonPath('data.updated', 2);
    expect($a->fresh()->status)->toBe('interested')->and($c->fresh()->status)->toBe('new');

    $this->postJson('/api/v1/leads/bulk-update', ['ids' => [$a->id], 'data' => ['status' => 'nope']])->assertStatus(422);

    $this->postJson('/api/v1/leads/bulk-delete', ['ids' => [$a->id, $c->id]])
        ->assertOk()->assertJsonPath('data.deleted', 2);
    expect(Lead::count())->toBe(1);
});

test('lead can be converted to a client exactly once', function () {
    Sanctum::actingAs($this->user);
    $lead = makeLead();
    $payload = ['name' => $lead->name, 'pic_name' => 'Pak Budi', 'pic_phone' => '08123456789'];

    $this->postJson("/api/v1/leads/{$lead->id}/convert-to-client", $payload)
        ->assertStatus(201)->assertJsonPath('data.status', 'deal');
    $client = Client::where('name', $lead->name)->first();
    expect($client)->not->toBeNull()->and($lead->fresh()->client_id)->toBe($client->id);

    $this->postJson("/api/v1/leads/{$lead->id}/convert-to-client", $payload)->assertStatus(422);
    $this->postJson("/api/v1/leads/{$lead->id}/convert-to-client", [])->assertStatus(422);
});

test('scraper upsert updates instead of duplicating, flags new websites, keeps deleted leads deleted', function () {
    $repo = app(LeadRepositoryInterface::class);
    $lead = makeLead(['place_id' => 'P1']);
    $gone = makeLead(['place_id' => 'P2']);
    $gone->delete();

    $result = $repo->upsertScraped([
        ['place_id' => 'P1', 'name' => 'Baru Nama', 'website' => 'https://x.id', 'review_count' => 10],
        ['place_id' => 'P2', 'name' => 'Dihapus'],
        ['place_id' => 'P3', 'name' => 'Lead Baru'],
    ], 'Apotek', 'Jakarta Barat');

    expect($result)->toBe(['new' => 1, 'updated' => 1]);
    $lead->refresh();
    expect($lead->has_website)->toBeTrue()->and($lead->website_detected_at)->not->toBeNull()
        ->and($lead->category)->toBe('Klinik Gigi'); // original search context kept
    expect(Lead::find($gone->id))->toBeNull();
    expect(Lead::where('place_id', 'P3')->first()->category)->toBe('Apotek');
});

test('report summarises leads', function () {
    Sanctum::actingAs($this->user);
    makeLead();
    makeLead(['has_website' => true]);
    makeLead(['first_seen_at' => now()->subDays(30)]);

    $res = $this->getJson('/api/v1/leads/report?days=7')->assertOk();
    expect($res->json('data.summary.total'))->toBe(3)
        ->and($res->json('data.summary.new'))->toBe(2)
        ->and($res->json('data.summary.new_no_website'))->toBe(1)
        ->and($res->json('data.weekly_trend'))->toHaveCount(8)
        // Default priority rule ignores the website: both new leads count.
        ->and($res->json('data.priority_rule'))->toBe(['website' => 'any', 'contact' => 'any'])
        ->and($res->json('data.summary.new_priority'))->toBe(2)
        // The follow-up list is not limited to the period: the 30-day-old lead is still uncontacted.
        ->and($res->json('data.priority'))->toHaveCount(3);
});

test('the priority rule is a setting that drives the report and the list order', function () {
    Sanctum::actingAs($this->user);
    $noSite = makeLead(['name' => 'Tanpa Situs', 'review_count' => 1]);
    $withSite = makeLead(['name' => 'Ada Situs', 'has_website' => true, 'review_count' => 50, 'email' => 'sales@ada.co.id']);

    $this->putJson('/api/v1/leads/settings/priority', ['website' => 'nope', 'contact' => 'any'])->assertJsonValidationErrors('website');
    $this->getJson('/api/v1/leads/settings')->assertOk()->assertJsonPath('data.priority', ['website' => 'any', 'contact' => 'any']);

    // Website pitch: no website first.
    $this->putJson('/api/v1/leads/settings/priority', ['website' => 'without', 'contact' => 'any'])->assertOk()
        ->assertJsonPath('data', ['website' => 'without', 'contact' => 'any']);
    $report = $this->getJson('/api/v1/leads/report?days=7')->json('data');
    expect(collect($report['priority'])->pluck('id')->all())->toBe([$noSite->id])
        ->and($report['weekly_trend'][7]['priority'])->toBe(1);
    expect($this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->json('data.data.0.id'))->toBe($noSite->id);

    // Established companies reachable by email first.
    $this->putJson('/api/v1/leads/settings/priority', ['website' => 'with', 'contact' => 'email'])->assertOk();
    $report = $this->getJson('/api/v1/leads/report?days=7')->json('data');
    expect(collect($report['priority'])->pluck('id')->all())->toBe([$withSite->id])
        ->and($report['summary']['new_priority'])->toBe(1);
    expect($this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->json('data.data.0.id'))->toBe($withSite->id);

    Sanctum::actingAs(User::factory()->create());
    $this->putJson('/api/v1/leads/settings/priority', ['website' => 'any', 'contact' => 'any'])->assertForbidden();
});

test('settings categories and locations CRUD', function () {
    Sanctum::actingAs($this->user);
    $res = $this->getJson('/api/v1/leads/settings')->assertOk();
    // Google Maps: 20 original SME (19 now off) + 7 distributors; Google Search:
    // 10 maritime suppliers + 3 maritime buyers. Locations: 10 Maps + 10 Search.
    expect($res->json('data.categories'))->toHaveCount(40)->and($res->json('data.locations'))->toHaveCount(20);
    $active = collect($res->json('data.categories'))->where('is_active', true);
    expect($active->where('niche', 'sme'))->toHaveCount(8)
        ->and($active->where('niche', 'b2b'))->toHaveCount(13)
        ->and($active->where('niche', 'sme')->pluck('keyword'))->not->toContain('klinik gigi')
        ->and($active->pluck('keyword'))->toContain('distributor sembako', 'galangan kapal');

    $id = $this->postJson('/api/v1/leads/settings/categories', ['keyword' => 'salon', 'label' => 'Salon'])
        ->assertStatus(201)->json('data.id');
    $this->putJson("/api/v1/leads/settings/categories/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    $this->deleteJson("/api/v1/leads/settings/categories/{$id}")->assertOk();

    $id = $this->postJson('/api/v1/leads/settings/locations', ['name' => 'Bekasi'])->assertStatus(201)->json('data.id');
    $this->deleteJson("/api/v1/leads/settings/locations/{$id}")->assertOk();
});

test('starting a search queues a run and blocks a second one', function () {
    Queue::fake();
    config(['services.apify.token' => 'test-token']);
    Sanctum::actingAs($this->user);

    $this->postJson('/api/v1/leads/search-runs', ['limit' => 3])->assertStatus(201)->assertJsonPath('data.queries_total', 3);
    Queue::assertPushed(RunLeadSearchJob::class);
    $this->postJson('/api/v1/leads/search-runs')->assertStatus(409);

    $run = LeadSearchRun::first();
    $this->postJson("/api/v1/leads/search-runs/{$run->id}/cancel")->assertOk();
    expect($run->fresh()->status)->toBe('stopped');
});

test('search refuses to start without an Apify token', function () {
    config(['services.apify.token' => null]);
    Sanctum::actingAs($this->user);
    $this->postJson('/api/v1/leads/search-runs')->assertStatus(422);
});

test('search job scrapes via Apify within the free credit and stores leads', function () {
    config(['services.apify.token' => 'test-token', 'services.apify.allow_paid_usage' => false]);
    $run = LeadSearchRun::create([
        'status' => 'queued',
        'queries' => [['text' => 'apotek di Jakarta Barat', 'category' => 'Apotek', 'location' => 'Jakarta Barat']],
        'queries_total' => 1,
        'max_places_per_search' => 10,
    ]);

    Http::fake([
        'api.apify.com/v2/users/me/limits' => Http::response(['data' => ['limits' => ['maxMonthlyUsageUsd' => 5], 'current' => ['monthlyUsageUsd' => 1]]]),
        'api.apify.com/v2/acts/*' => Http::response(['data' => ['id' => 'r1', 'status' => 'RUNNING', 'defaultDatasetId' => 'd1']]),
        'api.apify.com/v2/actor-runs/*' => Http::response(['data' => ['id' => 'r1', 'status' => 'SUCCEEDED', 'defaultDatasetId' => 'd1']]),
        'api.apify.com/v2/datasets/*' => Http::response([
            ['searchString' => 'apotek di Jakarta Barat', 'placeId' => 'A1', 'title' => 'Apotek Sehat', 'phone' => '0811', 'reviewsCount' => 9],
            ['searchString' => 'apotek di Jakarta Barat', 'placeId' => 'A2', 'title' => 'Apotek Web', 'website' => 'https://w.id'],
        ]),
    ]);

    (new RunLeadSearchJob($run->id))->handle(app(ApifyService::class), app(LeadRepositoryInterface::class));

    $run->refresh();
    expect($run->status)->toBe('succeeded')->and($run->leads_new)->toBe(2)->and($run->places_found)->toBe(2);
    expect(Lead::where('place_id', 'A1')->first()->has_website)->toBeFalse();
    Http::assertSent(fn ($req) => str_contains($req->url(), 'maxTotalChargeUsd=3.90'));
});

test('search job stops when the free credit is used up', function () {
    config(['services.apify.token' => 'test-token', 'services.apify.allow_paid_usage' => false]);
    $run = LeadSearchRun::create([
        'status' => 'queued',
        'queries' => [['text' => 'x di y', 'category' => 'X', 'location' => 'Y']],
        'queries_total' => 1,
    ]);
    Http::fake(['api.apify.com/v2/users/me/limits' => Http::response(['data' => ['limits' => ['maxMonthlyUsageUsd' => 5], 'current' => ['monthlyUsageUsd' => 4.95]]])]);

    (new RunLeadSearchJob($run->id))->handle(app(ApifyService::class), app(LeadRepositoryInterface::class));

    expect($run->fresh()->status)->toBe('stopped');
    Http::assertNotSent(fn ($req) => str_contains($req->url(), '/acts/'));
});

test('leads:import loads a known-leads.json and is safe to rerun', function () {
    $path = tempnam(sys_get_temp_dir(), 'leads').'.json';
    file_put_contents($path, json_encode([
        'P9' => ['place_id' => 'P9', 'name' => 'Klinik X', 'category_query' => 'Klinik Gigi', 'location_query' => 'Jakarta Selatan', 'address' => 'Jl. A', 'phone' => '+62 812-1', 'website' => '', 'rating' => 4.5, 'review_count' => 12, 'business_status' => 'OPERATIONAL', 'maps_url' => 'https://maps', 'first_seen' => '2026-12-01T00:00:00Z'],
        'P10' => ['place_id' => 'P10', 'name' => 'Toko Y', 'category_query' => 'Toko Bangunan', 'location_query' => 'Tangerang Kota', 'address' => '', 'phone' => '', 'website' => 'https://y.id', 'rating' => '', 'review_count' => '', 'business_status' => '', 'maps_url' => ''],
    ]));

    $this->artisan('leads:import', ['path' => $path])->expectsOutputToContain('2 lead baru')->assertSuccessful();
    $this->artisan('leads:import', ['path' => $path])->expectsOutputToContain('0 lead baru, 2 diperbarui')->assertSuccessful();

    $lead = Lead::where('place_id', 'P9')->first();
    expect($lead->category)->toBe('Klinik Gigi')->and($lead->has_website)->toBeFalse()
        ->and($lead->first_seen_at->toDateString())->toBe('2026-12-01');
    expect(Lead::where('place_id', 'P10')->first()->has_website)->toBeTrue();
    unlink($path);
});

function csvUpload(string $content, string $name = 'leads.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

test('CSV from jcd-leads-finder is imported and re-upload updates instead of duplicating', function () {
    Sanctum::actingAs($this->user);
    $csv = "Nama Bisnis,Kategori,Area,Alamat,Telepon,Punya Website,URL Website,Rating,Jumlah Ulasan,Status Bisnis,Link Google Maps\n"
        ."Klinik A,Klinik Gigi,Jakarta Selatan,\"Jl. A, No 1\",+62 812-1111,TIDAK ADA,,4.9,120,OPERATIONAL,https://www.google.com/maps/search/?api=1&query=Klinik%20A&query_place_id=ChIJaaa\n"
        ."Toko B,Toko Bangunan,Tangerang Kota,Jl. B,,ya,https://b.id,4,8,OPERATIONAL,https://www.google.com/maps/search/?api=1&query=Toko%20B&query_place_id=ChIJbbb\n"
        ."Tanpa ID,Apotek,Jakarta Barat,,,TIDAK ADA,,,,,\n";

    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload($csv)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.rows', 3)->assertJsonPath('data.new', 3)->assertJsonPath('data.updated', 0)->assertJsonPath('data.skipped', 0);

    $a = Lead::where('place_id', 'ChIJaaa')->first();
    expect($a->name)->toBe('Klinik A')->and($a->address)->toBe('Jl. A, No 1')->and($a->rating)->toBe(4.9)
        ->and($a->review_count)->toBe(120)->and($a->has_website)->toBeFalse()->and($a->category)->toBe('Klinik Gigi');
    expect(Lead::where('place_id', 'ChIJbbb')->first()->has_website)->toBeTrue();

    $a->update(['status' => 'interested']);
    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload($csv)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.new', 0)->assertJsonPath('data.updated', 3);
    // A row without a Maps link is kept as a manual lead, matched on name + phone + address.
    expect(Lead::count())->toBe(3)->and($a->fresh()->status)->toBe('interested')
        ->and(Lead::where('name', 'Tanpa ID')->value('place_id'))->toStartWith('manual-');
});

test('CSV import accepts semicolon Excel files and Google Sheet exports with follow-up columns', function () {
    Sanctum::actingAs($this->user);
    $csv = "\xEF\xBB\xBFNama Bisnis;Telepon;Rating;Jumlah Ulasan;Status Follow-up;Catatan;Place ID\n"
        ."Gym C;'+62 813-2222;4,5;1.234;Tertarik;telp lagi;ChIJccc\n";

    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload($csv)], ['Accept' => 'application/json'])->assertOk();
    $c = Lead::where('place_id', 'ChIJccc')->first();
    expect($c->phone)->toBe('+62 813-2222')->and($c->rating)->toBe(4.5)->and($c->review_count)->toBe(1234)
        ->and($c->status)->toBe('interested')->and($c->notes)->toBe('telp lagi');
});

test('CSV import rejects unknown formats and requires permission', function () {
    Sanctum::actingAs($this->user);
    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload("foo,bar\n1,2\n")], ['Accept' => 'application/json'])->assertStatus(422);
    $this->post('/api/v1/leads/import-csv', [], ['Accept' => 'application/json'])->assertStatus(422);

    Sanctum::actingAs(User::factory()->create());
    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload("Nama Bisnis,Place ID\nX,Y\n")], ['Accept' => 'application/json'])->assertStatus(403);
});

test('email finder extracts emails, prefers the site domain and skips junk', function () {
    $finder = app(LeadEmailFinder::class);
    $html = '<a href="mailto:Sales@Klinik-A.co.id?subject=hi">Email</a> info [at] gmail [dot] com <img src="logo@2x.png"> user@example.com';
    expect($finder->extractEmails($html))->toBe(['sales@klinik-a.co.id', 'info@gmail.com']);
    expect($finder->isPublicUrl('http://127.0.0.1/admin'))->toBeFalse()
        ->and($finder->isPublicUrl('http://192.168.1.5'))->toBeFalse()
        ->and($finder->isPublicUrl('ftp://8.8.8.8'))->toBeFalse()
        ->and($finder->isPublicUrl('https://8.8.8.8'))->toBeTrue();
    expect($finder->find('https://www.tokopedia.com/tokoku'))->toBeNull()
        ->and($finder->find('instagram.com/klinik'))->toBeNull();
});

test('email job finds emails on websites and contact pages, never overwrites manual emails', function () {
    Http::fake([
        'https://8.8.8.8/' => Http::response('<html><a href="/kontak">Kontak Kami</a></html>'),
        'https://8.8.8.8/kontak' => Http::response('<p>Email: halo@8.8.8.8.id or cs@gmail.com</p>'),
        'https://1.1.1.1/' => Http::response('<p>no email here</p>'),
    ]);
    $a = makeLead(['has_website' => true, 'website' => 'https://8.8.8.8/']);
    $b = makeLead(['has_website' => true, 'website' => 'https://1.1.1.1/']);
    $manual = makeLead(['has_website' => true, 'website' => 'https://8.8.8.8/', 'email' => 'owner@manual.id', 'email_source' => 'manual']);
    $local = makeLead(['has_website' => true, 'website' => 'http://127.0.0.1/']);
    makeLead(['has_website' => false]);

    (new FindLeadEmailsJob)->handle(app(LeadEmailFinder::class));

    expect($a->fresh()->email)->toBe('halo@8.8.8.8.id')->and($a->fresh()->email_source)->toBe('website');
    expect($b->fresh()->email)->toBeNull()->and($b->fresh()->email_checked_at)->not->toBeNull();
    expect($manual->fresh()->email)->toBe('owner@manual.id');
    expect($local->fresh()->email)->toBeNull();
    Http::assertNotSent(fn ($req) => str_contains($req->url(), '127.0.0.1'));
});

test('manual email edit, has_email filter, find-emails endpoint and CSV email column', function () {
    Queue::fake();
    Sanctum::actingAs($this->user);
    $lead = makeLead(['has_website' => true, 'website' => 'https://x.id', 'email_checked_at' => now()]);
    makeLead();

    $this->putJson("/api/v1/leads/{$lead->id}", ['email' => 'not-an-email'])->assertStatus(422);
    $this->putJson("/api/v1/leads/{$lead->id}", ['email' => 'Boss@X.id'])->assertOk()->assertJsonPath('data.email_source', 'manual');
    $this->getJson('/api/v1/leads/all/paginated?row_per_page=10&has_email=1')->assertOk()->assertJsonPath('data.meta.total', 1);
    $this->getJson('/api/v1/leads/all/paginated?row_per_page=10&search=boss@')->assertOk()->assertJsonPath('data.meta.total', 1);

    $this->putJson("/api/v1/leads/{$lead->id}", ['email' => null])->assertOk()->assertJsonPath('data.email_source', null);
    // explicit retry resets the earlier scan of the selected lead
    $this->postJson('/api/v1/leads/find-emails', ['ids' => [$lead->id]])->assertOk()->assertJsonPath('data.queued', 1);
    Queue::assertPushed(FindLeadEmailsJob::class);

    $csv = "Nama Bisnis,Email,Place ID\nKlinik E,Info@Klinik-E.id,ChIJeee\n";
    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload($csv)], ['Accept' => 'application/json'])->assertOk();
    expect(Lead::where('place_id', 'ChIJeee')->first()->email)->toBe('info@klinik-e.id');
});

test('marketplace, social and link-in-bio pages do not count as a website', function () {
    expect(WebsitePlatform::detect('https://www.tokopedia.com/tokoku'))->toBe(['label' => 'Tokopedia', 'type' => 'marketplace'])
        ->and(WebsitePlatform::detect('https://tk.tokopedia.com/ZSabc/'))->toBe(['label' => 'Tokopedia', 'type' => 'marketplace'])
        ->and(WebsitePlatform::detect('id.shp.ee/abc'))->toBe(['label' => 'Shopee', 'type' => 'marketplace'])
        ->and(WebsitePlatform::detect('https://instagram.com/klinik'))->toBe(['label' => 'Instagram', 'type' => 'social'])
        ->and(WebsitePlatform::detect('https://klinik-a.co.id'))->toBeNull()
        ->and(WebsitePlatform::detect('https://notshopee.com'))->toBeNull();
    expect(WebsitePlatform::countsAsWebsite('https://shopee.co.id/toko'))->toBeFalse()
        ->and(WebsitePlatform::countsAsWebsite('https://instagram.com/klinik'))->toBeFalse()
        ->and(WebsitePlatform::countsAsWebsite('https://linktr.ee/klinik'))->toBeFalse()
        ->and(WebsitePlatform::countsAsWebsite('https://klinik-a.co.id'))->toBeTrue()
        ->and(WebsitePlatform::countsAsWebsite(''))->toBeFalse();

    app(LeadRepositoryInterface::class)->upsertScraped([
        ['place_id' => 'M1', 'name' => 'Toko Online', 'website' => 'https://www.tokopedia.com/tokoku'],
        ['place_id' => 'M2', 'name' => 'Klinik IG', 'website' => 'https://instagram.com/klinik'],
    ], 'Toko', 'Jakarta');
    expect(Lead::where('place_id', 'M1')->first()->has_website)->toBeFalse()
        ->and(Lead::where('place_id', 'M1')->first()->website)->toBe('https://www.tokopedia.com/tokoku')
        ->and(Lead::where('place_id', 'M2')->first()->has_website)->toBeFalse();

    // a real website appearing later is detected as "now has a website"
    app(LeadRepositoryInterface::class)->upsertScraped([['place_id' => 'M1', 'name' => 'Toko Online', 'website' => 'https://tokoonline.id']], null, null);
    expect(Lead::where('place_id', 'M1')->first()->website_detected_at)->not->toBeNull();

    Sanctum::actingAs($this->user);
    $id = Lead::where('place_id', 'M2')->value('id');
    $this->getJson("/api/v1/leads/{$id}")->assertOk()->assertJsonPath('data.website_platform.label', 'Instagram');
});

test('migration recomputes has_website for stored platform links', function () {
    $shop = makeLead(['has_website' => true, 'website' => 'https://shopee.co.id/toko']);
    $site = makeLead(['has_website' => true, 'website' => 'https://klinik.id']);
    (require database_path('migrations/2026_12_15_000004_platform_links_are_not_websites.php'))->up();
    expect($shop->fresh()->has_website)->toBeFalse()->and($site->fresh()->has_website)->toBeTrue();
});

test('CSV import keeps the JCD service recommendation as the starting note for new leads', function () {
    Sanctum::actingAs($this->user);
    $csv = "Skor Prospek,Prioritas,Nama Bisnis,Rekomendasi Layanan JCD,Alasan / Bahan Pitch,Place ID\n"
        ."92,Tinggi,Klinik R,JCD Compro Lite + JCD Flow,Belum punya website.,ChIJrrr\n";
    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload($csv)], ['Accept' => 'application/json'])->assertOk();
    expect(Lead::where('place_id', 'ChIJrrr')->first()->notes)
        ->toBe("Rekomendasi JCD: JCD Compro Lite + JCD Flow\nBahan pitch: Belum punya website.");
});

test('delete-all wipes every lead permanently, keeps clients, and needs explicit confirmation', function () {
    Sanctum::actingAs($this->user);
    $a = makeLead();
    $b = makeLead();
    $b->delete(); // earlier soft-deleted lead must be wiped too, or a re-upload would skip it
    $client = Client::create(['name' => 'Klien X', 'pic_name' => 'A', 'pic_phone' => '0812']);
    makeLead(['client_id' => $client->id]);

    $this->postJson('/api/v1/leads/delete-all')->assertStatus(422);
    $this->postJson('/api/v1/leads/delete-all', ['confirm' => 'ya'])->assertStatus(422);
    $this->postJson('/api/v1/leads/delete-all', ['confirm' => 'HAPUS SEMUA'])->assertOk()->assertJsonPath('data.deleted', 2);

    expect(Lead::withTrashed()->count())->toBe(0)->and(Client::find($client->id))->not->toBeNull();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/v1/leads/delete-all', ['confirm' => 'HAPUS SEMUA'])->assertStatus(403);
});

test('CSV upload with replace wipes old leads first, and a broken CSV never wipes anything', function () {
    Sanctum::actingAs($this->user);
    makeLead(['place_id' => 'OLD1']);
    $gone = makeLead(['place_id' => 'P-RE']);
    $gone->delete();

    $csv = "Nama Bisnis,Place ID\nLead Baru,P-RE\n";
    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload("foo,bar\n1,2\n"), 'replace' => 1], ['Accept' => 'application/json'])->assertStatus(422);
    expect(Lead::count())->toBe(1);

    $this->post('/api/v1/leads/import-csv', ['file' => csvUpload($csv), 'replace' => 1], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.replaced', 1)->assertJsonPath('data.new', 1);
    expect(Lead::pluck('place_id')->all())->toBe(['P-RE']); // previously deleted lead is back after a full replace
});

test('Apify token can be set from the backoffice: verified, encrypted, never returned, and used by searches', function () {
    config(['services.apify.token' => 'env-token-1234']);
    Sanctum::actingAs($this->user);

    $this->getJson('/api/v1/leads/settings/apify')->assertOk()
        ->assertJsonPath('data.source', 'env')->assertJsonPath('data.token_hint', '••••1234');

    Http::fake([
        'api.apify.com/v2/users/me/limits' => Http::response(['data' => ['limits' => ['maxMonthlyUsageUsd' => 5], 'current' => ['monthlyUsageUsd' => 0]]]),
        'api.apify.com/v2/users/me' => function ($request) {
            return str_contains($request->header('Authorization')[0] ?? '', 'apify_api_GOODTOKEN')
                ? Http::response(['data' => ['username' => 'jcd-sales', 'plan' => ['id' => 'FREE']]])
                : Http::response(['error' => 'invalid'], 401);
        },
    ]);

    $this->putJson('/api/v1/leads/settings/apify', ['apify_token' => 'apify_api_BADTOKEN'])->assertStatus(422);

    $res = $this->putJson('/api/v1/leads/settings/apify', ['apify_token' => 'apify_api_GOODTOKEN', 'max_places_per_search' => 7])
        ->assertOk()->assertJsonPath('data.source', 'backoffice')->assertJsonPath('data.username', 'jcd-sales')
        ->assertJsonPath('data.max_places_per_search', 7);
    expect($res->getContent())->not->toContain('apify_api_GOODTOKEN');

    // stored encrypted, used everywhere
    $raw = DB::table('lead_finder_settings')->value('apify_token');
    expect($raw)->not->toContain('GOODTOKEN');
    expect(LeadFinderSetting::apifyToken())->toBe('apify_api_GOODTOKEN')
        ->and(LeadFinderSetting::maxPlacesPerSearch())->toBe(7);

    // saving without a token keeps the current one
    $this->putJson('/api/v1/leads/settings/apify', ['max_places_per_search' => 9])->assertOk()->assertJsonPath('data.username', 'jcd-sales');

    // clearing falls back to .env
    $this->deleteJson('/api/v1/leads/settings/apify')->assertOk()->assertJsonPath('data.source', 'env');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v1/leads/settings/apify')->assertStatus(403);
});

test('a search fills the note of new leads and of existing leads without one', function () {
    config(['services.apify.token' => 'test-token', 'services.apify.allow_paid_usage' => false]);
    $kept = makeLead(['place_id' => 'K1', 'notes' => 'Sudah ditelepon, minta proposal.']);
    $empty = makeLead(['place_id' => 'K2', 'notes' => null]);
    $run = LeadSearchRun::create([
        'status' => 'queued',
        'queries' => [['text' => 'klinik gigi di Jakarta Selatan', 'category' => 'Klinik Gigi', 'location' => 'Jakarta Selatan']],
        'queries_total' => 1,
        'max_places_per_search' => 10,
    ]);

    Http::fake([
        'api.apify.com/v2/users/me/limits' => Http::response(['data' => ['limits' => ['maxMonthlyUsageUsd' => 5], 'current' => ['monthlyUsageUsd' => 1]]]),
        'api.apify.com/v2/acts/*' => Http::response(['data' => ['id' => 'r1', 'status' => 'SUCCEEDED', 'defaultDatasetId' => 'd1']]),
        'api.apify.com/v2/datasets/*' => Http::response([
            ['searchString' => 'klinik gigi di Jakarta Selatan', 'placeId' => 'N1', 'title' => 'Klinik Senyum', 'categoryName' => 'Dokter gigi', 'phone' => '0812-1111-2222', 'totalScore' => 4.6, 'reviewsCount' => 120, 'website' => 'https://instagram.com/senyum'],
            ['searchString' => 'klinik gigi di Jakarta Selatan', 'placeId' => 'N2', 'title' => 'Klinik Web', 'phone' => '021-555', 'website' => 'https://www.klinikweb.id/home', 'temporarilyClosed' => true],
            ['searchString' => 'klinik gigi di Jakarta Selatan', 'placeId' => 'K1', 'title' => 'Lama 1'],
            ['searchString' => 'klinik gigi di Jakarta Selatan', 'placeId' => 'K2', 'title' => 'Lama 2'],
        ]),
    ]);

    (new RunLeadSearchJob($run->id))->handle(app(ApifyService::class), app(LeadRepositoryInterface::class));

    $note = Lead::where('place_id', 'N1')->value('notes');
    expect($note)->toContain('pencarian "klinik gigi di Jakarta Selatan"')
        ->toContain('Kategori di Maps: Dokter gigi.')
        ->toContain('hanya halaman Instagram')
        ->toContain('WhatsApp')
        ->toContain('Rating 4,6 dari 120 ulasan.');
    expect(Lead::where('place_id', 'N2')->value('notes'))
        ->toContain('Sudah punya website (klinikweb.id)')
        ->toContain('bukan WhatsApp')
        ->toContain('Status usaha: Tutup sementara.');
    expect($kept->fresh()->notes)->toBe('Sudah ditelepon, minta proposal.');
    expect($empty->fresh()->notes)->toContain('Ditemukan dari Google Maps');
});

test('message templates: built-in default, per category, editable from settings', function () {
    Sanctum::actingAs($this->user);
    $category = LeadCategory::create(['keyword' => 'klinik gigi', 'label' => 'Klinik Gigi', 'is_active' => true]);

    $options = $this->getJson('/api/v1/leads/filter-options')->assertOk()->json('data.message_templates');
    expect($options['defaults']['wa_template'])->toContain('{nama_usaha}')
        ->and($options['categories'])->toBe([]);

    $this->putJson("/api/v1/leads/settings/categories/{$category->id}", [
        'wa_template' => 'Halo {nama_usaha}, khusus klinik gigi.',
        'email_subject' => 'Website klinik {nama_usaha}',
    ])->assertOk();
    $this->putJson('/api/v1/leads/settings/message-templates', ['wa_template' => 'Default baru {nama_usaha}'])
        ->assertOk()->assertJsonPath('data.defaults.wa_template', 'Default baru {nama_usaha}');

    $options = $this->getJson('/api/v1/leads/filter-options')->assertOk()->json('data.message_templates');
    expect($options['categories']['klinik gigi']['wa_template'])->toBe('Halo {nama_usaha}, khusus klinik gigi.')
        ->and($options['categories']['klinik gigi']['email_template'])->toBeNull()
        ->and($options['defaults']['wa_template'])->toBe('Default baru {nama_usaha}')
        ->and($options['company'])->not->toBe('');

    // Emptying a default brings back the built-in text.
    $this->putJson('/api/v1/leads/settings/message-templates', ['wa_template' => ''])
        ->assertOk()->assertJsonPath('data.defaults.wa_template', LeadMessageTemplates::BUILT_IN['wa_template']);

    Sanctum::actingAs(User::factory()->create());
    $this->putJson('/api/v1/leads/settings/message-templates', ['wa_template' => 'x'])->assertForbidden();
});

test('leads export follows the list filters and can be uploaded back', function () {
    Sanctum::actingAs($this->user);
    makeLead(['name' => 'Klinik Ekspor', 'phone' => '0812-3456-7890', 'status' => 'interested', 'notes' => 'Minta proposal']);
    makeLead(['name' => 'Apotek Lain', 'category' => 'Apotek']);

    $response = $this->get('/api/v1/leads/export?category=Klinik%20Gigi', ['Accept' => 'application/json'])->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('leads-')->toContain('.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $rows = IOFactory::load($path)->getSheet(0)->toArray();
    expect($rows[0])->toBe(LeadColumns::EXPORT)
        ->and(count($rows))->toBe(2)
        ->and($rows[1][0])->toBe('Klinik Ekspor')
        ->and($rows[1][4])->toBe('0812-3456-7890')
        ->and($rows[1][7])->toBe('Tertarik');

    // Same file uploaded again: matched on Place ID, nothing new.
    $this->post('/api/v1/leads/import-csv', ['file' => new UploadedFile($path, 'leads.xlsx', null, null, true)], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.new', 0)->assertJsonPath('data.updated', 1);

    Sanctum::actingAs(User::factory()->create());
    $this->get('/api/v1/leads/export', ['Accept' => 'application/json'])->assertForbidden();
});

test('the import template downloads and a filled one is imported', function () {
    Sanctum::actingAs($this->user);
    $response = $this->get('/api/v1/leads/import-template', ['Accept' => 'application/json'])->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
    file_put_contents($path, $response->streamedContent());

    $book = IOFactory::load($path);
    expect($book->getSheetNames())->toBe(['Leads', 'Petunjuk']);
    $sheet = $book->getSheet(0);
    expect($sheet->toArray()[0])->toBe(LeadColumns::TEMPLATE)
        ->and($sheet->getCell('H2')->getDataValidation()->getFormula1())->toContain('Belum dihubungi');

    // Fill two rows the way Excel stores them (phone typed as a number loses its 0).
    $sheet->fromArray([
        ['Toko Kue Manis', 'Toko Kue', 'Bekasi', 'Jl. Melati 2', 81299998888, 'kue@manis.id', '', 'Tertarik', 'Kenal dari pameran', ''],
        ['', 'Tanpa nama', '', '', '', '', '', '', '', ''],
    ], null, 'A2');
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    $upload = fn () => $this->post('/api/v1/leads/import-csv', ['file' => new UploadedFile($path, 'template-leads.xlsx', null, null, true)], ['Accept' => 'application/json']);
    $upload()->assertOk()->assertJsonPath('data.new', 1)->assertJsonPath('data.skipped', 1);
    $lead = Lead::where('name', 'Toko Kue Manis')->first();
    expect($lead->phone)->toBe('081299998888')
        ->and($lead->whatsapp_number)->toBe('6281299998888')
        ->and($lead->status)->toBe('interested')
        ->and($lead->notes)->toBe('Kenal dari pameran')
        ->and($lead->email)->toBe('kue@manis.id');

    $upload()->assertOk()->assertJsonPath('data.new', 0)->assertJsonPath('data.updated', 1);

    Sanctum::actingAs(User::factory()->create());
    $this->get('/api/v1/leads/import-template', ['Accept' => 'application/json'])->assertForbidden();
});

test('status_changed_at records when the follow-up status last changed', function () {
    Sanctum::actingAs($this->user);
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(9, 0));
    $lead = makeLead();
    expect($lead->status_changed_at)->toBeNull();

    // other edits leave it alone
    $this->putJson("/api/v1/leads/{$lead->id}", ['notes' => 'telp senin'])->assertOk()->assertJsonPath('data.status_changed_at', null);

    $this->travelTo(now()->setDate(2026, 12, 3)->setTime(10, 0));
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'contacted'])->assertOk();
    expect($lead->fresh()->status_changed_at->toDateString())->toBe('2026-12-03');

    // same status again, or a scraper refresh: unchanged
    $this->travelTo(now()->setDate(2026, 12, 5));
    $this->putJson("/api/v1/leads/{$lead->id}", ['status' => 'contacted', 'notes' => 'balas besok'])->assertOk();
    app(LeadRepositoryInterface::class)->upsertScraped([['place_id' => $lead->place_id, 'name' => $lead->name, 'phone' => $lead->phone]], 'Klinik Gigi', 'Jakarta Selatan');
    expect($lead->fresh()->status_changed_at->toDateString())->toBe('2026-12-03')
        ->and($lead->fresh()->status)->toBe('contacted');

    // bulk edit and convert stamp it too
    $other = makeLead();
    $this->postJson('/api/v1/leads/bulk-update', ['ids' => [$other->id], 'data' => ['status' => 'interested']])->assertOk();
    expect($other->fresh()->status_changed_at->toDateString())->toBe('2026-12-05');

    $this->travelTo(now()->setDate(2026, 12, 7));
    $this->postJson("/api/v1/leads/{$other->id}/convert-to-client", ['name' => $other->name, 'pic_name' => 'Bu Ani', 'pic_phone' => '08123456780'])->assertStatus(201);
    expect($other->fresh()->status_changed_at->toDateString())->toBe('2026-12-07');

    $row = collect($this->getJson('/api/v1/leads/all/paginated?row_per_page=10')->assertOk()->json('data.data'))->firstWhere('id', $other->id);
    expect($row)->toHaveKey('status_changed_at')->and($row['status_changed_at'])->toStartWith('2026-12-07');
});

test('WhatsApp default text has no emoji and links the company site over https', function () {
    foreach (LeadMessageTemplates::presets() as $preset) {
        expect($preset['wa_template'])->not->toMatch('/[\x{1F300}-\x{1FAFF}]/u')->toContain('{website_perusahaan}');
    }
    expect(LeadMessageTemplates::COMPANY_WEBSITE)->toBe('https://jcdigital.co.id');
});

test('the built-in text is the order-system pitch and both presets reach the editor', function () {
    Sanctum::actingAs($this->user);
    expect(LeadMessageTemplates::BUILT_IN['email_subject'])->toContain('Cek alur order');

    $templates = $this->getJson('/api/v1/leads/settings')->assertOk()->json('data.message_templates');
    expect(collect($templates['presets'])->pluck('key')->all())->toBe(['order_system', 'website'])
        ->and($templates['built_in']['wa_template'])->toBe($templates['presets'][0]['wa_template']);

    // Saving the website preset as the default keeps it (it is not the built-in).
    $website = $templates['presets'][1];
    $this->putJson('/api/v1/leads/settings/message-templates', collect($website)->only(['wa_template', 'email_subject', 'email_template'])->all())
        ->assertOk()->assertJsonPath('data.defaults.email_subject', 'Website dan sistem online untuk {nama_usaha}');
});
