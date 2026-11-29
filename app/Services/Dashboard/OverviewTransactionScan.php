<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Ledger;
use App\Models\Transaction;
use App\Security\Amounts\AmountCipher;
use App\Security\Amounts\AmountDecryptionException;
use App\Security\Amounts\AmountKeyRing;

final readonly class OverviewTransactionScan
{
    public const int CHUNK_SIZE = 500;

    public function __construct(private AmountKeyRing $keys) {}

    /**
     * @param  list<int>  $allowedEnvelopeIds  the union of fully authorized widget selections
     * @return array<int, array<string, int>> Envelope id → bucket start → signed minor units
     */
    public function totals(int $profileId, DashboardWindow $window, array $allowedEnvelopeIds): array
    {
        if ($allowedEnvelopeIds === []) {
            return [];
        }

        $totals = [];

        // The ledger subquery covers open and closed ledgers without retaining
        // their IDs in PHP. The soft-delete scope excludes pending deletions.
        foreach (Transaction::query()
            ->select(['id', 'ledger_id', 'envelope_id', 'event_at', 'amount'])
            ->whereIn('ledger_id', Ledger::query()->where('profile_id', $profileId)->select('id'))
            ->whereIntegerInRaw('envelope_id', $allowedEnvelopeIds)
            ->where('event_at', '>=', $window->from)
            ->where('event_at', '<', $window->to->addDay())
            ->lazyById(self::CHUNK_SIZE) as $row) {
            $attributes = $row->getRawOriginal();
            $payload = $attributes['amount'];

            if (! AmountCipher::looksEncrypted($payload)) {
                throw new AmountDecryptionException('A dashboard transaction amount is not encrypted.');
            }

            /** @var string $payload */
            $amount = $this->keys->decrypt($payload, Transaction::amountContextFor('amount', $attributes, $profileId));
            $id = $row->envelope_id;
            $bucket = $window->bucketKey($row->event_at);
            $totals[$id][$bucket] = ($totals[$id][$bucket] ?? 0) + $amount;
        }

        return $totals;
    }
}
