import { useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { invalidateDashboardData } from '@/composables/dashboardQueries';
import { useMutation, useQuery } from '@/composables/query';
import { envelopeApi } from '@/lib/envelopeApi';
import type { Envelope } from '@/types';

export const envelopeKeys = {
    all: ['envelopes'] as const,
    options: ['envelopes', 'options'] as const,
    shares: (id: number) => ['envelopes', 'shares', id] as const,
};

/**
 * All envelopes visible to the user (own + shared via profile membership),
 * each with its effective permission ("none" = metadata-only).
 */
export function useEnvelopeOptions(dashboardUserId?: number) {
    return useQuery({
        queryKey:
            dashboardUserId === undefined
                ? envelopeKeys.options
                : ([
                      ...envelopeKeys.options,
                      'dashboard',
                      dashboardUserId,
                  ] as const),
        queryFn: ({ signal }) => envelopeApi.list(dashboardUserId, signal),
        select: (data) => data.envelopes,
        ...(dashboardUserId === undefined
            ? {}
            : { gcTime: 0, staleTime: 0, refetchOnWindowFocus: true }),
    });
}

export function useEnvelopeShares(id: MaybeRefOrGetter<number | null>) {
    return useQuery({
        queryKey: computed(() => envelopeKeys.shares(toValue(id) ?? 0)),
        queryFn: () => envelopeApi.shares(toValue(id) ?? 0),
        enabled: computed(() => toValue(id) !== null),
        select: (data) => data.shares,
    });
}

export function useSetEnvelopeShare() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            envelopeId,
            userId,
            permission,
        }: {
            envelopeId: number;
            userId: number;
            permission: string;
        }) => envelopeApi.setShare(envelopeId, userId, permission),
        onSuccess: (_data, { envelopeId }) => {
            void queryClient.invalidateQueries({
                queryKey: envelopeKeys.shares(envelopeId),
            });
            void queryClient.invalidateQueries({ queryKey: envelopeKeys.all });
            invalidateDashboardData(queryClient);
        },
    });
}

export function useRemoveEnvelopeShare() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({
            envelopeId,
            userId,
        }: {
            envelopeId: number;
            userId: number;
        }) => envelopeApi.removeShare(envelopeId, userId),
        onSuccess: (_data, { envelopeId }) => {
            void queryClient.invalidateQueries({
                queryKey: envelopeKeys.shares(envelopeId),
            });
            void queryClient.invalidateQueries({ queryKey: envelopeKeys.all });
            invalidateDashboardData(queryClient);
        },
    });
}

export function useTransferEnvelopeOwnership() {
    const queryClient = useQueryClient();
    const invalidateAll = () => {
        invalidateDashboardData(queryClient);
        void queryClient.invalidateQueries();
    };

    return useMutation({
        mutationFn: ({
            envelopeId,
            userId,
        }: {
            envelopeId: number;
            userId: number;
        }) => envelopeApi.transferOwnership(envelopeId, { user_id: userId }),
        onSuccess: (data) => {
            const envelope: Envelope = data.envelope;
            void queryClient.invalidateQueries({
                queryKey: envelopeKeys.shares(envelope.id),
            });
            invalidateAll();
        },
    });
}
