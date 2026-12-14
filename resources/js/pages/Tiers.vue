<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, Check, Minus } from '@lucide/vue';
import DOMPurify from 'dompurify';
import { marked } from 'marked';
import { computed } from 'vue';
import PublicShell from '@/components/PublicShell.vue';
import { useLocale } from '@/composables/useLocale';
import { useLocalizedDocument } from '@/composables/useLocalizedDocument';
import {
    featureIncluded,
    resolveLocalized,
    type TierCatalog,
} from '@/lib/tiers';
import { show as contact } from '@/routes/contact';

/**
 * Public tiers page (issue #153): the free and open plans, explained by a
 * comparison matrix rendered from config/tiers.php — the catalog the #148
 * entitlement gate keys off, so the public listing and the actual gating
 * cannot drift apart. Long-form copy follows the privacy pattern: per-locale
 * markdown under resources/content/, sanitized rendering, English fallback
 * (see docs/localization.md). The page is guest-accessible; the English copy
 * never says "pricing" — these are tiers, and the open tier has no public
 * price (access is granted by the maintainers until a checkout exists).
 */
const page = usePage();
const catalog = computed(() => page.props.tiers as TierCatalog);

const { locale } = useLocale();
const { content, lastUpdated, isLoading, failed } =
    useLocalizedDocument('tiers');

const formattedDate = computed(() =>
    lastUpdated.value
        ? lastUpdated.value.toLocaleDateString(locale.value, {
              year: 'numeric',
              month: 'long',
              day: 'numeric',
              // Front-matter dates are plain dates (parsed as UTC
              // midnight); format them back in UTC so the displayed
              // date matches the published one in every timezone.
              timeZone: 'UTC',
          })
        : null,
);

/**
 * Markdown → sanitized HTML, exactly like the privacy page: `marked`
 * renders, DOMPurify strips everything that is not benign formatted text,
 * so even a tampered document stays inert.
 */
const html = computed(() => {
    if (!content.value) {
        return '';
    }

    return DOMPurify.sanitize(marked.parse(content.value, { async: false }), {
        USE_PROFILES: { html: true },
    });
});

/** Table columns: the catalog tiers, in catalog order, resolved for locale. */
const columns = computed(() =>
    catalog.value.tiers.map((tier) => ({
        key: tier.key,
        label: resolveLocalized(tier.label, locale.value),
    })),
);

/** Table rows: the catalog features with their resolved, localized copy. */
const rows = computed(() =>
    catalog.value.features.map((feature) => ({
        key: feature.key,
        name: resolveLocalized(feature.name, locale.value),
        description: resolveLocalized(feature.description, locale.value),
        included: Object.fromEntries(
            catalog.value.tiers.map((tier) => [
                tier.key,
                featureIncluded(feature, tier.key),
            ]),
        ),
    })),
);

/**
 * The open tier is the aspirational plan (config/tiers.php keys it `open`):
 * its column gets a quiet brand tint so the eye lands there first, without
 * a loud badge. The key is stable — the entitlement gate and the e2e
 * contract both key off the same catalog.
 */
const featuredColumn = (key: string) => key === 'open';
</script>

