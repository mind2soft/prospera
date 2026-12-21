<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled transactions notify instead of recording (docs/scheduled-transactions.md):
 * auto-recorded ledger rows leave the ledger. Generated rows later than
 * "now" at execution time are deleted without exception — pending
 * deletions included, the query builder bypassing the soft-delete scope.
 * Past generated rows become manual transactions as if the envelope owner
 * had entered them, carrying a legacy note. The provenance column, its
 * indexes and its restrictive FK go with the concept.
 */
return new class extends Migration
{
    private const CHUNK_SIZE = 500;

    private const LEGACY_NOTE = 'legacy scheduled record';

    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();

            // The note column is encrypted at rest (the model's `encrypted`
            // cast); store the exact cast format and prove the round trip.
            $legacyNote = Crypt::encryptString(self::LEGACY_NOTE);
            if (Crypt::decryptString($legacyNote) !== self::LEGACY_NOTE) {
                throw new RuntimeException('Legacy note round trip failed.');
            }

            DB::table('transactions')
                ->whereNotNull('schedule_id')
                ->where('event_at', '>', $now)
                ->delete();

            DB::table('transactions')
                ->whereNotNull('schedule_id')
                ->where('event_at', '<=', $now)
                ->orderBy('id')
                ->chunkById(self::CHUNK_SIZE, function ($rows) use ($legacyNote): void {
                    foreach ($rows as $row) {
                        $ownerId = DB::table('envelopes')->where('id', $row->envelope_id)->value('user_id');
                        $ownerExists = $ownerId !== null
                            && DB::table('users')->where('id', $ownerId)->exists();

                        DB::table('transactions')->where('id', $row->id)->update([
                            'user_id' => $ownerExists ? $ownerId : null,
                            'note' => $legacyNote,
                            'schedule_id' => null,
                        ]);
                    }
                });

            Schema::table('transactions', function (Blueprint $table): void {
                $table->dropUnique(['ledger_id', 'schedule_id', 'event_at']);
                $table->dropIndex(['schedule_id']);
                $table->dropConstrainedForeignId('schedule_id');
            });
        });
    }

    public function down(): void
    {
        // The schema comes back; provenance cannot be restored — the future
        // rows are gone and the converted rows lost their schedule_id.
        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignId('schedule_id')->nullable()->constrained('envelope_schedules')->restrictOnDelete();
            $table->unique(['ledger_id', 'schedule_id', 'event_at']);
            $table->index('schedule_id');
        });
    }
};
