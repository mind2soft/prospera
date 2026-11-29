import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import artifacts from '../resources/js/lib/help-artifacts.json' with {
    type: 'json',
};
import { t } from './i18n';
import { login, seed } from './support';

test.beforeEach(() => {
    seed('seed-onboarding.php');
});

test('the task links respect unfinished setup', async ({ page }) => {
    await login(page);
    await page.goto('/help/envelopes');
    const figure = page.locator('figure[data-capture-id]').first();
    await expect(
        figure.getByRole('img', { name: /Create envelope/ }),
    ).toBeVisible();
    await expect(figure.getByRole('img')).toHaveAttribute(
        'src',
        /\.en\.crop\.png$/,
    );
    await page
        .getByRole('link', { name: t('help.envelopes.challenge.cta') })
        .click();
    await expect(
        page.getByRole('dialog').getByRole('radio', { name: 'Revenue' }),
    ).toBeChecked();

    for (const topic of ['ledgers', 'transactions', 'budgets']) {
        await page.goto(`/help/${topic}`);
        const next = page.getByRole('region', {
            name: t('help.common.yourChallenge'),
        });
        await expect(
            next.getByRole('link', {
                name: t('help.ledgers.challenge.lockedCta'),
            }),
        ).toHaveAttribute('href', '/envelopes');
    }
});

test('shared profile members get a page link instead of owner setup actions', async ({
    page,
}) => {
    await login(page);
    await page.goto('/help/budgets');
    await page.locator('[data-test="sidebar-menu-button"]').click();
    await page.getByRole('menuitem', { name: 'Profiles' }).click();
    await page.getByRole('menuitemradio', { name: /Family/ }).click();
    const next = page.getByRole('region', {
        name: t('help.common.yourChallenge'),
    });
    await expect(next).toContainText(t('help.common.ownerCompletes'));
    await expect(next.getByRole('link')).toHaveCount(1);
    await expect(
        next.getByRole('link', { name: t('help.budgets.page') }),
    ).toHaveAttribute('href', '/budget');
    await expect(next).not.toContainText(
        t('help.budgets.challenge.notStarted'),
    );
});

test('a keyboard user can open a full-size tutorial screenshot', async ({
    page,
}) => {
    await login(page);
    await page.goto('/help/envelopes');
    const links = page.getByRole('link', { name: /^Open full-size image:/ });
    await expect(links).toHaveCount(2);
    await links.nth(0).focus();
    await page.keyboard.press('Tab');
    const formImage = links.nth(1);
    await expect(formImage).toBeFocused();
    expect(
        await formImage.evaluate((element) =>
            element.matches(':focus-visible'),
        ),
    ).toBe(true);
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(
        /\/images\/help\/envelopes_empty-profile_02-create-form\.en\.crop\.png$/,
    );
});

test('the French tutorials reflow at 320px and show localized worked examples', async ({
    browser,
}) => {
    const context = await browser.newContext({
        locale: 'fr-CA',
        viewport: { width: 320, height: 750 },
        colorScheme: 'dark',
        reducedMotion: 'reduce',
    });

    try {
        const page = await context.newPage();
        await login(page);

        for (const [topic, title] of Object.entries({
            envelopes: 'Créer des enveloppes de revenus et de dépenses',
            ledgers: 'Ouvrir un grand livre pour une période',
            transactions: 'Saisir ou corriger une transaction',
            budgets: 'Vérifier et publier un budget mensuel',
        })) {
            await page.goto(`/help/${topic}`);
            await expect(page.locator('html')).toHaveAttribute('lang', 'fr');
            await expect(
                page.getByRole('heading', { name: title, level: 1 }),
            ).toBeVisible();
            await expect(page.locator('#steps ol > li')).toHaveCount(4);
            const expectedFigures = artifacts.filter(
                (entry) => entry.locale === 'fr' && entry.topic === topic,
            );
            await expect(page.locator('figure[data-capture-id]')).toHaveCount(
                expectedFigures.length,
            );
            for (const entry of expectedFigures) {
                const figure = page.locator(
                    `figure[data-capture-id="${entry.id}"]`,
                );
                const image = figure.getByRole('img');
                await expect(figure.locator('figcaption')).toContainText(
                    'Exemple',
                );
                await expect(image).toHaveAttribute(
                    'src',
                    `/images/help/${entry.crop.file}`,
                );
                await expect(image).toHaveAttribute('alt', /\S/);
                await expect(
                    figure.getByRole('link', {
                        name: /^Ouvrir l’image en taille réelle/,
                    }),
                ).toHaveAttribute('href', `/images/help/${entry.crop.file}`);
                await image.scrollIntoViewIfNeeded();
                await expect
                    .poll(() =>
                        image.evaluate(
                            (node: HTMLImageElement) => node.naturalWidth,
                        ),
                    )
                    .toBe(entry.crop.rect.width);
            }
            await expect(
                page.getByRole('heading', { name: 'Avant de commencer' }),
            ).toBeVisible();
            await expect(
                page.getByRole('heading', {
                    name: 'Si le résultat n’est pas celui attendu',
                }),
            ).toBeVisible();
            expect(
                await page
                    .getByRole('article')
                    .evaluate(
                        (article) => article.scrollWidth - article.clientWidth,
                    ),
            ).toBeLessThanOrEqual(1);

            if (topic === 'transactions') {
                const example = page.getByRole('table', {
                    name: /Exemples de transactions/,
                });
                const groceries = example.getByRole('row', {
                    name: /Épicerie/,
                });
                await expect(groceries).toContainText('5 mai');
                await expect(groceries).toContainText(/86,45\s\$/);
            }
        }

        const result = page.locator('#result');
        await expect(result).toContainText(/70,00\s\$ de moins que prévu/);
        await expect(result).toContainText(/20,00\s\$ de moins que prévu/);
        await expect(result).toContainText(/40,00\s\$ de plus que prévu/);
        const report = await new AxeBuilder({ page })
            .include('article')
            .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
            .analyze();
        expect(report.violations).toEqual([]);
    } finally {
        await context.close();
    }
});
