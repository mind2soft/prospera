import { expect, type Page, test } from '@playwright/test';
import { login, seed } from './support';

const batchPath = '**/data/ledgers/*/transactions/batch';
const reportPath = '**/data/ledgers/*/transactions?*';

function holdRequest() {
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    return { held, release };
}

class LedgerEditor {
    constructor(readonly page: Page) {}

    row(name: string) {
        return this.page.getByRole('row').filter({ hasText: name });
    }
    selection(name: RegExp) {
        return this.page.getByRole('checkbox', { name });
    }
    get envelope() {
        return this.page.getByRole('combobox', { name: 'Envelope' });
    }
    get amount() {
        return this.page.getByRole('spinbutton', { name: 'Amount (CAD)' });
    }
    get note() {
        return this.page.getByRole('textbox', { name: /^Note/ });
    }
    get date() {
        return this.page.getByLabel('Event date');
    }
    get month() {
        return this.page.getByRole('group', { name: 'Displayed month' });
    }
    get update() {
        return this.page.getByRole('button', { name: 'Update', exact: true });
    }
    get add() {
        return this.page.getByRole('button', { name: 'Add', exact: true });
    }
    get selected() {
        return this.page.getByRole('checkbox', {
            name: /^Select transaction:/,
            checked: true,
        });
    }

    async chooseEnvelope(name: RegExp) {
        await this.envelope.click();
        await this.page.getByRole('option', { name }).click();
    }
}

const food = /^Select transaction: Food, Oct 15/;
const salary = /^Select transaction: Paychecks, Oct 1/;
const mortgage = /^Select transaction: Mortgage, Oct 20/;

test.beforeEach(async ({ page }) => {
    seed('seed-ledger-notes.php');
    await page.clock.setFixedTime(new Date(2026, 9, 23, 12));
    await login(page);
    await page.goto('/ledger');
});

test('prefills common values, resets the draft on selection changes and persists sparse edits', async ({
    page,
}) => {
    const editor = new LedgerEditor(page);
    await editor.selection(food).check();
    await expect(editor.envelope).toContainText('Food');
    await expect(editor.amount).toHaveValue('120');
    await expect(editor.date).toHaveValue('2026-10-15');
    await expect(editor.note).toHaveValue('Weekly groceries at the market');
    await editor.amount.fill('55');
    await editor.selection(salary).check();
    await expect(editor.envelope).toContainText('Mixed values');
    await expect(editor.amount).toHaveValue('');
    await expect(editor.date).toHaveValue('');
    await expect(editor.note).toHaveValue('');
    await expect(editor.update).toBeDisabled();

    await editor.chooseEnvelope(/Mortgage/);
    const request = page.waitForRequest(
        (req) =>
            req.method() === 'PATCH' &&
            req.url().endsWith('/transactions/batch'),
    );
    await editor.update.click();
    expect((await request).postDataJSON()).toEqual({
        transaction_ids: [expect.any(Number), expect.any(Number)],
        envelope_id: expect.any(Number),
    });
    await expect(editor.add).toBeVisible();
    await expect(editor.selected).toHaveCount(0);
    await expect(page.getByText('2 transactions updated.')).toBeVisible();
    const changedFood = editor.row('Oct 15');
    const changedSalary = editor
        .row('Oct 1')
        .filter({ hasText: '($1,800.00)' });
    await expect(changedFood).toContainText('Mortgage');
    await expect(
        changedFood.getByTestId('transaction-note-trigger'),
    ).toHaveAccessibleDescription('Weekly groceries at the market');
    await expect(
        changedFood.getByTestId('transaction-amount-cell'),
    ).toContainText('($120.00)');
    await expect(changedSalary).toContainText('Mortgage');
    await expect(changedFood.getByTestId('transaction-remaining')).toHaveText(
        '($1,870.00)',
    );

    await changedFood.getByRole('checkbox').check();
    await changedSalary.getByRole('checkbox').check();
    await expect(editor.envelope).toContainText('Mortgage');
    await editor.date.fill('2027-01-01');
    await expect(editor.update).toBeDisabled();
    await editor.date.fill('2026-11-05');
    await editor.amount.fill('24.50');
    await expect(editor.month).toContainText('October 2026');
    await expect(editor.selected).toHaveCount(2);
    const move = page.waitForRequest(
        (req) =>
            req.method() === 'PATCH' &&
            req.url().endsWith('/transactions/batch'),
    );
    await editor.update.click();
    expect((await move).postDataJSON()).toEqual({
        transaction_ids: [expect.any(Number), expect.any(Number)],
        amount: 24.5,
        event_at: '2026-11-05',
    });
    await expect(editor.selected).toHaveCount(0);
    await expect(changedFood).toHaveCount(0);
    await expect(editor.month).toContainText('October 2026');
    await editor.month.getByRole('button', { name: 'Next month' }).click();
    const moved = editor.row('Nov 5');
    await expect(moved.getByTestId('transaction-amount-cell')).toHaveText([
        /\(\$24\.50\)/,
        /\(\$24\.50\)/,
    ]);
    await moved.getByRole('checkbox').first().check(); // two rows share the new date
    await editor.month.getByRole('button', { name: 'Previous month' }).click();
    await expect(editor.add).toBeVisible();
    await expect(editor.selected).toHaveCount(0);
    await expect(editor.date).toHaveValue('2026-10-23');
});

