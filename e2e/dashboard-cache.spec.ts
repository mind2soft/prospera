import { expect, type Page, test } from '@playwright/test';
import { seed, login as signIn } from './support';

test.use({ timezoneId: 'UTC' });
const batchRoute = /\/api\/dashboard\/\d+\/data\?/;
const layoutRoute = /\/api\/dashboard\/\d+\/layout$/;
const optionsRoute = /\/api\/envelopes$/;
async function login(page: Page) {
    await signIn(page);
    if (new URL(page.url()).pathname !== '/dashboard')
        await page.goto('/dashboard');
}
const snapshotCount = (page: Page) =>
    page.evaluate(async () => {
        const databases = await indexedDB.databases();
        if (
            !databases.some(
                ({ name, version }) =>
                    name === 'prospera-dashboard' && version === 2,
            )
        )
            return 0;
        return new Promise<number>((resolve, reject) => {
            const open = indexedDB.open('prospera-dashboard', 2);
            open.onerror = () => reject(open.error);
            open.onsuccess = () => {
                const db = open.result;
                const transaction = db.transaction('profiles');
                const count = transaction.objectStore('profiles').count();
                transaction.oncomplete = () => {
                    db.close();
                    resolve(count.result);
                };
                transaction.onabort = () => {
                    db.close();
                    reject(transaction.error);
                };
            };
        });
    });

test('cached aggregates render during refresh and disappear immediately when the batch is restricted', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    await login(page);
    const breakdown = page.getByRole('article', { name: 'Spending breakdown' });
    await expect(breakdown.getByText('$570.00')).toBeVisible();
    await expect.poll(() => snapshotCount(page)).toBe(1);
    const id = await breakdown.evaluate((element) =>
        element.closest('[data-widget-id]')?.getAttribute('data-widget-id'),
    );
    const gate = Promise.withResolvers<void>();
    await page.route(batchRoute, async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        if (!id) throw new Error('Expected a saved widget');
        body.widgets[id] = { status: 'restricted' };
        await gate.promise;
        await route.fulfill({ response, json: body });
    });
    try {
        await page.reload();
        await expect(breakdown.getByText('$570.00')).toBeVisible();
    } finally {
        gate.resolve();
    }
    const restricted = page.getByRole('article', { name: 'Restricted' });
    await expect(restricted).toBeVisible();
    await expect(restricted.getByRole('heading')).toHaveText('Restricted');
    await expect(
        restricted.locator('svg[viewBox="0 0 600 160"], bdi'),
    ).toHaveCount(0);
    await expect(breakdown).toHaveCount(0);
    await expect.poll(() => snapshotCount(page)).toBe(0);
});

test('the durable fence prevents an older request in another tab from reviving a purged snapshot', async ({
    page,
    context,
}) => {
    seed('seed-dashboard.php');
    await login(page);
    await expect.poll(() => snapshotCount(page)).toBe(1);
    const captured = Promise.withResolvers<void>();
    const release = Promise.withResolvers<void>();
    await page.route(batchRoute, async (route) => {
        const response = await route.fetch();
        captured.resolve();
        await release.promise;
        await route.fulfill({ response });
    });
    const other = await context.newPage();
    try {
        await page.reload();
        await captured.promise;
        await other.route(layoutRoute, async (route) => {
            const response = await route.fetch();
            const body = await response.json();
            body.widgets = body.widgets.map(
                ({
                    id,
                    column_width,
                }: {
                    id: string;
                    column_width: number;
                }) => ({ id, column_width, status: 'restricted' }),
            );
            await route.fulfill({ response, json: body });
        });
        await other.route(batchRoute, (route) => route.abort());
        await other.goto('/dashboard');
        await expect(
            other.getByRole('article', { name: 'Restricted' }),
        ).toHaveCount(5);
        await expect.poll(() => snapshotCount(other)).toBe(0);
        const fresh = page.waitForResponse(batchRoute);
        release.resolve();
        expect((await fresh).ok()).toBe(true);
        // A readonly transaction placed after the network response and render
        // observes the shared store, not the map in either Vue instance.
        await expect(
            page.getByRole('article', { name: 'Spending breakdown' }),
        ).toBeVisible();
        await expect.poll(() => snapshotCount(other)).toBe(0);
    } finally {
        release.resolve();
        await other.close();
    }
});

