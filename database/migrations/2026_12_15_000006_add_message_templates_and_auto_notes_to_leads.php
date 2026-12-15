<?php

use App\Models\Lead;
use App\Services\Leads\LeadAutoNote;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Follow-up messages for Leads: a WhatsApp text and an email
     * (subject + body) per search category, plus a default in the finder
     * settings for categories without their own. Leads found before notes
     * were filled automatically get theirs from the data on file.
     */
    public function up(): void
    {
        Schema::table('lead_categories', function (Blueprint $table) {
            $table->text('wa_template')->nullable()->after('label');
            $table->string('email_subject')->nullable()->after('wa_template');
            $table->text('email_template')->nullable()->after('email_subject');
        });

        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->text('wa_template')->nullable()->after('max_places_per_search');
            $table->string('email_subject')->nullable()->after('wa_template');
            $table->text('email_template')->nullable()->after('email_subject');
        });

        Lead::query()->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', ''))
            ->orderBy('id')
            ->each(fn (Lead $lead) => $lead->updateQuietly(['notes' => LeadAutoNote::forLead($lead)]));
    }

    public function down(): void
    {
        Schema::table('lead_categories', function (Blueprint $table) {
            $table->dropColumn(['wa_template', 'email_subject', 'email_template']);
        });
        Schema::table('lead_finder_settings', function (Blueprint $table) {
            $table->dropColumn(['wa_template', 'email_subject', 'email_template']);
        });
    }
};
