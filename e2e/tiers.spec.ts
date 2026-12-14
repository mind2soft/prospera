import { execSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { expectNoViolations, watchForRenderErrors } from './support';

// Public tiers page (issue #153): guests can see what ships on the free and
// open tiers; the comparison matrix renders from config/tiers.php — the same
// catalog the entitlement gate keys off. The page needs no fixture — the
// beforeAll seed only follows the per-spec e2e database convention.
test.beforeAll(() => {
    execSync('npm run e2e:seed -- seed.php', { cwd: '.' });
});

test('the tiers page is reachable logged out and renders the comparison matrix', async ({
    page,
}) => {
    const violations = watchForRenderErrors(page);

    await page.goto('/tiers');

    await expect(page).toHaveURL(/\/tiers$/);
    await expect(
        page.getByRole('heading', { name: 'Tiers', level: 1 }),
    ).toBeVisible();

    // The localized "Last updated" mention lives in the shared page footer
    // (the hero is title-only).
    await expect(
        page.locator('footer [data-test="tiers-last-updated"]'),
    ).toContainText('Last updated');

    // The footer meta line carries the project's legal attribution.
    await expect(page.locator('footer')).toContainText('Mind²Soft');

    // Rendered as prose: no literal markdown markers, inert HTML.
    const content = page.locator('[data-test="tiers-content"]');
    const body = await content.innerHTML();
    expect(body).not.toContain('##');
    expect(body).not.toContain('<script');
    expect(await content.locator('script, iframe, object, embed').count()).toBe(
        0,
    );

    // The matrix lists both tiers as columns...
    const matrix = page.locator('[data-test="tiers-matrix"]');
    await expect(
        matrix.getByRole('columnheader', { name: 'Free forever' }),
    ).toBeVisible();
    await expect(
        matrix.getByRole('columnheader', { name: 'Open' }),
    ).toBeVisible();

    // ...and the catalog features as rows: everything ships on the free
    // tier, the API is open-tier only.
    await expect(
        page.locator('[data-test="tiers-cell-dashboard-free"]'),
    ).toContainText('Included');
    await expect(
        page.locator('[data-test="tiers-cell-api_access-free"]'),
    ).toContainText('Not included');
    await expect(
        page.locator('[data-test="tiers-cell-api_access-open"]'),
    ).toContainText('Included');

    // The page is public and self-contained: it must not sit inside the
    // authenticated app shell. app.ts maps public pages (Welcome, Contact,
    // ContactSent, Privacy, Tiers) to RootLayout; a page missing from that
    // list leaks into AppLayout, whose sidebar renders a user menu for a
    // guest that does not exist.
    await expect(page.locator('[data-slot="sidebar"]')).toHaveCount(0);

    await expectNoViolations(violations, 'Tiers (guest)');
});

test('the tiers page links the contact page as its call to action', async ({
    page,
}) => {
    await page.goto('/tiers');

    await page.locator('[data-test="tiers-cta-link"]').click();
    await expect(page).toHaveURL(/\/contact$/);
});

test('the landing page top bar links the tiers page', async ({ page }) => {
    await page.goto('/');

    await page.locator('[data-test="tiers-link"]').click();
    await expect(page).toHaveURL(/\/tiers$/);
    await expect(
        page.getByRole('heading', { name: 'Tiers', level: 1 }),
    ).toBeVisible();
});

test('the landing page footer links the tiers page', async ({ page }) => {
    await page.goto('/');

    await page.locator('[data-test="tiers-footer-link"]').click();
    await expect(page).toHaveURL(/\/tiers$/);
    await expect(
        page.getByRole('heading', { name: 'Tiers', level: 1 }),
    ).toBeVisible();
});

test('the tiers page is rendered in French when the locale is French', async ({
    browser,
}) => {
    // SetLocale picks the best Accept-Language match among the available
    // locales (docs/localization.md): a French browser gets the French
    // catalog strings, including the tier labels.
    const context = await browser.newContext({ locale: 'fr' });
    const page = await context.newPage();

    await page.goto('/tiers');
    await expect(
        page.getByRole('heading', { name: 'Niveaux', level: 1 }),
    ).toBeVisible();

    const matrix = page.locator('[data-test="tiers-matrix"]');
    await expect(
        matrix.getByRole('columnheader', { name: 'Niveau gratuit' }),
    ).toBeVisible();
    await expect(
        matrix.getByRole('columnheader', { name: 'Niveau ouvert' }),
    ).toBeVisible();

    await context.close();
});

test('the tiers page falls back to English for an untranslated locale', async ({
    browser,
}) => {
    // de-DE has no tiers translation yet: the English source is the
    // fallback (same rule as the i18n JSON bundles and the long-form
    // content documents).
    const context = await browser.newContext({ locale: 'de-DE' });
    const page = await context.newPage();

    await page.goto('/tiers');
    await expect(
        page.getByRole('heading', { name: 'Tiers', level: 1 }),
    ).toBeVisible();

    await context.close();
});
