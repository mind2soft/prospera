<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetEnvelope;
use App\Models\Envelope;
use App\Models\EnvelopeSchedule;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\ProfileScheduleAmount;
use App\Models\Transaction;
use App\Models\User;
use App\Security\Amounts\AmountKeyRing;
use App\Security\Amounts\AmountKeyScope;
use App\Services\Schedules\ProfileScheduleAmounts;
use App\Support\CurrencyConversionRate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class ConvertProfileCurrency
{
    private const WHOLE_LIMIT = 999999999;

    private const MINOR_LIMIT = 99999999999;

    public function __construct(private AmountKeyRing $ring) {}

    public function handle(User $owner, int $id, string $currency, int $expectedRevision, CurrencyConversionRate $rate): FinancialProfile
    {
        return DB::transaction(function () use ($owner, $id, $currency, $expectedRevision, $rate): FinancialProfile {
            $profile = FinancialProfile::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($owner)->authorize('manage', $profile);
            if ($profile->currency_revision !== $expectedRevision) {
                throw new HttpResponseException(response()->json([
                    'message' => __('The profile currency changed. Reload and try again.'),
                ], 409));
            }
            if ($profile->currency === $currency) {
                throw ValidationException::withMessages(['currency' => __('Choose a different currency.')]);
            }

            $ledgers = Ledger::query()->where('profile_id', $id);
            $budgets = Budget::query()->where('profile_id', $id);
            foreach ((clone $ledgers)->select('id')->lockForUpdate()->lazyById(500) as $_) {
                // Hold each ledger root until commit, including closed history.
            }
            foreach ((clone $budgets)->select('id')->lockForUpdate()->lazyById(500) as $_) {
                // Budget writers and schedule reconciliation use these roots.
            }

            $envelopeIds = DB::query()->fromSub(ProfileScheduleAmounts::envelopeReferences(profileId: $id), 'refs')
                ->select('envelope_id');
            $scopedScheduleIds = ProfileScheduleAmount::query()->where('profile_id', $id)->select('schedule_id');
            $envelopes = Envelope::query()->where(fn ($query) => $query->whereIn('id', $envelopeIds)
                ->orWhereIn('id', EnvelopeSchedule::withTrashed()->whereIn('id', $scopedScheduleIds)->select('envelope_id')));
            foreach ((clone $envelopes)->select('id')->sharedLock()->lazyById(500) as $envelope) {
                $this->ring->forget($envelope->id, AmountKeyScope::Envelope);
            }
            $this->ring->forget($id);

            foreach ($ledgers->lazyById(500) as $ledger) {
                $ledger->starting_balance = $rate->convert($ledger->starting_balance, self::WHOLE_LIMIT);
                $this->save($ledger);
            }
            foreach (BudgetEnvelope::query()->whereIn('budget_id', $budgets->select('id'))->lazyById(500) as $assignment) {
                $assignment->amount = $rate->convert($assignment->amount, self::WHOLE_LIMIT);
                $assignment->revision++;
                $this->save($assignment);
            }
            foreach (Transaction::withTrashed()->whereIn('ledger_id', $ledgers->select('id'))->lazyById(500) as $transaction) {
                $transaction->setAmountMinorUnits($rate->convert($transaction->amountMinorUnits(), self::MINOR_LIMIT));
                $this->save($transaction);
            }

            foreach (EnvelopeSchedule::withTrashed()->where(fn ($query) => $query
                ->whereIn('envelope_id', $envelopeIds)->orWhereIn('id', $scopedScheduleIds))->lazyById(500) as $schedule) {
                $amount = ProfileScheduleAmounts::read($schedule, $id);
                ProfileScheduleAmounts::write($schedule, $id, $rate->convert($amount, self::MINOR_LIMIT));
            }

            $profile->currency = $currency;
            $profile->currency_revision++;
            $this->save($profile);

            return $profile;
        }, attempts: 3);
    }

    private function save(Model $model): void
    {
        if (! $model->saveQuietly()) {
            throw new RuntimeException('Could not persist the currency conversion.');
        }
    }
}
