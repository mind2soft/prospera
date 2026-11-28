<?php

declare(strict_types=1);

use App\Models\EnvelopeSchedule;
use App\Models\ProfileScheduleAmount;
use App\Security\Amounts\AmountKeyRing;
use App\Security\Amounts\AmountKeyScope;
use App\Services\Schedules\ProfileScheduleAmounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            Schema::table('financial_profiles', function (Blueprint $table): void {
                $table->unsignedInteger('currency_revision')->default(0);
            });

            Schema::create('profile_schedule_amounts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
                $table->foreignId('schedule_id')->constrained('envelope_schedules')->cascadeOnDelete();
                $table->text('amount');
                $table->unique(['profile_id', 'schedule_id']);
                $table->index('schedule_id');
            });

            // Keep recurrence and provenance on the existing schedule ID.
            // Amounts are decrypted in their envelope context and encrypted
            // afresh in the destination profile context (never copied as bytes).
            $ring = app(AmountKeyRing::class);
            foreach (EnvelopeSchedule::withTrashed()->lazyById(200) as $schedule) {
                $ring->forget($schedule->envelope_id, AmountKeyScope::Envelope);
                DB::query()->fromSub(ProfileScheduleAmounts::envelopeReferences(envelopeId: $schedule->envelope_id), 'refs')
                    ->select('profile_id')->lazyById(200, 'profile_id')
                    ->each(function (object $row) use ($schedule, $ring): void {
                        $profileId = (int) $row->profile_id;
                        $ring->forget($profileId);
                        try {
                            ProfileScheduleAmounts::write($schedule, $profileId, $schedule->amount);
                        } finally {
                            $ring->forget($profileId);
                        }
                    });
                $ring->forget($schedule->envelope_id, AmountKeyScope::Envelope);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::table('financial_profiles')->where('currency_revision', '>', 0)->exists()) {
                throw new RuntimeException('Cannot roll back profile schedule amounts after currency conversion. Deploy a fix-forward release.');
            }

            $ring = app(AmountKeyRing::class);
            foreach (ProfileScheduleAmount::query()->lazyById(200) as $scoped) {
                $schedule = EnvelopeSchedule::withTrashed()->findOrFail($scoped->schedule_id);
                $ring->forget($scoped->profile_id);
                $ring->forget($schedule->envelope_id, AmountKeyScope::Envelope);
                if ($scoped->amount !== $schedule->amount) {
                    throw new RuntimeException('Cannot roll back a schedule amount that differs from its shared template. Deploy a fix-forward release.');
                }
            }

            Schema::dropIfExists('profile_schedule_amounts');
            Schema::table('financial_profiles', function (Blueprint $table): void {
                $table->dropColumn('currency_revision');
            });
        });
    }
};
