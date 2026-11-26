<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A survey inspects one gate-in movement: surveys.gate_movement_id.
 *
 * Until now a survey stored only a text label (`gate_in_ref`, "GI-00123")
 * and the movement had a `survey_id` that no code ever wrote, so the billing
 * cycle, the gate-in delete check and the equipment-type correction never
 * saw a survey. The link moves to the survey (a movement can have more than
 * one survey) and the unused column is dropped.
 *
 * Backfill, in order: the movement that pointed at the survey; the movement
 * named in gate_in_ref (same container); the container's latest gate-in on or
 * before the inspection date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveys', function (Blueprint $t) {
            $t->foreignId('gate_movement_id')->nullable()->after('container_id')
                ->constrained('gate_movements')->nullOnDelete();
        });

        if (Schema::hasColumn('gate_movements', 'survey_id')) {
            DB::statement('UPDATE surveys s JOIN gate_movements g ON g.survey_id = s.id
                           SET s.gate_movement_id = g.id WHERE s.gate_movement_id IS NULL');
        }

        foreach (DB::table('surveys')->whereNull('gate_movement_id')->get(['id', 'container_id', 'gate_in_ref', 'inspection_date', 'created_at']) as $s) {
            $id = null;
            if (preg_match('/^GI-0*(\d+)$/', (string) $s->gate_in_ref, $m)) {
                $id = DB::table('gate_movements')->where('id', (int) $m[1])
                    ->where('container_id', $s->container_id)->where('movement_type', 'in')->value('id');
            }
            $id ??= DB::table('gate_movements')->where('container_id', $s->container_id)
                ->where('movement_type', 'in')
                ->whereDate('gate_in_time', '<=', $s->inspection_date ?? $s->created_at)
                ->orderByDesc('gate_in_time')->value('id');
            if ($id) {
                DB::table('surveys')->where('id', $s->id)->update(['gate_movement_id' => $id]);
            }
        }

        if (Schema::hasColumn('gate_movements', 'survey_id')) {
            Schema::table('gate_movements', function (Blueprint $t) {
                $t->dropConstrainedForeignId('survey_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('gate_movements', function (Blueprint $t) {
            $t->foreignId('survey_id')->nullable()->after('container_id')
                ->constrained('surveys')->nullOnDelete();
        });
        DB::statement('UPDATE gate_movements g JOIN surveys s ON s.gate_movement_id = g.id SET g.survey_id = s.id');

        Schema::table('surveys', function (Blueprint $t) {
            $t->dropConstrainedForeignId('gate_movement_id');
        });
    }
};
