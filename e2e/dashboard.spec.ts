import { expect, type Page, test } from '@playwright/test';
import { seed, login as signIn } from './support';

const batch = /\/api\/dashboard\/\d+\/data\?/;
const layout = /\/api\/dashboard\/\d+\/layout$/;
const titles = [
    'Income',
    'Expenses',
    'Net cash flow',
    'Income and expenses over time',
    'Spending breakdown',
];
test.use({ timezoneId: 'UTC' });

async function login(page: Page) {
    await signIn(page);
    if (new URL(page.url()).pathname !== '/dashboard')
        await page.goto('/dashboard');
}

class Dashboard {
    constructor(readonly page: Page) {}

    card(name: string) {
        return this.page.getByRole('article', { name, exact: true });
    }
    range(name: string) {
        return this.page.getByRole('button', {
            name: new RegExp(` · ${name}$`),
        });
    }
    get add() {
        return this.page.getByRole('button', {
            name: 'Add widget',
            exact: true,
        });
    }
    get dialog() {
        return this.page.getByRole('dialog');
    }
    get cards() {
        return this.page.locator('[data-widget-card]');
    }

    async actions(name: string, item: string) {
        await this.card(name)
            .getByRole('button', { name: 'Widget actions' })
            .click();
        await this.page.getByRole('menuitem', { name: item }).click();
    }

    async configure(type: string) {
        await this.add.click();
        await this.dialog
            .getByRole('button', { name: new RegExp(`^${type}`) })
            .click();
    }
}

test('starter widgets share a batched range that persists across reloads', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    const requests: URL[] = [];
    page.on('request', (request) => {
        if (batch.test(request.url())) requests.push(new URL(request.url()));
    });
    await login(page);
    const dashboard = new Dashboard(page);
    for (const title of titles)
        await expect(dashboard.card(title)).toBeVisible();
    await expect(dashboard.range('Past 30 days')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expect(dashboard.card('Expenses')).toContainText('$1,895.00');
    await expect(dashboard.card('Net cash flow')).toContainText('$105.00');
    await expect(dashboard.card('Spending breakdown')).not.toContainText(
        'Published allocation',
    );

    await dashboard.range('Today').click();
    await expect(dashboard.range('Today')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expect(dashboard.card('Income')).toContainText('$2,000.00');
    await expect(dashboard.card('Expenses')).toContainText('$145.00');
    await expect(dashboard.card('Net cash flow')).toContainText('$1,855.00');
    const chart = dashboard.card('Income and expenses over time');
    await chart.getByText('Show exact values').press('Enter');
    await expect(chart.getByRole('cell', { name: '-$145.00' })).toBeVisible();
    expect(requests.map((url) => url.searchParams.get('period'))).toEqual([
        '1m',
        '1d',
    ]);

    await page.reload();
    await expect(dashboard.range('Today')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expect(dashboard.card('Expenses')).toContainText('$145.00');
});

test('guided configuration groups envelopes, keeps budgets optional and treats names as text', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    await login(page);
    const dashboard = new Dashboard(page);
    await dashboard.configure('Spending breakdown');
    await dashboard.dialog
        .getByRole('button', { name: 'Add envelope group' })
        .click();
    const group = dashboard.dialog.getByRole('group', { name: 'Group 1' });
    const markup = '<img src=example> Home';
    await group.getByLabel('Group name').fill(markup);
    await group.getByRole('checkbox', { name: /^Food/ }).click();
    await group.getByRole('checkbox', { name: /^Mortgage/ }).click();
    await expect(
        dashboard.dialog.getByRole('checkbox', { name: /^Food/ }).first(),
    ).toBeDisabled();
    await dashboard.dialog
        .getByRole('checkbox', { name: /Show published budget/ })
        .click();
    await dashboard.dialog.getByLabel('Title (optional)').fill('Home costs');
    await dashboard.dialog.getByLabel('Chart style').selectOption('donut');
    await dashboard.dialog.getByRole('button', { name: 'Add widget' }).click();

    const custom = dashboard.card('Home costs');
    await expect(custom.getByText(markup, { exact: true })).toBeVisible();
    await expect(custom.locator('img')).toHaveCount(0);
    await expect(custom.getByText('$1,870.00')).toBeVisible();
    await expect(custom.getByText('$2,100.00')).toBeVisible();
    await expect(dashboard.card('Spending breakdown')).not.toContainText(
        'Published allocation',
    );
    await dashboard.actions('Home costs', 'Edit widget');
    await dashboard.dialog.getByLabel('Title (optional)').fill('');
    await dashboard.dialog
        .getByRole('button', { name: 'Save changes' })
        .click();
    await expect(dashboard.card('Spending breakdown')).toHaveCount(2);
});

test('keyboard, menu and drag reorder persist even on narrow screens with reduced motion', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await login(page);
    const dashboard = new Dashboard(page);
    const income = dashboard.card('Income');
    const handle = income.getByRole('button', { name: 'Reorder Income' });
    await handle.press('ArrowDown');
    await expect(
        page.getByRole('status').filter({ hasText: 'to 2 of 5' }),
    ).toBeVisible();
    await expect(handle).toBeFocused();
    await expect(dashboard.cards.nth(1)).toContainText('$2,000.00');
    await dashboard.actions('Income', 'Move earlier');
    await expect(dashboard.cards.first()).toContainText('$2,000.00');
    // The app-wide reduced-motion rule leaves at most a 0.01ms transition.
    expect(
        await dashboard.cards
            .first()
            .evaluate((card) =>
                Number.parseFloat(getComputedStyle(card).transitionDuration),
            ),
    ).toBeLessThan(0.001);
    await handle.dragTo(dashboard.card('Net cash flow'));
    await expect(dashboard.cards.nth(2)).toContainText('$2,000.00');
    await page.reload();
    await expect(dashboard.cards.nth(2)).toContainText('$2,000.00');
    expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(390);
});

