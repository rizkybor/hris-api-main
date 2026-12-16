<?php

use App\Models\Lead;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            // When the follow-up status last changed (null: still "new" since found).
            $table->timestamp('status_changed_at')->nullable()->after('status');
        });

        // Backfill leads already moved past "new": the last status change in the
        // activity log, else the last update.
        $logTable = config('activitylog.table_name', 'activity_log');
        $hasLog = Schema::hasTable($logTable);

        DB::table('leads')->where('status', '!=', 'new')->orderBy('id')->select(['id', 'updated_at'])
            ->chunkById(500, function ($leads) use ($hasLog, $logTable) {
                $changed = [];
                if ($hasLog) {
                    DB::table($logTable)
                        ->where('subject_type', Lead::class)
                        ->whereIn('subject_id', $leads->pluck('id'))
                        ->orderBy('id')
                        ->get(['subject_id', 'properties', 'created_at'])
                        ->each(function ($log) use (&$changed) {
                            $properties = json_decode((string) $log->properties, true) ?: [];
                            if (array_key_exists('status', $properties['attributes'] ?? [])) {
                                $changed[$log->subject_id] = $log->created_at; // later rows win
                            }
                        });
                }
                foreach ($leads as $lead) {
                    DB::table('leads')->where('id', $lead->id)->update(['status_changed_at' => $changed[$lead->id] ?? $lead->updated_at]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('status_changed_at');
        });
    }
};
