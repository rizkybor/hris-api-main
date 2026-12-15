<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Leads Finder settings editable from the backoffice (single row): the
     * Apify token (encrypted at rest) and how many places to take per search.
     * Empty values fall back to APIFY_* in .env.
     */
    public function up(): void
    {
        Schema::create('lead_finder_settings', function (Blueprint $table) {
            $table->id();
            $table->text('apify_token')->nullable();
            $table->string('apify_username')->nullable();
            $table->unsignedSmallInteger('max_places_per_search')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_finder_settings');
    }
};
