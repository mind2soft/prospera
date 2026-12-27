<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Schedule notifications (issue #162, docs/scheduled-transactions.md): one
// state row per (schedule, occurrence date) — the unique index is the row
// identity. The nullable flags are the per-kind claims (`schedules:notify`
// writes each once) and the satisfaction marker: a manual transaction
// recorded within max($1, 1% of the scheduled amount) of the scheduled
// amount satisfies the occurrence (CheckScheduleSatisfaction), which
// suppresses both kinds. Rows cascade with their schedule (hard deletion
// only — soft-deleted schedules keep them) and are pruned once past the
// daily lookback's slack.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_occurrence_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('schedule_id')->constrained('envelope_schedules')->cascadeOnDelete();
            $table->date('occurrence_date');
            $table->timestamp('upcoming_notified_at')->nullable();
            $table->timestamp('passed_notified_at')->nullable();
            $table->timestamp('satisfied_at')->nullable();
            $table->unique(['schedule_id', 'occurrence_date']);
            $table->index('occurrence_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_occurrence_notifications');
    }
};
