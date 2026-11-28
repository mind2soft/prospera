import { useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { invalidateDashboardData } from '@/composables/dashboardQueries';
import { invalidateLedgerTransactions } from '@/composables/ledgerQueries';
import {
    type QueryKey,
    useMutation,
    useOptimisticMutation,
    useQuery,
} from '@/composables/query';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { type AddEnvelopeInput, budgetApi } from '@/lib/budgetApi';
import { budgetSaveQueue } from '@/lib/budgetSaveQueue';
import type { Budget, BudgetDetail } from '@/types';

/** The two raw cache shapes under the `['budgets']` family. */
type BudgetListCache = { budgets: Budget[] };
type BudgetDetailCache = { budget: BudgetDetail };

export const budgetKeys = {
    root: ['budgets'] as const,
    all: (profileId: number) => ['budgets', profileId] as const,
    detail: (id: number) => ['budgets', 'detail', id] as const,
};

function budgetKey(id: MaybeRefOrGetter<number | null>): QueryKey {
    return budgetKeys.detail(toValue(id) ?? 0);
}

export function useBudgets() {
    const { profileId } = useCurrentProfile();

    return useQuery({
        queryKey: computed(() => budgetKeys.all(toValue(profileId) ?? 0)),
        queryFn: () => budgetApi.list(toValue(profileId) ?? 0),
        enabled: computed(() => toValue(profileId) !== null),
        select: (data) => data.budgets,
    });
}

export function useBudget(
    id: MaybeRefOrGetter<number | null>,
    profileId: MaybeRefOrGetter<number | null>,
) {
    return useQuery({
        queryKey: computed(() => budgetKey(id)),
        queryFn: () => budgetApi.get(toValue(id) ?? 0, toValue(profileId) ?? 0),
        enabled: computed(
            () => toValue(id) !== null && toValue(profileId) !== null,
        ),
        select: (data) => data.budget,
    });
}

export function useCreateBudget() {
    const queryClient = useQueryClient();
    const { profileId } = useCurrentProfile();

    return useMutation({
        mutationFn: () =>
            budgetApi.create({ profile_id: toValue(profileId) ?? 0 }),
        onSuccess: (data) => {
            queryClient.setQueryData(budgetKey(data.budget.id), {
                budget: data.budget,
            });
            void queryClient.invalidateQueries({
                queryKey: ['budgets'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
            invalidateDashboardData(queryClient);
        },
    });
}

export function usePublishBudget() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({ id, month }: { id: number; month: string }) =>
            budgetApi.publish(id, month),
        onSuccess: (data) => {
            queryClient.setQueryData(budgetKey(data.budget.id), {
                budget: data.budget,
            });
            void queryClient.invalidateQueries({ queryKey: ['budgets'] });
            invalidateLedgerTransactions(queryClient);
            invalidateDashboardData(queryClient);
        },
    });
}

export function useCloneBudget() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: (id: number) => budgetApi.clone(id),
        onSuccess: (data) => {
            queryClient.setQueryData(budgetKey(data.budget.id), {
                budget: data.budget,
            });
            void queryClient.invalidateQueries({ queryKey: ['budgets'] });
        },
    });
}

export function useDeleteBudget() {
    const queryClient = useQueryClient();

    return useOptimisticMutation({
        mutationFn: (id: number) => budgetApi.destroy(id),
        optimistic: {
            // A budget's removal from the list is fully known from its id;
            // detail entries are removed by the existing onSuccess below.
            targets: (id) => [
                {
                    queryKey: budgetKeys.root,
                    exact: false,
                    update: (
                        previous:
                            | BudgetListCache
                            | BudgetDetailCache
                            | undefined,
                    ) =>
                        previous === undefined || !('budgets' in previous)
                            ? undefined
                            : {
                                  ...previous,
                                  budgets: previous.budgets.filter(
                                      (budget) => budget.id !== id,
                                  ),
                              },
                },
            ],
            // onSuccess already invalidates the whole family (and removes the
            // detail entry), so the helper must not refetch it twice.
            invalidateOnSuccess: false,
        },
        onSuccess: (_data, id) => {
            queryClient.removeQueries({ queryKey: budgetKeys.detail(id) });
            void queryClient.invalidateQueries({ queryKey: budgetKeys.root });
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
            invalidateLedgerTransactions(queryClient);
            invalidateDashboardData(queryClient);
        },
    });
}

