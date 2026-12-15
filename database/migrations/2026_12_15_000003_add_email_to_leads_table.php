<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Email for follow-up. Google Maps has no email, so it is either found on
     * the lead's own website (email_source = website) or typed in by sales
     * (email_source = manual). email_checked_at marks leads whose website was
     * already scanned, so the finder doesn't fetch the same site again.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('email')->nullable()->after('phone');
            $table->string('email_source', 20)->nullable()->after('email');
            $table->timestamp('email_checked_at')->nullable()->after('email_source');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['email', 'email_source', 'email_checked_at']);
        });
    }
};
