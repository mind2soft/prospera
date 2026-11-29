import { usePage } from '@inertiajs/vue3';
import { useQueryClient } from '@tanstack/vue-query';
import { computed, onScopeDispose, type Ref, shallowRef, watch } from 'vue';
import { useQuery } from '@/composables/query';
import { ApiError } from '@/lib/api';
import { browserTimeZone, calendarDate } from '@/lib/calendar';
import {
    type Batch,
    compareLayouts,
    isDashboardAccessRejection,
    type Layout,
    overviewApi,
    type Period,
    type WidgetWrite,
} from '@/lib/dashboardOverview';
import {
    beginOverviewCache,
    type CacheScope,
    cacheReadIsCurrent,
    purgeOverviewCache,
    writeOverviewCache,
} from '@/lib/dashboardOverviewCache';

const root = ['dashboard'] as const;
const layoutKey = (user: number, profile: number) =>
    [...root, user, profile, 'layout'] as const;
const batchKey = (scope: CacheScope | null, layout: Layout | undefined) =>
    [
        ...root,
        scope?.userId ?? 0,
        scope?.profileId ?? 0,
        'batch',
        layout?.revision,
        layout?.period,
        scope?.timezone,
        scope?.currencyRevision,
        layout?.layout_id,
    ] as const;

export function invalidateOverview(client: ReturnType<typeof useQueryClient>) {
    void purgeOverviewCache();
    void client
        .cancelQueries({ queryKey: root })
        .then(() => client.invalidateQueries({ queryKey: root }));
}

