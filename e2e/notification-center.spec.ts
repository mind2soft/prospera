import { expect, type Page, test } from '@playwright/test';
import { t } from './i18n';
import { login, seed } from './support';

// The notification center (issue #163, docs/notifications.md): the top-bar
// bell shows the unread badge, the sheet it opens lists the latest
// announcements, and rows mark read individually or in bulk. The seed gives
// the user one unread announcement (title + body + action) and one read one.

test.beforeEach(() => seed('seed-notification-center.php'));

function bell(page: Page) {
    return page.getByTestId('notification-bell');
}

async function openCenter(page: Page) {
    await bell(page).click();

    return page.getByRole('dialog', { name: t('notifications.title') });
}

test('the bell shows the unread badge and the center lists the announcements', async ({
    page,
}) => {
    await login(page);

    // One unread announcement; the seeded read row does not count.
    await expect(bell(page)).toBeVisible();
    await expect(bell(page)).toHaveAttribute(
        'aria-label',
        t('notifications.bellWithUnread', { count: 1 }),
    );
    await expect(page.getByTestId('notification-badge')).toHaveText('1');

    const center = await openCenter(page);
    const rows = center.getByTestId('notification-row');
    await expect(rows).toHaveCount(2);

    // Newest first: the unread announcement (title, body, action link),
    // then the read one (title only, dimmed).
    await expect(rows.nth(0)).toContainText(t('notifications.demo.title'));
    await expect(rows.nth(0)).toContainText(t('notifications.demo.body'));
    await expect(
        rows.nth(0).getByRole('link', {
            name: t('notifications.demo.actionLabel'),
        }),
    ).toBeVisible();
    await expect(rows.nth(1)).toContainText(t('notifications.demo.plainTitle'));

    // Only the unread row offers mark-as-read.
    await expect(
        rows.nth(0).getByTestId('notification-mark-read'),
    ).toBeVisible();
    await expect(rows.nth(1).getByTestId('notification-mark-read')).toHaveCount(
        0,
    );
});

test('marking the unread row read clears the badge and disables mark-all', async ({
    page,
}) => {
    await login(page);
    const center = await openCenter(page);

    await center
        .getByTestId('notification-row')
        .nth(0)
        .getByTestId('notification-mark-read')
        .click();

    // The badge count drops to zero — the bell goes back to its outline
    // state with the plain label.
    await expect(page.getByTestId('notification-badge')).toHaveCount(0);
    await expect(bell(page)).toHaveAttribute(
        'aria-label',
        t('notifications.bell'),
    );

    // Nothing unread: the bulk action is disabled.
    await expect(center.getByTestId('notification-mark-all')).toBeDisabled();
});

test('mark all as read clears every unread row', async ({ page }) => {
    await login(page);
    const center = await openCenter(page);

    await center.getByTestId('notification-mark-all').click();

    // The badge disappears and the bulk action disables itself.
    await expect(page.getByTestId('notification-badge')).toHaveCount(0);
    await expect(center.getByTestId('notification-mark-all')).toBeDisabled();

    // Both rows are read: no mark-as-read button remains.
    await expect(center.getByTestId('notification-mark-read')).toHaveCount(0);

    // The success toast confirms the bulk action.
    await expect(
        page.getByText(t('notifications.markAllReadDone')),
    ).toBeVisible();
});
