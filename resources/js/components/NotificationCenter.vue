<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import QueryErrorState from '@/components/QueryErrorState.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import {
    useMarkAllNotificationsRead,
    useMarkNotificationRead,
    useNotifications,
    useUnreadNotificationCount,
} from '@/composables/notificationQueries';
import { useLocale } from '@/composables/useLocale';
import { errorMessage } from '@/lib/api';

/**
 * The notification center (issue #163, docs/notifications.md): the top-bar
 * bell with its unread badge, and the sheet it opens — the user's latest
 * notifications, rows of Laravel's `notifications` table. Rows render the
 * producer's payload contract (`title`/`body`/`params`/`action` — vue-i18n
 * keys, never raw copy; a missing key renders as the key itself). The email
 * heads-up is separate: the `announcements` toggle gates
 * `App\Mail\Announcement`, which carries no details and no links.
 */
const open = ref(false);

const { t } = useI18n();
const { locale } = useLocale();

const notifications = useNotifications();
const unread = useUnreadNotificationCount();
const markRead = useMarkNotificationRead();
const markAllRead = useMarkAllNotificationsRead();

const unreadCount = computed(() => unread.data.value?.count ?? 0);

const formatDate = (iso: string): string =>
    new Date(iso).toLocaleDateString(locale.value, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });

// The payload keys are resolved here, like the schedule summaries — the
// template reads display values only, and the rows follow the locale.
const rows = computed(() =>
    (notifications.data.value?.notifications ?? []).map((notification) => ({
        notification,
        title: t(notification.data.title, notification.data.params ?? {}),
        body:
            notification.data.body === undefined
                ? null
                : t(notification.data.body, notification.data.params ?? {}),
        action:
            notification.data.action === undefined
                ? null
                : {
                      label: t(notification.data.action.label),
                      url: notification.data.action.url,
                  },
        date: formatDate(notification.created_at),
    })),
);

const reportFailure = (error: Error): void => {
    toast.error(errorMessage(error, t('notifications.updateFailed')));
};
</script>

<template>
    <div class="flex items-center">
        <Button
            variant="ghost"
            size="icon"
            class="relative"
            :aria-label="
                unreadCount > 0
                    ? $t('notifications.bellWithUnread', { count: unreadCount })
                    : $t('notifications.bell')
            "
            data-testid="notification-bell"
            @click="open = true"
        >
            <Icon
                :name="
                    unreadCount > 0 ? 'notifications' : 'notifications-outline'
                "
                class="size-5"
                aria-hidden="true"
            />
            <Badge
                v-if="unreadCount > 0"
                variant="destructive"
                class="absolute -top-0.5 -right-0.5 min-w-5 rounded-full px-1 py-0 text-xs"
                data-testid="notification-badge"
            >
                {{ unreadCount > 99 ? '99+' : unreadCount }}
            </Badge>
        </Button>

        <Sheet v-model:open="open">
            <SheetContent
                class="flex flex-col gap-4 overflow-y-auto sm:max-w-md"
            >
                <SheetHeader>
                    <SheetTitle>{{ $t('notifications.title') }}</SheetTitle>
                    <SheetDescription>
                        {{ $t('notifications.description') }}
                    </SheetDescription>
                </SheetHeader>

                <div class="px-4">
                    <QueryErrorState
                        v-if="notifications.isError.value"
                        :message="$t('notifications.loadError')"
                        :retrying="notifications.isFetching.value"
                        @retry="notifications.refetch()"
                    />

                    <div
                        v-else-if="notifications.isPending.value"
                        class="space-y-3"
                        :aria-label="$t('common.loading')"
                        role="status"
                    >
                        <Skeleton v-for="n in 3" :key="n" class="h-20 w-full" />
                    </div>

                    <p
                        v-else-if="rows.length === 0"
                        class="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground"
                        data-testid="notification-empty"
                    >
                        {{ $t('notifications.empty') }}
                    </p>

                    <ul
                        v-else
                        class="space-y-3"
                        data-testid="notification-list"
                    >
                        <li
                            v-for="{ notification, title, body, action, date } in rows"
                            :key="notification.id"
                            class="flex gap-3 rounded-xl border border-border p-3"
                            :class="
                                notification.read_at === null
                                    ? ''
                                    : 'opacity-60'
                            "
                            data-testid="notification-row"
                        >
                            <span class="sr-only">
                                {{
                                    notification.read_at === null
                                        ? $t('notifications.unreadStatus')
                                        : $t('notifications.readStatus')
                                }}
                            </span>
                            <Icon
                                name="notifications-outline"
                                class="mt-0.5 size-5 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1 space-y-1">
                                <div
                                    class="flex items-baseline justify-between gap-3"
                                >
                                    <p class="text-sm font-medium">
                                        {{ title }}
                                    </p>
                                    <span
                                        class="shrink-0 text-xs text-muted-foreground"
                                    >
                                        {{ date }}
                                    </span>
                                </div>
                                <p
                                    v-if="body"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ body }}
                                </p>
                                <Button
                                    v-if="action"
                                    variant="outline"
                                    size="sm"
                                    as-child
                                >
                                    <Link :href="action.url">
                                        {{ action.label }}
                                    </Link>
                                </Button>
                            </div>
                            <Button
                                v-if="notification.read_at === null"
                                variant="ghost"
                                size="icon-sm"
                                class="shrink-0 text-muted-foreground"
                                :aria-label="$t('notifications.markRead')"
                                data-testid="notification-mark-read"
                                @click="
                                    markRead.mutate(notification.id, {
                                        onError: reportFailure,
                                    })
                                "
                            >
                                <Icon
                                    name="check"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                            </Button>
                        </li>
                    </ul>
                </div>

                <div class="mt-auto px-4 pt-2 pb-4">
                    <Button
                        variant="outline"
                        class="w-full gap-2"
                        :disabled="
                            unreadCount === 0 || markAllRead.isPending.value
                        "
                        data-testid="notification-mark-all"
                        @click="
                            markAllRead.mutate(undefined, {
                                onSuccess: () =>
                                    toast.success(
                                        t('notifications.markAllReadDone'),
                                    ),
                                onError: reportFailure,
                            })
                        "
                    >
                        <Icon
                            name="check-circle"
                            class="size-4"
                            aria-hidden="true"
                        />
                        {{ $t('notifications.markAllRead') }}
                    </Button>
                </div>
            </SheetContent>
        </Sheet>
    </div>
</template>
