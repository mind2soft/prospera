import { api } from '@/lib/api';
import * as center from '@/routes/data/notifications';
import { update } from '@/routes/notifications';

/**
 * The user's email notification preferences — mirrors the storage shape of
 * `users.notification_settings` (see docs/notifications.md). The keys are
 * snake_case to match the JSON payload sent by the server.
 */
export type NotificationSettings = {
    master: boolean;
    payment_reminders: boolean;
    ledger_expired: boolean;
    contributor_transactions: boolean;
    envelope_limit_exceeded: boolean;
    profile_invite: boolean;
    announcements: boolean;
};

/**
 * One row of the notification center (`NotificationController::present`):
 * the producer's payload as stored, the read state, and the timestamps in
 * the API's ISO convention. `created_at` is always set (the column is not
 * nullable); `read_at` is null while the row is unread.
 */
export type NotificationRow = {
    id: string;
    data: NotificationData;
    read_at: string | null;
    created_at: string;
};

/**
 * The payload contract the notification center renders (docs/notifications.md
 * — Notification center): every text field is a vue-i18n message key the
 * producer ships a catalog entry for — never raw copy — and `params` holds
 * display values only (the `notifications.data` column is plaintext JSON,
 * so encrypted amounts and any other sensitive value must never ride along).
 * `action.url` is an app-internal path, validated by
 * `App\Notifications\Announcement`.
 */
export type NotificationData = {
    title: string;
    body?: string;
    params?: Record<string, string | number>;
    action?: { label: string; url: string };
};

export const notificationApi = {
    update: (
        settings: NotificationSettings,
    ): Promise<{ settings: NotificationSettings }> =>
        api(update(), { body: settings }),

    /** The latest notifications, newest first — the center's list. */
    list: (): Promise<{ notifications: NotificationRow[] }> =>
        api(center.index()),

    /** The unread badge count. */
    unreadCount: (): Promise<{ count: number }> => api(center.unreadCount()),

    markRead: (id: string): Promise<{ notification: NotificationRow }> =>
        api(center.read({ notification: id })),

    markAllRead: (): Promise<{ count: number }> => api(center.readAll()),
};
