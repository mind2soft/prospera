import { execSync } from 'node:child_process';
import { expect, type Page, test } from '@playwright/test';

const LOGIN = {
    email: 'playwright@example.com',
    password: 'Password!234',
};

async function login(page: Page): Promise<void> {
    // Reset Fortify's login rate limiter (5/min per email+IP).
    execSync('php artisan cache:clear --env=e2e', { cwd: '.' });
    await page.goto('/login');
    await page
        .getByRole('textbox', { name: 'Email address' })
        .fill(LOGIN.email);
    await page.getByRole('textbox', { name: 'Password' }).fill(LOGIN.password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL((url) => !url.pathname.endsWith('/login'));
}

test.beforeAll(() => {
    execSync('npm run e2e:seed -- seed-masked.php', { cwd: '.' });
});

/**
 * Use the fixture's month as the current local month in the browser.
 */
async function openLedgerAtOctober(page: Page): Promise<void> {
    await login(page);
    await page.clock.setFixedTime(new Date(2026, 9, 23, 12));
    await page.goto('/ledger');
}

test('transactions on non-permitted envelopes render masked amounts', async ({
    page,
}) => {
    await openLedgerAtOctober(page);

    const row = page.locator('tbody tr').filter({ hasText: 'Secret savings' });
    await expect(row).toHaveCount(1);

    // The envelope metadata (name, colour chip) is visible…
    await expect(row).toContainText('Secret savings');

    // …but the amount and remaining allocated are masked with an em dash.
    const amount = row.getByTestId('transaction-amount-cell');
    // Amount: a dash, announced as hidden (never as a value).
    await expect(amount.locator('[aria-hidden="true"]')).toHaveText('—');
    await expect(amount).toHaveText('—Amount hidden');
    await expect(row.getByTestId('transaction-remaining')).toHaveText('—');
    await expect(row.getByRole('checkbox')).toHaveCount(0);

    // The raw amount never leaks into the row.
    const rowText = await row.textContent();
    expect(rowText).not.toContain('4,321');
    expect(rowText).not.toContain('4321');
});

test('permitted transactions still show their amounts', async ({ page }) => {
    await openLedgerAtOctober(page);

    // Control: the partner's transaction on Food (contributor there) is
    // visible with its amount and computed remaining.
    const row = page.locator('tbody tr').filter({ hasText: 'Food' });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('transaction-amount-cell')).toHaveText(
        '($250.00)',
    );
    await expect(row.getByTestId('transaction-remaining')).toHaveText(
        '$550.00',
    );
    await expect(
        row.getByRole('checkbox', { name: /^Select transaction: Food/ }),
    ).toBeVisible();
});
