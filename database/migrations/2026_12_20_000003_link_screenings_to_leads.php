<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A screening sent from the website form becomes (or joins) a lead, so
     * inbound enquiries are followed up in Leads like the rest.
     */
    public function up(): void
    {
        Schema::table('screenings', function (Blueprint $table) {
            $table->foreignId('lead_id')->nullable()->after('client_id')->constrained('leads')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('screenings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lead_id');
        });
    }
};
