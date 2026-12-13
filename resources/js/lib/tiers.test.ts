import { describe, expect, it } from 'vitest';
import {
    featureIncluded,
    resolveLocalized,
    type TierCatalog,
    type TierFeature,
} from '@/lib/tiers';

/**
 * The public tiers page (issue #153) renders its comparison matrix from the
 * catalog (`config/tiers.php`). These helpers keep the rendering honest:
 * localized strings fall back to English exactly like the rest of the app,
 * and a feature ships on a tier only when the catalog says so.
 */

const strings = { en: 'Envelopes', fr: 'Enveloppes' };

describe('resolveLocalized', () => {
    it('resolves the exact locale', () => {
        expect(resolveLocalized(strings, 'fr')).toBe('Enveloppes');
        expect(resolveLocalized(strings, 'en')).toBe('Envelopes');
    });

    it('falls back to the primary subtag for regional locales', () => {
        expect(resolveLocalized(strings, 'fr-CA')).toBe('Enveloppes');
    });

    it('falls back to English for locales without a translation', () => {
        expect(resolveLocalized(strings, 'de')).toBe('Envelopes');
        expect(resolveLocalized(strings, 'de-DE')).toBe('Envelopes');
    });

    it('falls back to English when the requested string is missing', () => {
        expect(resolveLocalized({ fr: 'Seulement français' }, 'fr')).toBe(
            'Seulement français',
        );
        // No English source at all: empty string, never a crash.
        expect(resolveLocalized({ fr: 'Seulement français' }, 'de')).toBe('');
    });
});

describe('featureIncluded', () => {
    const feature: TierFeature = {
        key: 'api_access',
        tiers: ['open'],
        name: {},
        description: {},
    };

    it('reports the tiers a feature ships on', () => {
        expect(featureIncluded(feature, 'open')).toBe(true);
        expect(featureIncluded(feature, 'free')).toBe(false);
        expect(featureIncluded(feature, 'enterprise')).toBe(false);
    });
});

describe('tier catalog shape', () => {
    // Mirrors config/tiers.php: the page relies on these invariants, and
    // tests/Unit/TiersCatalogTest.php pins the same ones on the real file.
    const catalog: TierCatalog = {
        tiers: [
            {
                key: 'free',
                label: { en: 'Free forever', fr: 'Niveau gratuit' },
            },
            { key: 'open', label: { en: 'Open', fr: 'Niveau ouvert' } },
        ],
        features: [
            {
                key: 'envelopes',
                tiers: ['free', 'open'],
                name: { en: 'Envelopes', fr: 'Enveloppes' },
                description: { en: 'One per purpose.', fr: 'Une par usage.' },
            },
            {
                key: 'api_access',
                entitlement: 'api.access',
                tiers: ['open'],
                name: { en: 'API access', fr: 'Accès API' },
                description: { en: 'Script it.', fr: 'Automatisez-le.' },
            },
        ],
    };

    it('every feature ships on at least one declared tier', () => {
        const tierKeys = catalog.tiers.map((tier) => tier.key);

        for (const feature of catalog.features) {
            expect(feature.tiers.length).toBeGreaterThan(0);
            for (const tierKey of feature.tiers) {
                expect(tierKeys).toContain(tierKey);
            }
        }
    });

    it('every feature carries localized names and descriptions', () => {
        for (const feature of catalog.features) {
            expect(feature.name.en).toBeTruthy();
            expect(feature.name.fr).toBeTruthy();
            expect(feature.description.en).toBeTruthy();
            expect(feature.description.fr).toBeTruthy();
        }
    });

    it('only paid surfaces carry an entitlement key', () => {
        const paid = catalog.features.filter(
            (f) => f.entitlement !== undefined,
        );

        expect(paid.map((f) => f.key)).toEqual(['api_access']);
        for (const feature of paid) {
            // Paid features are not on the free tier.
            expect(feature.tiers).not.toContain('free');
        }
    });
});