<template>
    <Head :title="$t('tiers.title')" />

    <PublicShell>
        <template #backdrop>
            <div
                aria-hidden="true"
                class="pointer-events-none absolute inset-x-0 top-0 h-80 bg-linear-to-b from-brand-container/60 to-transparent"
            />
        </template>

        <div class="mx-auto w-full max-w-3xl px-6 pb-24">
            <!-- Hero -->
            <header class="pt-16 pb-10 text-center sm:pt-24">
                <h1
                    class="font-display text-4xl tracking-tight text-balance sm:text-5xl"
                >
                    {{ $t('tiers.title') }}
                </h1>
            </header>

            <!-- Loading state -->
            <div
                v-if="isLoading"
                class="space-y-4"
                data-test="tiers-loading"
                aria-busy="true"
            >
                <div
                    v-for="i in 3"
                    :key="i"
                    class="h-4 animate-pulse rounded bg-muted"
                    :class="i === 3 ? 'w-2/3' : 'w-full'"
                />
            </div>

            <!-- Error state -->
            <div
                v-else-if="failed"
                class="rounded-xl border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
                data-test="tiers-error"
            >
                {{ $t('common.error') }}
            </div>

            <!-- Sanitized markdown intro -->
            <article
                v-else
                class="tiers-markdown"
                data-test="tiers-content"
                v-html="html"
            />

            <!-- Comparison matrix -->
            <div
                class="mt-12 overflow-hidden rounded-2xl border bg-card shadow-card"
                data-test="tiers-matrix"
            >
                <table class="w-full border-collapse text-left text-sm">
                    <caption class="sr-only">
                        {{ $t('tiers.tableCaption') }}
                    </caption>
                    <thead>
                        <tr class="border-b bg-muted/50">
                            <th
                                scope="col"
                                class="px-5 py-4 text-xs font-medium tracking-wider text-muted-foreground uppercase"
                            >
                                {{ $t('tiers.featureHeading') }}
                            </th>
                            <th
                                v-for="column in columns"
                                :key="column.key"
                                scope="col"
                                class="px-5 py-4 text-center font-semibold"
                                :class="
                                    featuredColumn(column.key)
                                        ? 'bg-brand/5 text-foreground'
                                        : ''
                                "
                            >
                                {{ column.label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.key"
                            class="group border-b border-border/60 transition-colors last:border-0"
                            :data-test="`tiers-row-${row.key}`"
                        >
                            <th
                                scope="row"
                                class="px-5 py-4 text-left font-normal group-hover:bg-muted/40"
                            >
                                <span class="font-medium text-foreground">
                                    {{ row.name }}
                                </span>
                                <span class="mt-1 block text-muted-foreground">
                                    {{ row.description }}
                                </span>
                            </th>
                            <td
                                v-for="column in columns"
                                :key="column.key"
                                class="px-5 py-4 text-center align-top"
                                :class="
                                    featuredColumn(column.key)
                                        ? 'bg-brand/5 group-hover:bg-brand/10'
                                        : 'group-hover:bg-muted/40'
                                "
                                :data-test="`tiers-cell-${row.key}-${column.key}`"
                            >
                                <!-- State is shape + text, never color
                                     alone (docs/design-system/accessibility.md). -->
                                <span
                                    v-if="row.included[column.key]"
                                    class="mx-auto flex size-6 items-center justify-center rounded-full bg-brand/15 text-brand"
                                >
                                    <Check class="size-4" aria-hidden="true" />
                                </span>
                                <span
                                    v-else
                                    class="mx-auto flex size-6 items-center justify-center rounded-full bg-muted text-muted-foreground"
                                >
                                    <Minus class="size-4" aria-hidden="true" />
                                </span>
                                <span class="sr-only">
                                    {{
                                        row.included[column.key]
                                            ? $t('tiers.included')
                                            : $t('tiers.notIncluded')
                                    }}
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Open-tier call to action -->
            <section
                class="relative mt-12 overflow-hidden rounded-2xl border bg-card p-8 shadow-card"
                data-test="tiers-cta"
            >
                <div
                    aria-hidden="true"
                    class="pointer-events-none absolute -top-24 -right-24 size-64 rounded-full bg-brand/15 blur-3xl"
                />
                <div class="relative">
                    <h2 class="font-display text-2xl tracking-tight">
                        {{ $t('tiers.ctaTitle') }}
                    </h2>
                    <p
                        class="mt-3 max-w-xl text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ $t('tiers.ctaBody') }}
                    </p>
                    <Link
                        :href="contact()"
                        class="group mt-6 inline-flex h-11 items-center gap-2 rounded-full bg-linear-to-br from-emerald-800 to-emerald-700 px-6 text-sm font-medium text-white shadow-lg shadow-emerald-900/25 transition hover:-translate-y-0.5 hover:shadow-xl focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                        data-test="tiers-cta-link"
                    >
                        {{ $t('tiers.cta') }}
                        <ArrowRight
                            class="size-4 transition group-hover:translate-x-0.5"
                        />
                    </Link>
                </div>
            </section>
        </div>

        <!-- The document's last-updated colophon lives in the shared page
             footer, not the hero (same treatment as the privacy page). -->
        <template #footer-note>
            <p v-if="formattedDate" data-test="tiers-last-updated">
                {{ $t('tiers.lastUpdated', { date: formattedDate }) }}
            </p>
        </template>
    </PublicShell>
</template>

<style scoped>
/*
 * Long-form prose styling (no typography plugin): scoped to the rendered
 * markdown article, locale-agnostic, and consistent with the privacy page.
 * Display headings in the prose use the same Neuton face as the page title.
 */
.tiers-markdown :deep(h2) {
    margin-top: 3rem;
    font-family: var(--font-display);
    font-size: 1.75rem;
    line-height: 2.25rem;
    letter-spacing: -0.02em;
    font-weight: 400;
}

.tiers-markdown :deep(h3) {
    margin-top: 2rem;
    font-size: 1.125rem;
    font-weight: 600;
}

.tiers-markdown :deep(p) {
    margin-top: 1rem;
    line-height: 1.75;
}

.tiers-markdown :deep(ul) {
    margin-top: 1rem;
    padding-inline-start: 1.5rem;
    list-style: disc;
    line-height: 1.75;
}

.tiers-markdown :deep(ol) {
    margin-top: 1rem;
    padding-inline-start: 1.5rem;
    list-style: decimal;
    line-height: 1.75;
}

.tiers-markdown :deep(li + li) {
    margin-top: 0.375rem;
}

.tiers-markdown :deep(strong) {
    font-weight: 600;
    color: var(--foreground);
}

.tiers-markdown :deep(a) {
    font-weight: 500;
    color: var(--color-brand);
    text-decoration: underline;
    text-underline-offset: 2px;
}

.tiers-markdown :deep(blockquote) {
    margin-top: 1rem;
    border-inline-start: 2px solid var(--border);
    padding-inline-start: 1rem;
    font-style: italic;
    color: var(--muted-foreground);
}

.tiers-markdown :deep(code) {
    font-size: 0.875em;
    background: var(--muted);
    border-radius: 0.25rem;
    padding: 0.125rem 0.375rem;
}

.tiers-markdown :deep(hr) {
    margin-top: 2rem;
    border-color: var(--border);
}
</style>