test('logging out purges dashboard snapshots', async ({ page }) => {
    seed('seed-dashboard.php');
    await login(page);
    await expect.poll(() => snapshotCount(page)).toBe(1);
    await page.locator('[data-test="sidebar-menu-button"]').click();
    await page.getByRole('menuitem', { name: 'Log out' }).click();
    await expect(
        page.getByRole('link', { name: 'Log in' }).first(),
    ).toBeVisible();
    await expect.poll(() => snapshotCount(page)).toBe(0);
});

test('a delayed layout cannot repopulate the editor of a restricted widget', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    const release = Promise.withResolvers<void>();
    const delayed = Promise.withResolvers<void>();
    let restrictedId: string;
    let refresh = false;
    await page.route(layoutRoute, async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        restrictedId = body.widgets[4].id;
        body.widgets[4].title = 'Private planning';
        if (refresh) {
            body.widgets[1].title = 'Expenses refreshed';
            delayed.resolve();
            await release.promise;
        }
        await route.fulfill({ response, json: body });
    });
    await page.route(batchRoute, async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        if (refresh) body.widgets[restrictedId] = { status: 'restricted' };
        await route.fulfill({ response, json: body });
    });
    await login(page);
    await expect(
        page.getByRole('article', { name: 'Private planning' }),
    ).toBeVisible();
    try {
        refresh = true;
        await page.evaluate(() =>
            window.dispatchEvent(new Event('visibilitychange')),
        );
        await delayed.promise;
        await expect(
            page.getByRole('article', { name: 'Restricted' }),
        ).toBeVisible();
    } finally {
        release.resolve();
    }
    await expect(
        page.getByRole('article', { name: 'Expenses refreshed' }),
    ).toBeVisible();
    await page
        .getByRole('article', { name: 'Restricted' })
        .getByRole('button', { name: 'Widget actions' })
        .click();
    await page.getByRole('menuitem', { name: 'Edit widget' }).click();
    const editor = page.getByRole('dialog');
    await expect(
        editor.getByText('Choose the question you want this widget to answer.'),
    ).toBeVisible();
    await expect(editor.getByLabel('Title (optional)')).toHaveCount(0);
    await expect(editor).not.toContainText('Private planning');
});

test('an identity rejection while the editor is open clears the dashboard and draft', async ({
    page,
}) => {
    seed('seed-dashboard.php');
    await login(page);
    const gate = Promise.withResolvers<void>();
    const requested = Promise.withResolvers<void>();
    await page.route(optionsRoute, async (route) => {
        expect(route.request().headers()['x-prospera-dashboard-user']).toMatch(
            /^\d+$/,
        );
        requested.resolve();
        await gate.promise;
        await route.fulfill({
            status: 401,
            json: { message: 'Unauthenticated.' },
        });
    });
    const widget = page.getByRole('article', { name: 'Spending breakdown' });
    try {
        await widget.getByRole('button', { name: 'Widget actions' }).click();
        await page.getByRole('menuitem', { name: 'Edit widget' }).click();
        await requested.promise;
        await expect(page.getByRole('dialog')).toBeVisible();
    } finally {
        gate.resolve();
    }
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(
        page.getByText(/Your dashboard could not be loaded/),
    ).toBeVisible();
    await expect(widget).toHaveCount(0);
    await expect.poll(() => snapshotCount(page)).toBe(0);
});

for (const failure of ['missing', 'blocked', 'quota'] as const) {
    test(`the dashboard works when IndexedDB is ${failure}`, async ({
        page,
    }) => {
        seed('seed-dashboard.php');
        await page.addInitScript((kind) => {
            if (kind === 'missing')
                Object.defineProperty(window, 'indexedDB', {
                    value: undefined,
                });
            if (kind === 'blocked') {
                indexedDB.open = () => {
                    const request = { onblocked: () => {} };
                    queueMicrotask(() => request.onblocked());
                    return request as unknown as IDBOpenDBRequest;
                };
            }
            if (kind === 'quota') {
                const put = IDBObjectStore.prototype.put;
                IDBObjectStore.prototype.put = function (...args) {
                    if (this.name === 'profiles')
                        throw new DOMException(
                            'Quota exceeded',
                            'QuotaExceededError',
                        );
                    return put.apply(this, args);
                };
            }
        }, failure);
        await login(page);
        await expect(
            page.getByRole('article', { name: 'Spending breakdown' }),
        ).toContainText('$570.00');
        if (failure === 'quota')
            await expect.poll(() => snapshotCount(page)).toBe(0);
        expect(
            await page.evaluate(() =>
                [localStorage, sessionStorage].some((store) =>
                    Object.keys(store).some((key) => /dashboard/i.test(key)),
                ),
            ),
        ).toBe(false);
    });
}
