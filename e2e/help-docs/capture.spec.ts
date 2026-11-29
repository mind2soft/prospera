import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { expect, type Locator, type Page, test } from '@playwright/test';
import captures from './captures.json' with { type: 'json' };
import { cropHelpImage } from './crop.mjs';
import scenarios from './scenarios.json' with { type: 'json' };

const locales = ['en', 'fr'] as const;
type Locale = (typeof locales)[number];
const origin = 'http://localhost:8000';
const output = 'e2e/.out/help-docs';

async function messages(locale: Locale) {
    const catalogs = new Map<string, Record<string, unknown>>();
    for (const file of [
        'budget',
        'common',
        'envelopes',
        'ledger',
        'onboarding',
    ]) {
        const path = `resources/js/locales/${locale}/${file}.json`;
        catalogs.set(path, JSON.parse(await readFile(path, 'utf8')));
    }
    return (key: string): string => {
        const [file] = key.split('.');
        let node: unknown = catalogs.get(
            `resources/js/locales/${locale}/${file}.json`,
        );
        for (const part of key.split('.')) {
            node = (node as Record<string, unknown> | undefined)?.[part];
        }
        if (typeof node !== 'string')
            throw new Error(`Unknown message: ${locale}:${key}`);
        return node;
    };
}

const sha256 = (data: Buffer) =>
    createHash('sha256').update(data).digest('hex');

class CaptureSession {
    private scenario: string | null = null;

    constructor(
        readonly page: Page,
        readonly locale: Locale,
    ) {}

    async login(scenario: string) {
        const { page, locale } = this;
        await page.context().clearCookies();
        await page.goto('/login');
        await page
            .locator('input[name="email"]')
            .fill(`${locale}-${scenario}@${scenarios.domain}`);
        await page.locator('input[name="password"]').fill('Password!234');
        await page.locator('[data-test="login-button"]').click();
        await page.waitForURL(
            (url) => url.origin === origin && url.pathname !== '/login',
        );
        this.scenario = scenario;
    }

    async capture(key: string, ...anchors: Locator[]) {
        const definition = captures.find((entry) => entry.key === key);
        if (!definition) throw new Error(`Unknown capture: ${key}`);
        expect(this.scenario).toBe(definition.scenario);
        const { page, locale } = this;
        await expect(page).toHaveURL(`${origin}${definition.route}`);
        await expect(page.locator('html')).toHaveAttribute('lang', locale);
        await expect(page.locator('body')).not.toContainText(
            /@help-docs\.example\.test|Password!234/,
        );
        await expect(page.locator('body')).not.toContainText(
            /4[,.\s]?321[,.]87/,
        );
        await expect(page.locator('[data-sonner-toast]')).toHaveCount(0, {
            timeout: 12_000,
        });
        await page.evaluate(async () => {
            await document.fonts.ready;
            window.scrollTo(0, 0);
        });
        const boxes = await Promise.all(
            anchors.map(async (anchor) => {
                await expect(anchor).toBeVisible();
                const box = await anchor.boundingBox();
                if (!box) throw new Error(`No crop anchor for ${key}`);
                return box;
            }),
        );
        const viewport = page.viewportSize();
        if (!viewport) throw new Error('Capture requires a fixed viewport');
        const id = `${definition.id}.${locale}`;
        const image = await page.screenshot({
            fullPage: true,
            animations: 'disabled',
            caret: 'hide',
        });
        const padding = 12;
        const x = Math.max(
            0,
            Math.floor(Math.min(...boxes.map((box) => box.x))) - padding,
        );
        const y = Math.max(
            0,
            Math.floor(Math.min(...boxes.map((box) => box.y))) - padding,
        );
        const width =
            Math.min(
                image.readUInt32BE(16),
                Math.ceil(Math.max(...boxes.map((box) => box.x + box.width))) +
                    padding,
            ) - x;
        const height =
            Math.min(
                image.readUInt32BE(20),
                Math.ceil(Math.max(...boxes.map((box) => box.y + box.height))) +
                    padding,
            ) - y;
        const rect = { x, y, width, height };
        // Crop the exact PNG just captured (do not screenshot a second DOM state).
        const crop = cropHelpImage(image, rect);
        const sourceFile = `${id}.png`;
        const cropFile = `${id}.crop.png`;
        const manifest = {
            ...definition,
            id,
            locale,
            viewport,
            account: `${locale}-${definition.scenario}@${scenarios.domain}`,
            source: {
                file: sourceFile,
                sha256: sha256(image),
                width: image.readUInt32BE(16),
                height: image.readUInt32BE(20),
            },
            crop: {
                file: cropFile,
                sha256: sha256(crop),
                source: sourceFile,
                purpose: definition.step,
                rect,
            },
        };
        await mkdir(output, { recursive: true });
        await Promise.all([
            writeFile(`${output}/${sourceFile}`, image),
            writeFile(`${output}/${cropFile}`, crop),
            writeFile(`${output}/${id}.json`, JSON.stringify(manifest)),
        ]);
    }
}

