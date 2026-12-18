<?php

use App\Models\Lead;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lead quality stages: Tertarik → Berkualitas → Penawaran/Demo → Deal.
 * Each stage keeps the date a lead first reached it, so the funnel still
 * counts a lead that was qualified and later lost. `qualification` is the
 * sales checklist (need, decision maker, budget, timeline).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->json('qualification')->nullable()->after('notes');
            $table->timestamp('contacted_at')->nullable()->after('status_changed_at');
            $table->timestamp('interested_at')->nullable()->after('contacted_at');
            $table->timestamp('qualified_at')->nullable()->after('interested_at');
            $table->timestamp('proposal_at')->nullable()->after('qualified_at');
            $table->timestamp('won_at')->nullable()->after('proposal_at');
            $table->index('contacted_at');
        });

        // Existing leads: every stage up to the current one, dated at the last
        // status change. "Tidak tertarik" means they were at least contacted.
        $rank = array_flip(array_keys(Lead::FUNNEL));
        DB::table('leads')->where('status', '!=', 'new')->orderBy('id')->select(['id', 'status', 'status_changed_at', 'updated_at'])
            ->chunkById(500, function ($leads) use ($rank) {
                foreach ($leads as $lead) {
                    $reached = $lead->status === 'not_interested' ? 'contacted' : $lead->status;
                    if (! isset($rank[$reached])) {
                        continue;
                    }
                    $at = $lead->status_changed_at ?? $lead->updated_at;
                    $stamps = [];
                    foreach (Lead::FUNNEL as $stage => $column) {
                        if ($rank[$stage] <= $rank[$reached]) {
                            $stamps[$column] = $at;
                        }
                    }
                    DB::table('leads')->where('id', $lead->id)->update($stamps);
                }
            });
    }

    public function down(): void
    {
        DB::table('leads')->whereIn('status', ['qualified', 'proposal'])->update(['status' => 'interested']);

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['contacted_at']);
            $table->dropColumn(['qualification', 'contacted_at', 'interested_at', 'qualified_at', 'proposal_at', 'won_at']);
        });
    }
};
