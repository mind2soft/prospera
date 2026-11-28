import AxeBuilder from '@axe-core/playwright';
import { expect, type Page, test } from '@playwright/test';
import { login, seed } from './support';

test.beforeAll(() => {
    seed('seed-ledger.php');
});

test.beforeEach(async ({ page }) => {
    await page.clock.setFixedTime(new Date(2026, 9, 23, 12));
});

/** Shows October 2026, the seeded month with transactions. */
async function showSeededMonth(page: Page): Promise<void> {
    await expect(
        page.getByRole('group', { name: 'Displayed month' }),
    ).toContainText('October 2026');
    await expect(page.locator('tbody tr')).toHaveCount(3);
}

test('the date picker and month controls stay visible on narrow and wide layouts', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await login(page);
    await page.goto('/ledger');

    const month = page.getByRole('group', { name: 'Displayed month' });
    await expect(month).toBeVisible();
    await expect(page.getByLabel('Event date')).toBeVisible();

    await page.setViewportSize({ width: 1440, height: 900 });
    await expect(month).toBeVisible();
    await expect(page.getByLabel('Event date')).toBeVisible();
});

test('the native date picker follows the app theme over the system theme', async ({
    page,
}) => {
    await login(page);
    const date = page.getByLabel('Event date');

    for (const [theme, system] of [
        ['Dark', 'light'],
        ['Light', 'dark'],
    ] as const) {
        await page.emulateMedia({ colorScheme: system });
        await page.goto('/settings/appearance');
        const option = page.getByRole('radio', { name: theme, exact: true });
        await option.click();
        await expect(option).toBeChecked();

        await page.goto('/ledger');
        await expect(date).toHaveCSS('color-scheme', theme.toLowerCase());
    }
});

test('envelope names in the transaction table meet contrast', async ({
    page,
}) => {
    await login(page);
    await page.goto('/ledger');
    await showSeededMonth(page);

    const results = await new AxeBuilder({ page })
        .include('table')
        .withRules(['color-contrast'])
        .analyze();
    expect(results.violations).toEqual([]);
});

test('ledger form controls have accessible names', async ({ page }) => {
    await login(page);
    await page.goto('/ledger');
    await expect(
        page.getByRole('combobox', { name: 'Select ledger' }),
    ).toBeVisible();
    await expect(
        page.getByRole('combobox', { name: 'Envelope' }),
    ).toBeVisible();

    const results = await new AxeBuilder({ page })
        .withRules(['label', 'button-name', 'select-name'])
        .analyze();
    expect(results.violations.map((v) => v.id)).toEqual([]);
});

test('row checkboxes work from the keyboard and announce the selection', async ({
    page,
}) => {
    await login(page);
    await page.goto('/ledger');
    const checkbox = page.getByRole('checkbox', {
        name: /^Select transaction: Food, Oct 15/,
    });
    await checkbox.focus();
    await page.keyboard.press('Space');
    await expect(checkbox).toBeFocused();
    await expect(checkbox).toBeChecked();
    await expect(
        page.getByRole('status').filter({ hasText: '1 transaction selected' }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: 'Go to update form' })
        .press('Enter');
    await expect(
        page.getByRole('heading', { name: 'Update selected transactions' }),
    ).toBeFocused();
    const results = await new AxeBuilder({ page })
        .withRules([
            'label',
            'button-name',
            'select-name',
            'aria-toggle-field-name',
        ])
        .analyze();
    expect(results.violations.map((v) => v.id)).toEqual([]);
});

test('month navigation works from the keyboard without changing the entry date', async ({
    page,
}) => {
    await login(page);
    await page.goto('/ledger');
    await showSeededMonth(page);

    const month = page.getByRole('group', { name: 'Displayed month' });
    const date = page.getByLabel('Event date');
    await month.getByRole('button', { name: 'Next month' }).press('Enter');
    await expect(month).toContainText('November 2026');
    await expect(date).toHaveValue('2026-10-23');
    await month.getByRole('button', { name: 'Previous month' }).press('Space');
    await expect(month).toContainText('October 2026');
    await expect(date).toHaveValue('2026-10-23');
});

test('the ledger reflows at 320 px; the table scrolls in a labelled region', async ({
    page,
}) => {
    await page.setViewportSize({ width: 320, height: 800 });
    await login(page);
    await page.goto('/ledger');
    const region = page.getByRole('region', { name: 'Transactions' });
    await expect(region).toBeVisible();

    // Nothing but the table region scrolls horizontally.
    const overflowing = await page.evaluate(() =>
        [...document.querySelectorAll<HTMLElement>('body *')]
            .filter(
                (el) =>
                    el.scrollWidth > el.clientWidth + 1 &&
                    ['auto', 'scroll'].includes(getComputedStyle(el).overflowX),
            )
            .map((el) => el.getAttribute('aria-label') ?? el.className),
    );
    expect(overflowing).toEqual(['Transactions']);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);

    // The region is keyboard-scrollable to reach the trailing columns.
    await region.focus();
    await expect(region).toBeFocused();
    await page.keyboard.press('End');
    await page.keyboard.press('ArrowRight');
    await expect
        .poll(() => region.evaluate((el) => el.scrollLeft))
        .toBeGreaterThan(0);
});

test('ledger actions say what they act on', async ({ page }) => {
    await login(page);
    await page.goto('/ledger');
    await page.getByRole('button', { name: 'Ledger actions' }).click();
    await expect(
        page.getByRole('menuitem', { name: 'Close ledger', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('menuitem', { name: 'Delete ledger', exact: true }),
    ).toBeVisible();
});

test('who recorded a transaction is reachable from the keyboard', async ({
    page,
}) => {
    await login(page);
    await page.goto('/ledger');
    await showSeededMonth(page);
    const recorder = page
        .getByRole('button', { name: /^Playwright Tester, recorded / })
        .first();
    await recorder.focus();
    await expect(page.getByRole('tooltip')).toContainText('Playwright Tester');
});

test('the entry form shows the currency, labels the date and explains the disabled add', async ({
    page,
}) => {
    await login(page);
    await page.goto('/ledger');

    await expect(
        page.getByRole('spinbutton', { name: 'Amount (CAD)' }),
    ).toBeVisible();
    const date = page.getByTestId('event-date');
    await expect(date).toHaveAccessibleName('Event date');
    await expect(date).toHaveAccessibleDescription('');

    await date.fill('2027-01-01');
    await expect(date).toHaveAttribute('aria-invalid', 'true');
    await expect(date).toHaveAccessibleDescription(
        'Choose a date within this ledger’s period.',
    );
    await date.fill('2026-10-23');
    await expect(date).toHaveAttribute('aria-invalid', 'false');

    const add = page.getByRole('button', { name: 'Add' });
    await expect(add).toBeDisabled();
    await expect(add).toHaveAccessibleDescription(/Choose an envelope/);

    await page.getByRole('combobox', { name: 'Envelope' }).click();
    await page.getByRole('option', { name: /Food/ }).click();
    await page.getByRole('spinbutton', { name: 'Amount (CAD)' }).fill('12');
    await expect(add).toBeEnabled();
    await expect(
        page.getByText(
            /Choose an envelope, enter a positive amount and select/,
        ),
    ).toHaveCount(0);
});