test.beforeAll(() => {
    // Run twice to exercise fixture replacement (including ledger/assignment
    // cleanup). The suite uses a fresh browser context for each language.
    for (const file of ['seed-help-docs.php', 'seed-help-docs-check-scope.php'])
        execFileSync('bash', ['e2e/seed.sh', file], {
            stdio: 'inherit',
        });
});

for (const locale of locales) {
    test.describe(locale, () => {
        test.use({ locale: locale === 'fr' ? 'fr-CA' : 'en-CA' });

        test('capture all documentation scenarios', async ({ page }) => {
            const session = new CaptureSession(page, locale);
            const t = await messages(locale);
            const names = scenarios.names[locale];
            await page
                .context()
                .route('**/*', (route) =>
                    new URL(route.request().url()).origin === origin
                        ? route.continue()
                        : route.abort(),
                );
            await page.clock.setFixedTime(new Date(scenarios.clock));
            const go = async (scenario: string, path: string) => {
                await session.login(scenario);
                await page.goto(path);
            };
            const dialog = page.getByRole('dialog');
            const button = (key: string) =>
                page.getByRole('button', { name: t(key), exact: true });
            const row = (name: string) =>
                page.getByRole('row').filter({ hasText: name });
            const table = page
                .getByRole('region', {
                    name: t('ledger.table.label'),
                    exact: true,
                })
                .getByRole('table');
            const transactionsHeading = page.getByRole('heading', {
                name: t('ledger.table.label'),
                exact: true,
            });
            const setup = page.getByRole('region', {
                name: t('onboarding.journey.label'),
            });

            await go('empty-profile', '/envelopes');
            // The pending setup skeleton is two pixels shorter than the
            // loaded strip; don't measure a crop while it can still move.
            await expect(setup).toBeVisible();
            const emptyTitle = page.getByRole('heading', {
                name: t('envelopes.empty.title'),
            });
            await session.capture(
                'envelopeEmpty',
                emptyTitle.locator('..').locator('..'),
            );
            await button('envelopes.empty.create').click();
            await expect(
                dialog.getByRole('heading', {
                    name: t('envelopes.dialog.newTitle'),
                }),
            ).toBeVisible();
            await dialog
                .getByRole('textbox', {
                    name: t('common.fields.name'),
                    exact: true,
                })
                .fill(names.Paycheck);
            const revenue = dialog.getByRole('radio', {
                name: t('envelopes.form.revenue'),
                exact: true,
            });
            await revenue.click();
            await expect(revenue).toBeChecked();
            await session.capture('envelopeForm', dialog);

            await go('envelopes-no-ledger', '/ledger');
            // Opening in January gives the year-long defaults used in the
            // tutorial. No server clock or form state is patched.
            await page.clock.setFixedTime(new Date('2026-01-15T12:00:00Z'));
            await page.reload();
            await expect(setup).toBeVisible();
            await button('ledger.actions.createLedger').click();
            await expect(
                dialog.getByRole('heading', {
                    name: t('ledger.createDialog.title'),
                }),
            ).toBeVisible();
            const checkMonth = async (group: string, month: number) => {
                const label = new Intl.DateTimeFormat(locale, {
                    month: 'long',
                    timeZone: 'UTC',
                }).format(new Date(Date.UTC(2026, month - 1, 1)));
                const field = dialog.getByRole('group', { name: t(group) });
                await expect(
                    field.getByRole('combobox', {
                        name: t('ledger.createDialog.month'),
                    }),
                ).toContainText(label);
                await expect(
                    field.getByRole('combobox', {
                        name: t('ledger.createDialog.year'),
                    }),
                ).toContainText('2026');
            };
            await checkMonth('ledger.createDialog.startDate', 1);
            await checkMonth('ledger.createDialog.endDate', 12);
            await dialog
                .getByLabel(t('ledger.createDialog.startingBalance'), {
                    exact: true,
                })
                .fill('1200');
            await session.capture('ledgerForm', dialog);

            await page.clock.setFixedTime(new Date(scenarios.clock));
            await go('ledger-no-budget', '/ledger');
            await expect(setup).toBeVisible();
            await expect(row(names.Paycheck)).toBeVisible();
            const envelopeSelect = page.getByRole('combobox', {
                name: t('ledger.form.envelope'),
                exact: true,
            });
            await envelopeSelect.click();
            await page
                .getByRole('option', {
                    name: `${names.Groceries} ${t('ledger.direction.expense')}`,
                })
                .click();
            await page
                .getByRole('spinbutton', {
                    name: `${t('ledger.form.amount')} (CAD)`,
                })
                .fill('86.45');
            await page.getByTestId('event-date').fill('2026-05-05');
            const entryTitle = page.getByRole('heading', {
                name: t('ledger.newTransaction.title'),
            });
            await session.capture(
                'transactionForm',
                entryTitle.locator('..').locator('..'),
            );
            const created = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    /\/ledgers\/\d+\/transactions$/.test(response.url()),
            );
            await button('ledger.form.add').click();
            expect((await created).status()).toBe(201);
            const purchase = row(names.Groceries).filter({
                hasText: /86[.,]45/,
            });
            await expect(
                purchase.getByTestId('transaction-amount-cell'),
            ).toContainText(/86[.,]45/);
            await expect(
                purchase.getByTestId('transaction-remaining'),
            ).toHaveText('—');
            await session.capture(
                'transactionSaved',
                table,
                transactionsHeading,
            );

            await go('budget-draft', '/budget');
            const assignments = page
                .getByRole('region', {
                    name: t('budget.table.label'),
                })
                .getByRole('table');
            await expect(
                row(names.Groceries).getByRole('spinbutton'),
            ).toHaveValue('500');
            await expect(row(names.Gas).getByRole('spinbutton')).toHaveValue(
                '200',
            );
            await expect(
                row(names.Restaurants).getByRole('spinbutton'),
            ).toHaveValue('150');
            await session.capture(
                'budgetDraft',
                assignments,
                button('budget.table.addEnvelope'),
                page.getByText(t('budget.table.variableNote'), { exact: true }),
            );

            await go('budget-published', '/ledger');
            const groceryRemainders = row(names.Groceries).getByTestId(
                'transaction-remaining',
            );
            const gasRemainders = row(names.Gas).getByTestId(
                'transaction-remaining',
            );
            await expect(groceryRemainders).toHaveText([
                /70[.,]00/,
                /70[.,]00/,
            ]);
            await expect(gasRemainders).toHaveText([/20[.,]00/, /20[.,]00/]);
            await expect(
                row(names.Restaurants).getByTestId('transaction-remaining'),
            ).toHaveText(/^\([^)]*40[.,]00[^)]*\)$/);
            await expect(
                row(names.Utilities).getByTestId('transaction-remaining'),
            ).toHaveText(/(?:^|[^\d])0[.,]00(?:[^\d]|$)/);
            await session.capture(
                'budgetPublished',
                table,
                transactionsHeading,
            );

            await session.login('shared-restricted-member');
            const loaded = page.waitForResponse(
                (response) =>
                    response.ok() &&
                    response.request().method() === 'GET' &&
                    /\/ledgers\/\d+\/transactions$/.test(
                        new URL(response.url()).pathname,
                    ),
            );
            await page.goto('/ledger');
            const payload = await (await loaded).json();
            expect(payload.transactions).toEqual(
                expect.arrayContaining([
                    expect.objectContaining({
                        name: names.Restaurants,
                        masked: true,
                        amount: null,
                        remaining_allocated: null,
                    }),
                ]),
            );
            expect(JSON.stringify(payload)).not.toContain('4321.87');
            const restricted = row(names.Restaurants);
            await expect(
                restricted.getByTestId('transaction-amount-cell'),
            ).toHaveText(`—${t('ledger.table.amountHidden')}`);
            await expect(
                restricted.getByTestId('transaction-remaining'),
            ).toHaveText('—');
            await expect(restricted.getByRole('checkbox')).toHaveCount(0);
            await expect(
                row(names.Groceries).getByTestId('transaction-amount-cell'),
            ).toContainText(/86[.,]45/);
            await expect(
                row(names.Groceries).getByTestId('transaction-remaining'),
            ).toHaveText(/413[.,]55/);
            await expect(button('ledger.form.add')).toHaveCount(0);
            await session.capture('sharedMasked', table, transactionsHeading);
        });
    });
}