test('a stale save loads the winning layout and an explicitly empty profile stays empty', async ({
    page,
}) => {
    seed('seed-dashboard-profiles.php');
    await login(page);
    const dashboard = new Dashboard(page);
    await expect(dashboard.card('Home spending')).toContainText(
        'choose the envelopes',
    );
    await expect(dashboard.range('Past 30 days')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await page.locator('[data-test="sidebar-menu-button"]').click();
    await page.getByRole('menuitem', { name: 'Profiles' }).click();
    await page
        .getByRole('menu', { name: 'Profiles' })
        .getByRole('menuitemradio', { name: /Family/ })
        .click();
    await expect(dashboard.card('Family spending')).toContainText('$64.26');
    await expect(dashboard.card('Home spending')).toHaveCount(0);
    await expect(dashboard.range('Past 6 months')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await dashboard.actions('Family trend', 'Remove widget');
    await dashboard.dialog
        .getByRole('button', { name: 'Remove widget' })
        .click();
    await expect(dashboard.card('Family trend')).toHaveCount(0);

    // Simulate another tab winning a revision before our calendar save.
    await page.route(layout, async (route) => {
        if (route.request().method() !== 'PUT') return route.fallback();
        const body = route.request().postDataJSON();
        const winner = await route.fetch({
            postData: { ...body, period: '3m', widgets: [] },
        });
        expect(winner.ok()).toBe(true);
        await route.fulfill({ status: 409, json: { message: 'Conflict' } });
    });
    await dashboard.range('Today').click();
    await expect(page.getByRole('alert')).toContainText('changed elsewhere');
    await expect(dashboard.range('Past 3 months')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expect(
        page.getByRole('heading', { name: 'Make it yours' }),
    ).toBeVisible();
    await page.reload();
    await expect(
        page.getByRole('heading', { name: 'Make it yours' }),
    ).toBeVisible();
    await expect(dashboard.cards).toHaveCount(0);
});

test.describe('French compact dashboard', () => {
    test.use({
        locale: 'fr-CA',
        colorScheme: 'dark',
        viewport: { width: 320, height: 800 },
    });

    test('localized amounts and a narrow catalog do not overflow', async ({
        page,
    }, testInfo) => {
        seed('seed-dashboard.php');
        await login(page);
        await expect(
            page.getByRole('heading', { name: 'Tableau de bord', level: 1 }),
        ).toBeVisible();
        await expect(
            page.getByRole('article', { name: 'Dépenses', exact: true }),
        ).toContainText('1 895,00 $');
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth),
        ).toBeLessThanOrEqual(320);
        await page.screenshot({
            path: testInfo.outputPath('overview-fr-compact.png'),
            fullPage: true,
        });
        await page.getByRole('button', { name: 'Ajouter un widget' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await page
            .getByRole('button', { name: /^Indicateur sommaire/ })
            .click();
        await expect(
            page.getByRole('combobox', { name: 'Indicateur', exact: true }),
        ).toBeVisible();
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth),
        ).toBeLessThanOrEqual(320);
    });
});

test('a rejoined profile replaces the old layout even when the new revision is lower', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    await login(page);
    const dashboard = new Dashboard(page);
    await dashboard.range('Past 7 days').click();
    await expect(dashboard.range('Past 7 days')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await dashboard.actions('Spending breakdown', 'Edit widget');
    await dashboard.dialog
        .getByLabel('Title (optional)')
        .fill('Old membership draft');
    await page.route(layout, async (route) => {
        const response = await route.fetch();
        const old = await response.json();
        expect(old.revision).toBeGreaterThan(1);
        await route.fulfill({
            response,
            json: {
                layout_id: old.layout_id + 1,
                revision: 1,
                period: '1m',
                widgets: [],
            },
        });
    });
    await page.route(batch, (route) =>
        route.fulfill({ status: 409, json: { message: 'Layout changed.' } }),
    );
    await page.evaluate(() =>
        window.dispatchEvent(new Event('visibilitychange')),
    );
    await expect(dashboard.dialog).toHaveCount(0);
    await expect(dashboard.range('Past 30 days')).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expect(
        page.getByRole('heading', { name: 'Make it yours' }),
    ).toBeVisible();
    await expect(page.getByText('Old membership draft')).toHaveCount(0);
});
