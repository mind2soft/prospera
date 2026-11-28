import { useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { invalidateDashboardData } from '@/composables/dashboardQueries';
import {
    type QueryKey,
    useMutation,
    useOptimisticMutation,
    useQuery,
} from '@/composables/query';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import {
    type AddTransactionInput,
    type CreateLedgerInput,
    ledgerApi,
} from '@/lib/ledgerApi';
import type { Ledger, Transaction } from '@/types';

export const ledgerKeys = {
    root: ['ledgers'] as const,
    all: (profileId: number) => ['ledgers', profileId] as const,
    detail: (id: number) => ['ledgers', 'detail', id] as const,
    transactions: (id: number) => ['ledgers', 'transactions', id] as const,
    /** Prefix covering every ledger transaction-report query. */
    transactionsRoot: ['ledgers', 'transactions'] as const,
    shares: (id: number) => ['ledgers', 'shares', id] as const,
};

function ledgerKey(id: MaybeRefOrGetter<number | null>): QueryKey {
    return ledgerKeys.detail(toValue(id) ?? 0);
}

/**
 * Ledger transaction reports derive "remaining allocated" from the
 * **published** budget of each displayed month. Publishing (which replaces
 * the month's published budget) or deleting a budget therefore changes
 * values a cached ledger report may still show: its query keys carry the
 * ledger and the date range, not the budget, and the app-wide 30-second
 * `staleTime` with refetch-on-focus disabled would otherwise serve the
 * stale amounts after returning to the Ledger.
 *
 * The whole key family is invalidated rather than a narrower
 * profile/month-scoped prefix: the transaction keys do not carry the
 * profile, so any narrower prefix would have to be invented here. This
 * also keeps the callers free of any dependency on the profile selected
 * when the mutation's response lands.
 */
export function invalidateLedgerTransactions(
    queryClient: ReturnType<typeof useQueryClient>,
): void {
    void queryClient.invalidateQueries({
        queryKey: ledgerKeys.transactionsRoot,
    });
}

export function useLedgers() {
    const { profileId } = useCurrentProfile();

    return useQuery({
        queryKey: computed(() => ledgerKeys.all(toValue(profileId) ?? 0)),
        queryFn: () => ledgerApi.list(toValue(profileId) ?? 0),
        enabled: computed(() => toValue(profileId) !== null),
        select: (data) => data.ledgers,
    });
}

export function useLedgerTransactions(
    ledgerId: MaybeRefOrGetter<number | null>,
    profileId: MaybeRefOrGetter<number | null>,
    fromDate: MaybeRefOrGetter<string>,
    toDate: MaybeRefOrGetter<string>,
) {
    return useQuery({
        queryKey: computed(() => [
            ...ledgerKeys.transactions(toValue(ledgerId) ?? 0),
            toValue(fromDate),
            toValue(toDate),
        ]),
        queryFn: () =>
            ledgerApi.transactions(
                toValue(ledgerId) ?? 0,
                toValue(profileId) ?? 0,
                toValue(fromDate),
                toValue(toDate),
            ),
        enabled: computed(
            () => toValue(ledgerId) !== null && toValue(profileId) !== null,
        ),
        select: (data) => data.transactions,
    });
}

/**
 * Note suggestions for the selected envelope. Keyed under the ledger's
 * transactions so recording or editing a note refreshes them.
 */
export function useTransactionNoteSuggestions(
    ledgerId: MaybeRefOrGetter<number | null>,
    envelopeId: MaybeRefOrGetter<number | null>,
) {
    return useQuery({
        queryKey: computed(() => [
            ...ledgerKeys.transactions(toValue(ledgerId) ?? 0),
            'notes',
            toValue(envelopeId) ?? 0,
        ]),
        queryFn: () =>
            ledgerApi.noteSuggestions(
                toValue(ledgerId) ?? 0,
                toValue(envelopeId) ?? 0,
            ),
        enabled: computed(
            () => toValue(ledgerId) !== null && toValue(envelopeId) !== null,
        ),
        // Suggestions are optional: a refusal (e.g. no contributor access
        // to the envelope) leaves a plain field instead of retrying.
        retry: false,
        select: (data) => data.notes,
    });
}

export function useLedgerShares(
    ledgerId: MaybeRefOrGetter<number | null>,
    enabled?: MaybeRefOrGetter<boolean>,
) {
    return useQuery({
        queryKey: computed(() => ledgerKeys.shares(toValue(ledgerId) ?? 0)),
        queryFn: () => ledgerApi.shares(toValue(ledgerId) ?? 0),
        enabled: computed(
            () => (toValue(enabled) ?? true) && toValue(ledgerId) !== null,
        ),
        select: (data) => data.shares,
    });
}

export function useCreateLedger() {
    const queryClient = useQueryClient();
    const { profileId } = useCurrentProfile();

    return useMutation({
        mutationFn: (input: Omit<CreateLedgerInput, 'profile_id'>) =>
            ledgerApi.create({ ...input, profile_id: toValue(profileId) ?? 0 }),
        onSuccess: (data) => {
            queryClient.setQueryData(ledgerKey(data.ledger.id), {
                ledger: data.ledger,
            });
            void queryClient.invalidateQueries({ queryKey: ledgerKeys.root });
            invalidateDashboardData(queryClient);
        },
    });
}

export function useDeleteLedger() {
    const queryClient = useQueryClient();
    const { profileId } = useCurrentProfile();

    return useOptimisticMutation({
        mutationFn: (id: number) => ledgerApi.destroy(id),
        optimistic: {
            targets: (id) => [
                {
                    queryKey: ledgerKeys.all(toValue(profileId) ?? 0),
                    update: (previous: { ledgers: Ledger[] } | undefined) =>
                        previous === undefined
                            ? undefined
                            : {
                                  ...previous,
                                  ledgers: previous.ledgers.filter(
                                      (ledger) => ledger.id !== id,
                                  ),
                              },
                },
            ],
            // onSuccess invalidates the whole ledger root (and removes the
            // ledger's detail caches), so no second refetch here.
            invalidateOnSuccess: false,
        },
        onSuccess: (_data, id) => {
            queryClient.removeQueries({ queryKey: ledgerKey(id) });
            queryClient.removeQueries({
                queryKey: ledgerKeys.transactions(id),
            });
            queryClient.removeQueries({ queryKey: ledgerKeys.shares(id) });
            void queryClient.invalidateQueries({ queryKey: ledgerKeys.root });
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
            invalidateDashboardData(queryClient);
        },
    });
}

export function useCloseLedger() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: (id: number) => ledgerApi.close(id),
        onSuccess: (data) => {
            queryClient.setQueryData(ledgerKey(data.ledger.id), {
                ledger: data.ledger,
            });
            void queryClient.invalidateQueries({ queryKey: ledgerKeys.root });
        },
    });
}

