<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a lead came from (google_maps, google_search, import, referral,
     * website, instagram...; free text allowed) and why a lost lead was lost.
     * Existing leads get their source from the place id: "serper:" = Google
     * search, "manual-" = typed in the import template, the rest = Google Maps.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('source', 50)->nullable()->after('location')->index();
            $table->string('lost_reason', 50)->nullable()->after('qualification')->index();
            $table->string('lost_note', 500)->nullable()->after('lost_reason');
            $table->timestamp('lost_at')->nullable()->after('lost_note');
        });

        DB::table('leads')->where('place_id', 'like', 'serper:%')->update(['source' => 'google_search']);
        DB::table('leads')->where('place_id', 'like', 'manual-%')->update(['source' => 'import']);
        DB::table('leads')->whereNull('source')->update(['source' => 'google_maps']);
        DB::table('leads')->where('status', 'not_interested')->update(['lost_at' => DB::raw('COALESCE(status_changed_at, updated_at)')]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropIndex(['lost_reason']);
            $table->dropColumn(['source', 'lost_reason', 'lost_note', 'lost_at']);
        });
    }
};
