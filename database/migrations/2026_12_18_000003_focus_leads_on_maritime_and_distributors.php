<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * 2027 focus: order-management / procurement prospects instead of SME
     * websites. The Google Maps path (niche "sme") now targets distributors;
     * the Google Search path (niche "b2b") keeps the maritime suppliers and
     * adds maritime buyers (shipyards, shipping lines, engine spare parts).
     *
     * SME categories are switched off, not deleted: their leads stay, and
     * they can be switched back on in Leads > Settings.
     */
    private const SME_OFF = [
        'klinik gigi', 'klinik kecantikan', 'bengkel mobil', 'bengkel motor',
        'toko bangunan', 'kontraktor renovasi rumah', 'kantor notaris', 'kantor akuntan publik',
        'agen properti', 'percetakan', 'event organizer', 'jasa catering',
        'gym fitness center', 'sekolah les privat', 'rental mobil', 'toko furniture',
        'jasa laundry', 'apotek', 'travel agent umroh haji',
    ];

    /** [keyword, label, niche] */
    private const CATEGORIES = [
        // Google Maps: distributors (alongside the existing "distributor sembako").
        ['distributor alat teknik', 'Distributor Alat Teknik & Perkakas', 'sme'],
        ['distributor spare part alat berat', 'Distributor Spare Part Alat Berat', 'sme'],
        ['distributor bahan kimia industri', 'Distributor Bahan Kimia Industri', 'sme'],
        ['distributor alat safety', 'Distributor Alat Safety / APD', 'sme'],
        ['distributor makanan minuman', 'Distributor Makanan & Minuman', 'sme'],
        ['distributor bahan bangunan', 'Distributor Bahan Bangunan', 'sme'],
        ['distributor alat kesehatan', 'Distributor Alat Kesehatan', 'sme'],
        // Google Search: maritime buyers with procurement needs.
        ['galangan kapal', 'Galangan Kapal / Shipyard', 'b2b'],
        ['perusahaan pelayaran', 'Perusahaan Pelayaran', 'b2b'],
        ['supplier spare part mesin kapal', 'Supplier Spare Part Mesin Kapal', 'b2b'],
    ];

    /** Industrial areas where distributors cluster (Google Maps path). */
    private const SME_LOCATIONS = ['Bekasi', 'Cikarang'];

    public function up(): void
    {
        $now = now();

        DB::table('lead_categories')->where('niche', 'sme')->whereIn('keyword', self::SME_OFF)
            ->update(['is_active' => false, 'updated_at' => $now]);

        foreach (self::CATEGORIES as [$keyword, $label, $niche]) {
            $query = DB::table('lead_categories')->where('keyword', $keyword)->where('niche', $niche);
            $query->exists()
                ? $query->update(['is_active' => true, 'updated_at' => $now])
                : DB::table('lead_categories')->insert(['keyword' => $keyword, 'label' => $label, 'niche' => $niche, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (self::SME_LOCATIONS as $name) {
            $query = DB::table('lead_locations')->where('name', $name)->where('niche', 'sme');
            $query->exists()
                ? $query->update(['is_active' => true, 'updated_at' => $now])
                : DB::table('lead_locations')->insert(['name' => $name, 'niche' => 'sme', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('lead_categories')->where('niche', 'sme')->whereIn('keyword', self::SME_OFF)
            ->update(['is_active' => true, 'updated_at' => now()]);

        foreach (self::CATEGORIES as [$keyword, , $niche]) {
            DB::table('lead_categories')->where('keyword', $keyword)->where('niche', $niche)->delete();
        }
        DB::table('lead_locations')->where('niche', 'sme')->whereIn('name', self::SME_LOCATIONS)->delete();
    }
};
