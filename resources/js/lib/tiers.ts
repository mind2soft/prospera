import { FALLBACK_LOCALE } from '@/i18n';

/**
 * The public tier catalog (`config/tiers.php`), shipped to the Tiers page as
 * an Inertia prop. The catalog is the single source of truth for what ships
 * on each plan; #148's entitlement gate keys off the same identifiers, so
 * the public listing and the actual gating cannot drift apart.
 */

export type TierDefinition = {
    /** Locale-neutral tier key (e.g. `free`, `open`). */
    key: string;
    /** Localized display label; English is the fallback locale. */
    label: Record<string, string>;
};

export type TierFeature = {
    /** Locale-neutral feature key. */
    key: string;
    /** Tier keys the feature ships on. */
    tiers: string[];
    /**
     * Entitlement key the feature gates on, when it is a paid surface
     * (#148); free-tier features have none.
     */
    entitlement?: string;
    /** Localized display name; English is the fallback locale. */
    name: Record<string, string>;
    /** Localized description; English is the fallback locale. */
    description: Record<string, string>;
};

export type TierCatalog = {
    tiers: TierDefinition[];
    features: TierFeature[];
};

/**
 * Resolve a localized catalog string for `locale`, falling back to the
 * English source — exact tag, then primary subtag (`fr-CA` → `fr`), then
 * English — the same rule `useLocalizedDocument` applies to long-form
 * content and the i18n JSON bundles.
 */
export function resolveLocalized(
    strings: Record<string, string>,
    locale: string,
): string {
    const normalized = locale.toLowerCase();
    const primary = normalized.split('-')[0];

    return (
        strings[normalized] ??
        strings[primary] ??
        strings[FALLBACK_LOCALE] ??
        ''
    );
}

/** Whether `feature` ships on tier `tierKey`. */
export function featureIncluded(
    feature: TierFeature,
    tierKey: string,
): boolean {
    return feature.tiers.includes(tierKey);
}