test('clears the selection before the batch returns and identifies a stale row after partial success', async ({
    page,
}) => {
    const editor = new LedgerEditor(page);
    const { held, release } = holdRequest();
    await page.route(batchPath, async (route) => {
        await held;
        const request = route.request();
        const { transaction_ids: ids } = request.postDataJSON();
        const staleRowId = ids[1]; // Mortgage follows Food in the October report.
        const deleteUrl = new URL(
            `/data/transactions/${staleRowId}`,
            request.url(),
        );
        const headers = await request.allHeaders();
        const deleted = await page.request.delete(deleteUrl.href, {
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': headers['x-csrf-token'],
                'X-Prospera-Finance-Version':
                    headers['x-prospera-finance-version'],
                'X-Prospera-Currency-Revision':
                    headers['x-prospera-currency-revision'],
            },
        });
        expect(deleted.ok()).toBe(true);
        await route.continue();
    });

    await editor.selection(food).check();
    await editor.selection(mortgage).check();
    await editor.amount.fill('50');
    try {
        await editor.update.click();
        await expect(editor.add).toBeDisabled();
        await expect(editor.selected).toHaveCount(0);
        await expect(
            page.getByText('Updating selected transactions…'),
        ).toBeVisible();
        await editor.month.getByRole('button', { name: 'Next month' }).click();
        await expect(editor.month).toContainText('November 2026');
    } finally {
        release();
    }

    await expect(
        page.getByRole('status').filter({ hasText: '1 transaction updated.' }),
    ).toContainText('1 transaction could not be updated.');
    await expect(
        page.getByText('No longer available in this ledger.'),
    ).toHaveCount(0);
    await page.getByRole('button', { name: 'View update details' }).click();
    await expect(editor.month).toContainText('October 2026');
    await expect(
        page
            .getByRole('listitem')
            .filter({ hasText: 'Mortgage, Oct 20, 2026' }),
    ).toContainText('No longer available in this ledger.');
    await expect(
        editor.row('Food').getByTestId('transaction-amount-cell'),
    ).toContainText('($50.00)');
    await expect(
        editor.row('Food').getByTestId('transaction-remaining'),
    ).toHaveText('$750.00');
    await expect(editor.row('Mortgage')).toHaveCount(0);
});

test('reloads a destination month whose initial request started before a move committed', async ({
    page,
}) => {
    const editor = new LedgerEditor(page);
    const batch = holdRequest();
    const oldReport = holdRequest();
    const snapshotRead = holdRequest();
    await page.route(batchPath, async (route) => {
        await batch.held;
        await route.continue();
    });
    await page.route(
        /\/data\/ledgers\/\d+\/transactions\?.*\bfrom_date=2026-11-01\b/,
        async (route) => {
            const snapshot = await route.fetch();
            snapshotRead.release();
            await oldReport.held;
            await route.fulfill({ response: snapshot });
        },
        { times: 1 },
    );

    await editor.selection(food).check();
    await editor.date.fill('2026-11-05');
    try {
        await editor.update.click();
        await editor.month.getByRole('button', { name: 'Next month' }).click();
        await snapshotRead.held;
        batch.release();
        await expect(
            editor.row('Nov 5').getByTestId('transaction-amount-cell'),
        ).toContainText('($120.00)');
        await expect(
            page.getByText('1 transaction updated.', { exact: true }),
        ).toBeVisible();
    } finally {
        batch.release();
        oldReport.release();
    }
});

