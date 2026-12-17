<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CRM stage 1: contact history (call / WhatsApp / email / meeting / note)
     * on a lead or a client, each with an optional next follow-up. A lead's
     * history stays attached to the lead; the client page also shows the
     * history of the lead(s) it was converted from.
     */
    public function up(): void
    {
        Schema::create('crm_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->cascadeOnDelete();
            $table->string('type', 20); // call|whatsapp|email|meeting|note
            $table->dateTime('occurred_at');
            $table->text('notes')->nullable();
            $table->dateTime('follow_up_at')->nullable();
            $table->string('follow_up_note', 255)->nullable();
            $table->dateTime('follow_up_done_at')->nullable();
            $table->dateTime('follow_up_notified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lead_id', 'occurred_at']);
            $table->index(['client_id', 'occurred_at']);
            $table->index(['follow_up_done_at', 'follow_up_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_activities');
    }
};
