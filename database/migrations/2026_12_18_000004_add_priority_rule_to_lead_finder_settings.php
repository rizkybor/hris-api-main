<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which leads count as "priority" (report, list order) is now a setting
     * instead of the fixed "no website yet" rule, so the sales focus can
     * change without code: website any|without|with, contact any|phone|email.
     * Starts at any/any (the 2027 focus is order systems, not websites).
     */
    public function up(): void
    {
        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->string('priority_website', 10)->default('any')->after('email_template');
            $table->string('priority_contact', 10)->default('any')->after('priority_website');
        });
    }

    public function down(): void
    {
        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->dropColumn(['priority_website', 'priority_contact']);
        });
    }
};
