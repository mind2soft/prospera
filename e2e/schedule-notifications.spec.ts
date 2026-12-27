import { expect, type Page, test } from '@playwright/test';
import { t } from './i18n';
import { login, seed } from './support';

// The daily schedule-notification run (issue #162,
// docs/scheduled-transactions.md): the seed runs the real
// `schedules:notify` against a once schedule whose occurrence is two
// days out — the run claims the occurrence and announces the upcoming
// one in the notification center, with its gated heads-up email queued
// behind it. The suite runs in UTC, like the seed's calendar day.

test.beforeEach(() => seed('seed-schedule-notifications.php'));

// The seed's occurrence: two calendar days from today (PHP and JS agree
// in UTC, the suite's timezone).
const occurrence = new Date();

occurrence.setDate(occurrence.getDate() + 2);

const occurrenceDate = occurrence.toLocaleDateString('en', {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
});

async function openCenter(page: Page) {
    const bell = page.getByTestId('notification-bell');

    await bell.click();

    return page.getByRole('dialog', { name: t('notifications.title') });
}

test('the run announces the upcoming occurrence in the center', async ({
    page,
}) => {
    await login(page);

    // The run's single announcement: the unread badge counts it.
    const bell = page.getByTestId('notification-bell');

    await expect(bell).toBeVisible();
    await expect(bell).toHaveAttribute(
        'aria-label',
        t('notifications.bellWithUnread', { count: 1 }),
    );
    await expect(page.getByTestId('notification-badge')).toHaveText('1');

    const center = await openCenter(page);
    const rows = center.getByTestId('notification-row');

    await expect(rows).toHaveCount(1);
    await expect(rows.nth(0)).toContainText(
        t('notifications.schedules.upcoming.title'),
    );
    await expect(rows.nth(0)).toContainText(
        t('notifications.schedules.upcoming.body', {
            envelope: 'Rent',
            date: occurrenceDate,
        }),
    );
    // The action links to the Envelopes page — the schedule's home.
    await expect(
        rows.nth(0).getByRole('link', {
            name: t('notifications.schedules.upcoming.action'),
        }),
    ).toHaveAttribute('href', '/envelopes');

    // Marking it read clears the badge: the announcement is done.
    await rows.nth(0).getByTestId('notification-mark-read').click();

    await expect(page.getByTestId('notification-badge')).toHaveCount(0);
    await expect(bell).toHaveAttribute('aria-label', t('notifications.bell'));
});