export function useDashboardOverview(
    profileId: Readonly<Ref<number | null>>,
    currencyRevision: Readonly<Ref<number | undefined>>,
) {
    const client = useQueryClient();
    const page = usePage();
    const userId = computed(() => page.props.auth?.user?.id ?? 0);
    const scope = computed<CacheScope | null>(() =>
        profileId.value && userId.value && currencyRevision.value !== undefined
            ? {
                  userId: userId.value,
                  profileId: profileId.value,
                  currencyRevision: currencyRevision.value,
                  timezone: browserTimeZone() ?? 'UTC',
                  today: calendarDate(),
              }
            : null,
    );
    const authorizedScope = shallowRef<CacheScope>();
    const accessError = shallowRef(false);

    function rejectAccess(error: unknown, current = scope.value) {
        if (!current || !isDashboardAccessRejection(error)) return;
        void purgeOverviewCache(current.userId, current.profileId);
        if (scope.value !== current) return;
        authorizedScope.value = undefined;
        accessError.value = true;
        void client.cancelQueries({
            queryKey: layoutKey(current.userId, current.profileId),
            exact: true,
        });
    }
    const layoutQuery = useQuery({
        queryKey: computed(() => layoutKey(userId.value, profileId.value ?? 0)),
        queryFn: async ({ queryKey, signal }) => {
            const current = scope.value;
            const response = await overviewApi.layout(
                queryKey[1],
                queryKey[2],
                signal,
            );
            if (
                !signal.aborted &&
                current &&
                current.userId === queryKey[1] &&
                current.profileId === queryKey[2]
            ) {
                const known = client.getQueryData<Layout>(queryKey);
                if (known && compareLayouts(known, response) > 0) return known;
                if (known && known.layout_id !== response.layout_id) {
                    void purgeOverviewCache(current.userId, current.profileId);
                }
                if (response.widgets.some((widget) => 'status' in widget)) {
                    // This can arrive without a new batch (same revision).
                    void purgeOverviewCache(current.userId, current.profileId);
                }
                accessError.value = false;
                authorizedScope.value = current;
            }
            return response;
        },
        enabled: computed(() => scope.value !== null),
        staleTime: 0,
        gcTime: 0,
        refetchOnWindowFocus: true,
    });
    const layout = computed(() =>
        scope.value === authorizedScope.value &&
        layoutQuery.isFetchedAfterMount.value &&
        !layoutQuery.isError.value
            ? layoutQuery.data.value
            : undefined,
    );
    const optimistic = shallowRef<{ request: symbol; batch: Batch }>();
    const batchQuery = useQuery({
        queryKey: computed(() => batchKey(scope.value, layout.value)),
        enabled: computed(
            () => !!scope.value && !!layout.value?.widgets.length,
        ),
        gcTime: 0,
        refetchOnWindowFocus: 'always',
        refetchInterval: 15 * 60 * 1000,
        queryFn: async ({ queryKey, signal }) => {
            const current = scope.value;
            const saved = layout.value;
            if (
                !current ||
                !saved ||
                current.userId !== queryKey[1] ||
                current.profileId !== queryKey[2] ||
                saved.revision !== queryKey[4] ||
                saved.layout_id !== queryKey[8]
            )
                throw new Error('Dashboard layout is unavailable');
            const request = { ...current, today: calendarDate() };
            const requestId = Symbol();
            const redacted = saved.widgets.some((widget) => 'status' in widget);
            const read = await beginOverviewCache(request, saved, !redacted);
            if (signal.aborted) throw signal.reason;
            if (
                read?.batch &&
                cacheReadIsCurrent(read) &&
                scope.value === current &&
                layout.value === saved
            ) {
                optimistic.value = { request: requestId, batch: read.batch };
            }
            try {
                const result = await overviewApi.batch(
                    current.userId,
                    current.profileId,
                    saved,
                    current.timezone,
                    signal,
                );
                if (!signal.aborted) {
                    // Mark layout metadata restricted as soon as the data request
                    // detects a revocation; never open an editor on old metadata.
                    if (
                        saved.widgets.some(
                            (widget) =>
                                !('status' in widget) &&
                                result.widgets[widget.id]?.status ===
                                    'restricted',
                        )
                    ) {
                        client.setQueryData<Layout>(
                            layoutKey(current.userId, current.profileId),
                            (known) =>
                                !known || compareLayouts(known, saved) !== 0
                                    ? known
                                    : {
                                          ...known,
                                          widgets: known.widgets.map(
                                              (widget) =>
                                                  result.widgets[widget.id]
                                                      ?.status === 'restricted'
                                                      ? {
                                                            id: widget.id,
                                                            column_width:
                                                                widget.column_width,
                                                            status: 'restricted' as const,
                                                        }
                                                      : widget,
                                          ),
                                      },
                        );
                    }
                    void writeOverviewCache(request, saved, result, read);
                }
                return { scope: current, result };
            } catch (error) {
                if (!signal.aborted && isDashboardAccessRejection(error)) {
                    rejectAccess(error, current);
                } else if (
                    !signal.aborted &&
                    error instanceof ApiError &&
                    [409, 428].includes(error.status)
                ) {
                    void purgeOverviewCache(current.userId, current.profileId);
                    if (error.status === 409) {
                        void client.invalidateQueries({
                            queryKey: layoutKey(
                                current.userId,
                                current.profileId,
                            ),
                            exact: true,
                        });
                    }
                }
                throw error;
            } finally {
                if (optimistic.value?.request === requestId)
                    optimistic.value = undefined;
            }
        },
    });
    watch(
        [scope, layout],
        () => {
            optimistic.value = undefined;
        },
        { flush: 'sync' },
    );
    watch(
        () => layoutQuery.error.value,
        (error) => rejectAccess(error),
    );
    const batch = computed(() => {
        const saved = layout.value;
        if (!saved || batchQuery.isError.value) return;
        const fresh = batchQuery.data.value;
        const current = scope.value;
        if (
            fresh &&
            current &&
            fresh.scope.userId === current.userId &&
            fresh.scope.profileId === current.profileId &&
            fresh.scope.currencyRevision === current.currencyRevision &&
            fresh.scope.timezone === current.timezone &&
            fresh.result.layout_id === saved.layout_id &&
            fresh.result.revision === saved.revision &&
            fresh.result.period === saved.period
        )
            return fresh.result;
        return optimistic.value?.batch;
    });
    const saving = shallowRef(false);
    const saveError = shallowRef<unknown>();
    let active = true;
    onScopeDispose(() => {
        active = false;
    });
    watch(scope, () => {
        saveError.value = undefined;
        accessError.value = false;
    });

    async function save(
        period: Period,
        widgets: WidgetWrite[],
        revision = layout.value?.revision,
        layoutId = layout.value?.layout_id,
    ): Promise<boolean> {
        const current = scope.value;
        const saved = layout.value;
        if (!current || !saved || saving.value) return false;
        saving.value = true;
        saveError.value = undefined;
        const key = layoutKey(current.userId, current.profileId);
        try {
            // The editor is pinned to the revision at which it opened.
            if (revision !== saved.revision || layoutId !== saved.layout_id)
                throw new ApiError('', 409);
            await client.cancelQueries({ queryKey: key, exact: true });
            const result = await overviewApi.save(
                current.userId,
                current.profileId,
                saved,
                period,
                widgets,
            );
            void purgeOverviewCache(current.userId, current.profileId);
            if (active && authorizedScope.value === current)
                client.setQueryData<Layout>(key, (known) =>
                    known && compareLayouts(known, result) >= 0
                        ? known
                        : result,
                );
            else if (!active || scope.value !== current)
                void client.invalidateQueries({ queryKey: key, exact: true });
            return true;
        } catch (error) {
            if (active && scope.value === current) saveError.value = error;
            rejectAccess(error, current);
            if (error instanceof ApiError && error.status === 409) {
                void purgeOverviewCache(current.userId, current.profileId);
                void client.invalidateQueries({ queryKey: key, exact: true });
            }
            return false;
        } finally {
            saving.value = false;
        }
    }

    return {
        userId,
        layoutQuery,
        layout,
        batchQuery,
        batch,
        saving,
        saveError,
        save,
        accessError,
        rejectAccess,
    };
}
