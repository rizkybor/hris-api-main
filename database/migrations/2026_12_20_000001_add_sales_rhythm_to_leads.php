<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales rhythm for leads: the decision maker to talk to on each lead, the
 * follow-up sequence after a first contact, and the weekly activity targets.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('contact_name')->nullable()->after('email');
            $table->string('contact_role')->nullable()->after('contact_name');
            $table->string('contact_phone', 50)->nullable()->after('contact_role');
            $table->string('contact_email')->nullable()->after('contact_phone');
            $table->string('contact_linkedin', 500)->nullable()->after('contact_email');
        });

        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->json('follow_up_cadence')->nullable();
            $table->json('weekly_targets')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['contact_name', 'contact_role', 'contact_phone', 'contact_email', 'contact_linkedin']);
        });
        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->dropColumn(['follow_up_cadence', 'weekly_targets']);
        });
    }
};
