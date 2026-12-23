import { useQueryClient } from '@tanstack/vue-query';
import { useMutation, useQuery } from '@/composables/query';
import { notificationApi } from '@/lib/notificationApi';

export const notificationKeys = {
    all: ['notifications'] as const,
    list: () => [...notificationKeys.all, 'list'] as const,
    unreadCount: () => [...notificationKeys.all, 'unread-count'] as const,
};

/** The center's list — the latest notifications, newest first. */
export function useNotifications() {
    return useQuery({
        queryKey: notificationKeys.list(),
        queryFn: () => notificationApi.list(),
    });
}

/**
 * The unread badge count. The app default is `refetchOnWindowFocus: false`
 * with a 30s stale time; the badge opts back into a focus refresh — the
 * producers write their rows asynchronously (queued), so the count should
 * be the current one whenever the user returns to the app. No polling
 * interval in v1: focus and navigation refreshes cover it; a producer that
 * needs tighter freshness can add one on top.
 */
export function useUnreadNotificationCount() {
    return useQuery({
        queryKey: notificationKeys.unreadCount(),
        queryFn: () => notificationApi.unreadCount(),
        refetchOnWindowFocus: true,
    });
}

/** Read state touches the list (row state) and the badge together. */
function useInvalidateNotifications() {
    const queryClient = useQueryClient();

    return (): void => {
        void queryClient.invalidateQueries({
            queryKey: notificationKeys.all,
        });
    };
}

export function useMarkNotificationRead() {
    const invalidate = useInvalidateNotifications();

    return useMutation({
        mutationFn: (id: string) => notificationApi.markRead(id),
        onSuccess: () => invalidate(),
    });
}

export function useMarkAllNotificationsRead() {
    const invalidate = useInvalidateNotifications();

    return useMutation({
        mutationFn: () => notificationApi.markAllRead(),
        onSuccess: () => invalidate(),
    });
}