test('reports a failed refresh separately from a successful write and offers a retry', async ({
    page,
}) => {
    const editor = new LedgerEditor(page);
    await editor.selection(food).check();
    let failRefresh = true;
    await page.route(reportPath, (route) =>
        failRefresh
            ? route.fulfill({
                  status: 500,
                  json: { message: 'Temporary failure.' },
              })
            : route.continue(),
    );
    await editor.amount.fill('45');
    await editor.update.click();

    await expect(
        page.getByText('1 transaction updated.', { exact: true }),
    ).toBeVisible();
    const table = page.getByRole('region', { name: 'Transactions' });
    await expect(table.getByRole('alert')).toContainText(
        'Transactions could not be refreshed.',
    );
    await expect(editor.row('Food')).toHaveCount(0);
    failRefresh = false;
    await table.getByRole('button', { name: 'Retry' }).click();
    await expect(
        editor.row('Food').getByTestId('transaction-amount-cell'),
    ).toContainText('($45.00)');
    await expect(table.getByRole('alert')).toHaveCount(0);
});

test('a stored zero and unavailable replacement envelope do not block a note-only edit', async ({
    page,
}) => {
    const editor = new LedgerEditor(page);
    // Model the UI inputs for a rounded-to-zero row on a view-only envelope.
    await page.route('**/data/envelopes', (route) =>
        route.fulfill({ json: { envelopes: [] } }),
    );
    await page.route(reportPath, async (route) => {
        const response = await route.fetch();
        const data = await response.json();
        for (const row of data.transactions) {
            if (row.name === 'Food') row.amount = 0;
        }
        await route.fulfill({ response, json: data });
    });
    await page.reload();

    await editor.selection(food).check();
    await expect(editor.envelope).toBeDisabled();
    await expect(editor.envelope).toContainText('Food');
    const goToForm = page.getByRole('button', { name: 'Go to update form' });
    await goToForm.press('Enter');
    await expect(
        page.getByRole('heading', { name: 'Update selected transactions' }),
    ).toBeFocused();
    await expect(editor.amount).toHaveValue('0');
    await editor.note.fill('Rounded amount, note only');
    const patch = page.waitForRequest(
        (req) =>
            req.method() === 'PATCH' &&
            req.url().endsWith('/transactions/batch'),
    );
    await editor.update.click();
    await expect(
        page.getByRole('status').filter({
            hasText: /Updating selected transactions|1 transaction updated/,
        }),
    ).toBeFocused();
    expect((await patch).postDataJSON()).toEqual({
        transaction_ids: [expect.any(Number)],
        note: 'Rounded amount, note only',
    });
    await expect(
        editor.row('Food').getByTestId('transaction-note-trigger'),
    ).toHaveAccessibleDescription('Rounded amount, note only');
});

test('shows request errors without claiming that rows were changed', async ({
    page,
}) => {
    const editor = new LedgerEditor(page);
    await page.route(batchPath, (route) =>
        route.fulfill({
            status: 422,
            json: { message: 'This ledger is closed.' },
        }),
    );
    await editor.selection(food).check();
    await editor.note.fill('New note');
    await editor.update.click();
    await expect(editor.selected).toHaveCount(0);
    await expect(editor.add).toBeVisible();
    await expect(page.getByText('Could not confirm the update.')).toBeVisible();
    await expect(page.getByText('This ledger is closed.')).toBeVisible();
    await expect(page.getByText(/transaction(s)? updated\./)).toHaveCount(0);
    await expect(
        editor.row('Food').getByTestId('transaction-note-trigger'),
    ).toHaveAccessibleDescription('Weekly groceries at the market');
});
