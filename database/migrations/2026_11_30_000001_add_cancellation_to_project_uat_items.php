<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A finding/note can be called off (kept on record, flagged as
     * cancelled, with an optional reason) instead of being deleted.
     */
    public function up(): void
    {
        Schema::table('project_uat_items', function (Blueprint $table) {
            $table->boolean('is_cancelled')->default(false)->after('resolved_by');
            $table->timestamp('cancelled_at')->nullable()->after('is_cancelled');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->text('cancel_note')->nullable()->after('cancelled_by');
        });
    }

    public function down(): void
    {
        Schema::table('project_uat_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['is_cancelled', 'cancelled_at', 'cancel_note']);
        });
    }
};
