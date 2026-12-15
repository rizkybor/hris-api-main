<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Leads Finder: business prospects scraped from Google Maps (via Apify),
     * followed up by sales and optionally converted into a Client.
     *
     * - lead_categories / lead_locations: what to search ("klinik gigi" x
     *   "Jakarta Selatan"); every active pair becomes one search query.
     * - leads: one row per Google place (place_id is the natural key, so a
     *   rerun updates instead of duplicating).
     * - lead_search_runs: history + progress of each search started from the
     *   backoffice.
     */
    public function up(): void
    {
        Schema::create('lead_categories', function (Blueprint $table) {
            $table->id();
            $table->string('keyword');
            $table->string('label');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('lead_locations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('place_id')->unique();
            $table->string('name');
            $table->string('category')->nullable();
            $table->string('location')->nullable();
            $table->text('address')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('website', 500)->nullable();
            $table->boolean('has_website')->default(false);
            $table->decimal('rating', 2, 1)->nullable();
            $table->unsignedInteger('review_count')->default(0);
            $table->string('business_status', 50)->nullable();
            $table->text('maps_url')->nullable();
            $table->string('status', 30)->default('new');
            $table->text('notes')->nullable();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('website_detected_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'has_website']);
            $table->index('category');
            $table->index('location');
            $table->index('first_seen_at');
        });

        Schema::create('lead_search_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default('queued'); // queued|running|succeeded|stopped|failed
            $table->json('queries');
            $table->unsignedInteger('queries_total')->default(0);
            $table->unsignedInteger('queries_done')->default(0);
            $table->unsignedInteger('places_found')->default(0);
            $table->unsignedInteger('leads_new')->default(0);
            $table->unsignedInteger('max_places_per_search')->default(10);
            $table->text('message')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        // Default search targets: SME categories that often have no website,
        // across Jakarta & Tangerang. Editable from Leads > Settings.
        $now = now();
        $categories = [
            ['klinik gigi', 'Klinik Gigi'], ['klinik kecantikan', 'Klinik Kecantikan'],
            ['bengkel mobil', 'Bengkel Mobil'], ['bengkel motor', 'Bengkel Motor'],
            ['toko bangunan', 'Toko Bangunan'], ['kontraktor renovasi rumah', 'Kontraktor Renovasi'],
            ['kantor notaris', 'Kantor Notaris'], ['kantor akuntan publik', 'Kantor Akuntan'],
            ['agen properti', 'Agen Properti'], ['percetakan', 'Percetakan'],
            ['event organizer', 'Event Organizer'], ['jasa catering', 'Catering'],
            ['gym fitness center', 'Gym / Fitness'], ['sekolah les privat', 'Lembaga Kursus / Les'],
            ['rental mobil', 'Rental Mobil'], ['toko furniture', 'Toko Furniture'],
            ['distributor sembako', 'Distributor / Grosir'], ['jasa laundry', 'Laundry'],
            ['apotek', 'Apotek'], ['travel agent umroh haji', 'Travel Agent'],
        ];
        DB::table('lead_categories')->insert(array_map(fn ($c) => [
            'keyword' => $c[0], 'label' => $c[1], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $categories));

        $locations = ['Tangerang Selatan', 'Tangerang Kota', 'Kabupaten Tangerang', 'Jakarta Selatan',
            'Jakarta Pusat', 'Jakarta Barat', 'Jakarta Timur', 'Jakarta Utara'];
        DB::table('lead_locations')->insert(array_map(fn ($l) => [
            'name' => $l, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $locations));
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_search_runs');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('lead_locations');
        Schema::dropIfExists('lead_categories');
    }
};