export function useReopenLedger() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: (id: number) => ledgerApi.reopen(id),
        onSuccess: (data) => {
            queryClient.setQueryData(ledgerKey(data.ledger.id), {
                ledger: data.ledger,
            });
            void queryClient.invalidateQueries({ queryKey: ledgerKeys.root });
        },
    });
}

export function useAddTransaction(ledgerId: MaybeRefOrGetter<number | null>) {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({ input }: { input: AddTransactionInput }) =>
            ledgerApi.addTransaction(toValue(ledgerId) ?? 0, input),
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: ledgerKeys.transactions(toValue(ledgerId) ?? 0),
            });
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
            invalidateDashboardData(queryClient);
        },
    });
}

/** The two raw cache shapes under a ledger's transaction-key family. */
type TransactionReportCache = { transactions: Transaction[] };
type NoteSuggestionsCache = { notes: string[] };

export function useUpdateTransactionNote() {
    return useOptimisticMutation({
        mutationFn: ({
            transactionId,
            note,
        }: {
            transactionId: number;
            ledgerId: number;
            note: string | null;
        }) => ledgerApi.updateTransactionNote(transactionId, note),
        optimistic: {
            targets: ({ ledgerId }) => [
                {
                    // Every cached date-range report of this ledger shows the
                    // note; note-suggestion entries share the prefix but have
                    // no `transactions` array, so they are left untouched.
                    queryKey: ledgerKeys.transactions(ledgerId),
                    exact: false,
                    update: (
                        previous:
                            | TransactionReportCache
                            | NoteSuggestionsCache
                            | undefined,
                        { transactionId, note },
                    ) =>
                        previous === undefined || !('transactions' in previous)
                            ? undefined
                            : {
                                  ...previous,
                                  transactions: previous.transactions.map(
                                      (transaction) =>
                                          transaction.id === transactionId
                                              ? { ...transaction, note }
                                              : transaction,
                                  ),
                              },
                },
            ],
        },
    });
}

export function useDeleteTransaction(
    ledgerId: MaybeRefOrGetter<number | null>,
) {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({ transactionId }: { transactionId: number }) =>
            ledgerApi.destroyTransaction(transactionId),
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: ledgerKeys.transactions(toValue(ledgerId) ?? 0),
            });
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
            invalidateDashboardData(queryClient);
        },
    });
}

/**
 * Undo a transaction deletion. The undo toast outlives the page that raised
 * it (the toaster is app-wide), and TanStack only runs per-call `mutate()`
 * callbacks while the component is mounted: the feedback is passed here, at
 * the mutation level, so it still fires after navigating away.
 */
export function useRestoreTransaction(
    feedback: {
        onSuccess?: () => void;
        onError?: (error: unknown) => void;
    } = {},
) {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            transactionId,
        }: {
            transactionId: number;
            ledgerId: number;
        }) => ledgerApi.restoreTransaction(transactionId),
        onSuccess: (_data, { ledgerId }) => {
            void queryClient.invalidateQueries({
                queryKey: ledgerKeys.transactions(ledgerId),
            });
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
            invalidateDashboardData(queryClient);
            feedback.onSuccess?.();
        },
        onError: (error) => feedback.onError?.(error),
    });
}

// --- sharing (profile members only) -----------------------------------------

export function useSetLedgerShare() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            ledgerId,
            userId,
            permission,
        }: {
            ledgerId: number;
            userId: number;
            permission: string;
        }) => ledgerApi.setShare(ledgerId, userId, permission),
        onSuccess: (_data, { ledgerId }) => {
            void queryClient.invalidateQueries({
                queryKey: ledgerKeys.shares(ledgerId),
            });
        },
    });
}

export function useRemoveLedgerShare() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            ledgerId,
            userId,
        }: {
            ledgerId: number;
            userId: number;
        }) => ledgerApi.removeShare(ledgerId, userId),
        onSuccess: (_data, { ledgerId }) => {
            void queryClient.invalidateQueries({
                queryKey: ledgerKeys.shares(ledgerId),
            });
        },
    });
}

export function useTransferLedgerOwnership() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            ledgerId,
            userId,
        }: {
            ledgerId: number;
            userId: number;
        }) => ledgerApi.transferOwnership(ledgerId, userId),
        onSuccess: (data) => {
            const ledger: Ledger = data.ledger;
            void queryClient.setQueryData(ledgerKey(ledger.id), {
                ledger,
            });
            void queryClient.invalidateQueries({
                queryKey: ledgerKeys.shares(ledger.id),
            });
            void queryClient.invalidateQueries({ queryKey: ledgerKeys.root });
        },
    });
}
