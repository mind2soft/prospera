import { api, setResourceShare } from '@/lib/api';
import * as ledgers from '@/routes/data/ledgers';
import * as ledgerShares from '@/routes/data/ledgers/shares';
import * as ledgerTransactionNotes from '@/routes/data/ledgers/transaction-notes';
import * as ledgerTransactions from '@/routes/data/ledgers/transactions';
import * as transactions from '@/routes/data/transactions';
import type { Ledger, ResourceMember, Transaction } from '@/types';

export type CreateLedgerInput = {
    profile_id: number;
    name: string;
    start_date: string;
    end_date: string;
    starting_balance: number; // non-negative integer (0 allowed)
    starting_balance_type: 'cash' | 'debt';
};

/** Mirrors Transaction::NOTE_MAX_LENGTH on the server. */
export const NOTE_MAX_LENGTH = 200;

export type AddTransactionInput = {
    envelope_id: number;
    amount: number; // positive currency units, up to two decimal places
    event_at: string; // ISO date ("2026-10-30")
    note?: string | null;
};

/** Mirrors the batch API's maximum ID count. */
export const TRANSACTION_BATCH_LIMIT = 100;

export type TransactionChanges = Partial<Omit<AddTransactionInput, 'note'>> &
    (
        | { note?: string; clear_note?: never }
        | { note?: never; clear_note: true }
    );

export type BatchUpdateTransactionsInput = TransactionChanges & {
    transaction_ids: number[];
};

export type TransactionUpdateFailure = 'not_found' | 'scheduled' | 'forbidden';

export type TransactionUpdateResult =
    | { id: number; status: 'updated'; transaction: Transaction }
    | { id: number; status: 'failed'; code: TransactionUpdateFailure };

/** An envelope offered by the transaction picker (contributor+; no budget required). */
export type PickerEnvelope = {
    envelope_id: number;
    name: string;
    color: string;
    direction: 'expense' | 'revenue';
};

export const ledgerApi = {
    list: (profileId: number): Promise<{ ledgers: Ledger[] }> =>
        api(ledgers.index({ query: { profile_id: profileId } }), { profileId }),

    create: (input: CreateLedgerInput): Promise<{ ledger: Ledger }> =>
        api(ledgers.store(), { body: input, profileId: input.profile_id }),

    destroy: (id: number): Promise<void> => api(ledgers.destroy(id)),

    close: (id: number): Promise<{ ledger: Ledger }> => api(ledgers.close(id)),

    reopen: (id: number): Promise<{ ledger: Ledger }> =>
        api(ledgers.reopen(id)),

    transactions: (
        id: number,
        profileId: number,
        fromDate: string,
        toDate: string,
        signal?: AbortSignal,
    ): Promise<{ transactions: Transaction[] }> =>
        api(
            ledgerTransactions.index(id, {
                query: { from_date: fromDate, to_date: toDate },
            }),
            { profileId, signal },
        ),

    addTransaction: (
        id: number,
        profileId: number,
        input: AddTransactionInput,
    ): Promise<{ transaction: Transaction }> =>
        api(ledgerTransactions.store(id), { body: input, profileId }),

    destroyTransaction: (transactionId: number): Promise<void> =>
        api(transactions.destroy(transactionId)),

    /** Undo a deletion, within the server's undo window. */
    restoreTransaction: (transactionId: number): Promise<void> =>
        api(transactions.restore(transactionId)),

    /** The envelope's latest distinct notes across the ledger's profile. */
    noteSuggestions: (
        id: number,
        envelopeId: number,
    ): Promise<{ notes: string[] }> =>
        api(
            ledgerTransactionNotes.index(id, {
                query: { envelope_id: envelopeId },
            }),
        ),

    batchUpdateTransactions: (
        ledgerId: number,
        profileId: number,
        input: BatchUpdateTransactionsInput,
    ): Promise<{ results: TransactionUpdateResult[] }> =>
        api(ledgerTransactions.batchUpdate(ledgerId), {
            body: input,
            profileId,
        }),

    shares: (id: number): Promise<{ shares: ResourceMember[] }> =>
        api(ledgerShares.index(id)),

    setShare: (id: number, userId: number, permission: string): Promise<void> =>
        setResourceShare(
            {
                update: ledgerShares.update({ ledger: id, userId }),
                store: ledgerShares.store(id),
            },
            userId,
            permission,
        ),

    removeShare: (id: number, userId: number): Promise<void> =>
        api(ledgerShares.destroy({ ledger: id, userId })),

    transferOwnership: (
        id: number,
        userId: number,
    ): Promise<{ ledger: Ledger }> =>
        api(ledgers.transferOwnership(id), { body: { user_id: userId } }),
};
