<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The company's business classifications (KBLI): per row the KBLI 2020
     * code and title next to its KBLI 2025 counterpart.
     */
    public function up(): void
    {
        Schema::table('company_abouts', function (Blueprint $table) {
            $table->json('kbli')->nullable()->after('npwp');
        });
    }

    public function down(): void
    {
        Schema::table('company_abouts', function (Blueprint $table) {
            $table->dropColumn('kbli');
        });
    }
};
