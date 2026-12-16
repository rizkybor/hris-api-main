<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Second Leads Finder search path: B2B/niche prospects (distributor,
     * supplier, dst. — mis. sejenis PT Indo Safety Marine / PT Misael Berkat
     * Abadi) via Serper.dev (Google Search), for businesses that don't show
     * up neatly under a Google Maps business category the way SME leads do.
     *
     * - lead_categories/lead_locations get a `niche` column ('sme' vs 'b2b')
     *   so the two search paths use separate target lists without mixing.
     * - lead_search_runs gets a `provider` column ('apify' vs 'serper').
     * - lead_finder_settings gets the Serper API key + its lifetime usage
     *   counter (Serper's free quota is a one-time grant, not monthly like
     *   Apify/Google — so it can't reuse lead_search_runs' monthly logic).
     */
    public function up(): void
    {
        Schema::table('lead_categories', function (Blueprint $table) {
            $table->string('niche', 20)->default('sme')->after('label');
        });

        Schema::table('lead_locations', function (Blueprint $table) {
            $table->string('niche', 20)->default('sme')->after('name');
        });

        Schema::table('lead_search_runs', function (Blueprint $table) {
            $table->string('provider', 20)->default('apify')->after('status');
        });

        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->text('serper_api_key')->nullable()->after('apify_username');
            $table->unsignedInteger('serper_usage_count')->default(0)->after('serper_api_key');
        });

        $now = now();
        $categories = [
            ['distributor alat keselamatan kapal', 'Distributor Alat Keselamatan Kapal'],
            ['supplier marine safety equipment', 'Supplier Marine Safety Equipment'],
            ['distributor gas detector kapal', 'Distributor Gas Detector & Fire Detection Kapal'],
            ['supplier kalibrasi instrumen kapal', 'Supplier Kalibrasi & Instrumentasi Kapal'],
            ['ship chandler', 'Ship Chandler / Perlengkapan Kapal'],
            ['supplier perlengkapan kapal', 'Supplier Perlengkapan & Logistik Kapal'],
            ['distributor fire safety kapal', 'Distributor Fire Safety & Proteksi Kebakaran Kapal'],
            ['marine equipment supplier', 'Marine Equipment Supplier'],
            ['distributor alat ukur kapal', 'Distributor Alat Ukur & Instrumentasi Kapal'],
            ['authorized distributor marine safety', 'Authorized Distributor Marine Safety Equipment'],
        ];
        DB::table('lead_categories')->insert(array_map(fn ($c) => [
            'keyword' => $c[0], 'label' => $c[1], 'niche' => 'b2b', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $categories));

        $locations = ['Tanjung Priok', 'Jakarta Utara', 'Jakarta Pusat', 'Jakarta',
            'Tangerang Selatan', 'Marunda', 'Cilegon', 'Merak', 'Bekasi', 'Indonesia'];
        DB::table('lead_locations')->insert(array_map(fn ($l) => [
            'name' => $l, 'niche' => 'b2b', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $locations));
    }

    public function down(): void
    {
        DB::table('lead_categories')->where('niche', 'b2b')->delete();
        DB::table('lead_locations')->where('niche', 'b2b')->delete();

        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->dropColumn(['serper_api_key', 'serper_usage_count']);
        });
        Schema::table('lead_search_runs', function (Blueprint $table) {
            $table->dropColumn('provider');
        });
        Schema::table('lead_locations', function (Blueprint $table) {
            $table->dropColumn('niche');
        });
        Schema::table('lead_categories', function (Blueprint $table) {
            $table->dropColumn('niche');
        });
    }
};