export function useAddEnvelope() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            budgetId,
            input,
            profileId,
        }: {
            budgetId: number;
            input: AddEnvelopeInput;
            profileId: number;
        }) => budgetApi.addEnvelope(budgetId, input, profileId),
        onSuccess: (_data, { budgetId }) => {
            void queryClient.invalidateQueries({
                queryKey: budgetKeys.detail(budgetId),
            });
            invalidateDashboardData(queryClient);
        },
    });
}

export function useUpdateEnvelope() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            budgetId,
            envelopeId,
            amount,
            expectedRevision,
            unload,
        }: {
            budgetId: number;
            envelopeId: number;
            amount: number;
            expectedRevision: number;
            /** True for a `pagehide` flush: the save may ride keepalive (#54). */
            unload?: boolean;
        }) =>
            budgetApi.updateEnvelope(
                budgetId,
                envelopeId,
                {
                    amount,
                    expected_revision: expectedRevision,
                },
                {
                    unload: unload === true,
                    profileId: queryClient.getQueryData<BudgetDetailCache>(
                        budgetKeys.detail(budgetId),
                    )?.budget.profile_id,
                },
            ),
        onSuccess: (_data, { budgetId, envelopeId, amount }) => {
            // TanStack runs this onSuccess before `mutateAsync` resolves, and
            // the queue records the acknowledgment only after — so this save
            // still reports itself as pending at this point. Ask the queue
            // whether anything besides it is unsaved: a queued or in-flight
            // newer amount must survive this older save's refetch.
            if (
                budgetSaveQueue.hasPendingEdits(budgetId, {
                    envelopeId,
                    amount,
                })
            ) {
                return;
            }
            void queryClient.invalidateQueries({
                queryKey: budgetKeys.detail(budgetId),
            });
            invalidateDashboardData(queryClient);
        },
    });
}

export function useRemoveEnvelope() {
    const queryClient = useQueryClient();

    return useOptimisticMutation({
        mutationFn: ({
            budgetId,
            envelopeId,
        }: {
            budgetId: number;
            envelopeId: number;
        }) => budgetApi.removeEnvelope(budgetId, envelopeId),
        optimistic: {
            targets: ({ budgetId, envelopeId }) => [
                {
                    queryKey: budgetKeys.detail(budgetId),
                    update: (previous: BudgetDetailCache | undefined) =>
                        previous === undefined
                            ? undefined
                            : {
                                  ...previous,
                                  budget: {
                                      ...previous.budget,
                                      envelopes:
                                          previous.budget.envelopes.filter(
                                              (envelope) =>
                                                  envelope.envelope_id !==
                                                  envelopeId,
                                          ),
                                  },
                              },
                },
            ],
        },
        onSuccess: () => {
            // The helper refetches the detail; the dashboard aggregates are
            // not part of that cache and still need their invalidation.
            invalidateDashboardData(queryClient);
        },
    });
}

// --- sharing (profile members only) -----------------------------------------

export function useSetBudgetShare() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            budgetId,
            userId,
            permission,
        }: {
            budgetId: number;
            userId: number;
            permission: string;
        }) => budgetApi.setShare(budgetId, userId, permission),
        onSuccess: (_data, { budgetId }) => {
            void queryClient.invalidateQueries({
                queryKey: budgetKeys.detail(budgetId),
            });
        },
    });
}

export function useRemoveBudgetShare() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            budgetId,
            userId,
        }: {
            budgetId: number;
            userId: number;
        }) => budgetApi.removeShare(budgetId, userId),
        onSuccess: (_data, { budgetId }) => {
            void queryClient.invalidateQueries({
                queryKey: budgetKeys.detail(budgetId),
            });
        },
    });
}

export function useTransferBudgetOwnership() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            budgetId,
            userId,
        }: {
            budgetId: number;
            userId: number;
        }) => budgetApi.transferOwnership(budgetId, userId),
        onSuccess: (data) => {
            void queryClient.invalidateQueries({
                queryKey: budgetKeys.detail(data.budget.id),
            });
            void queryClient.invalidateQueries({ queryKey: ['budgets'] });
        },
    });
}
