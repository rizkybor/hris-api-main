<?php

use App\Support\WebsitePlatform;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A lead whose only "website" is a marketplace shop, social profile or
     * link-in-bio page (Tokopedia, Instagram, Linktree...) is a prospect for a
     * real website: recompute has_website for leads
     * stored before this rule existed. The URL itself is kept.
     */
    public function up(): void
    {
        if (! Schema::hasTable('leads')) {
            return;
        }

        DB::table('leads')->whereNotNull('website')->where('website', '!=', '')->orderBy('id')
            ->select(['id', 'website', 'has_website'])
            ->chunkById(500, function ($leads) {
                foreach ($leads as $lead) {
                    $hasWebsite = WebsitePlatform::countsAsWebsite($lead->website);
                    if ((bool) $lead->has_website !== $hasWebsite) {
                        DB::table('leads')->where('id', $lead->id)->update(['has_website' => $hasWebsite]);
                    }
                }
            });
    }

    public function down(): void
    {
        DB::table('leads')->whereNotNull('website')->where('website', '!=', '')->update(['has_website' => true]);
    }
};
