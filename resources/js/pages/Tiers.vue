<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Check, Minus } from '@lucide/vue';
import DOMPurify from 'dompurify';
import { marked } from 'marked';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import GithubIcon from '@/components/GithubIcon.vue';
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
const githubRepoUrl = computed(() => page.props.githubRepoUrl);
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
</script>

<template>
    <Head :title="$t('tiers.title')" />

    <div class="flex min-h-screen flex-col bg-background text-foreground">
        <!-- Navigation (same shell as the privacy page) -->
        <header class="border-b">
            <nav
                class="mx-auto flex h-16 max-w-3xl items-center justify-between px-6"
            >
                <Link href="/" class="flex items-center gap-2.5">
                    <span
                        class="flex size-8 items-center justify-center rounded-lg bg-linear-to-br from-brand to-emerald-700 text-white shadow-sm shadow-brand/30"
                    >
                        <AppLogoIcon class="size-5" />
                    </span>
                    <span class="font-display text-2xl tracking-tight"
                        >Prospera</span
                    >
                </Link>
                <a
                    :href="githubRepoUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex size-9 items-center justify-center rounded-full text-muted-foreground transition hover:bg-muted hover:text-foreground"
                    :title="$t('contact.tooltip')"
                    :aria-label="$t('contact.tooltip')"
                >
                    <GithubIcon class="size-5" />
                </a>
            </nav>
        </header>

        <main class="flex flex-1 items-start justify-center px-6 py-12">
            <div class="w-full max-w-3xl" data-test="tiers-page">
                <h1 class="font-display text-3xl tracking-tight">
                    {{ $t('tiers.title') }}
                </h1>

                <div
                    v-if="formattedDate"
                    class="mt-2 text-sm text-muted-foreground"
                    data-test="tiers-last-updated"
                >
                    {{ $t('tiers.lastUpdated', { date: formattedDate }) }}
                </div>

                <!-- Loading state -->
                <div
                    v-if="isLoading"
                    class="mt-8 space-y-4"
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
                    class="mt-8 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
                    data-test="tiers-error"
                >
                    {{ $t('common.error') }}
                </div>

                <!-- Sanitized markdown intro -->
                <article
                    v-else
                    class="tiers-markdown mt-6"
                    data-test="tiers-content"
                    v-html="html"
                />

                <!-- Comparison matrix -->
                <div
                    class="mt-10 overflow-hidden rounded-2xl border"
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
                                    class="px-5 py-3 font-medium text-muted-foreground"
                                >
                                    {{ $t('tiers.featureHeading') }}
                                </th>
                                <th
                                    v-for="column in columns"
                                    :key="column.key"
                                    scope="col"
                                    class="px-5 py-3 text-center font-medium"
                                >
                                    {{ column.label }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in rows"
                                :key="row.key"
                                class="border-b last:border-0"
                                :data-test="`tiers-row-${row.key}`"
                            >
                                <th scope="row" class="px-5 py-4 font-normal">
                                    <span class="font-medium text-foreground">
                                        {{ row.name }}
                                    </span>
                                    <span
                                        class="mt-1 block text-muted-foreground"
                                    >
                                        {{ row.description }}
                                    </span>
                                </th>
                                <td
                                    v-for="column in columns"
                                    :key="column.key"
                                    class="px-5 py-4 text-center align-top"
                                    :data-test="`tiers-cell-${row.key}-${column.key}`"
                                >
                                    <!-- State is shape + text, never color
                                         alone (docs/design-system/accessibility.md). -->
                                    <component
                                        :is="
                                            row.included[column.key]
                                                ? Check
                                                : Minus
                                        "
                                        class="mx-auto size-5"
                                        :class="
                                            row.included[column.key]
                                                ? 'text-brand'
                                                : 'text-muted-foreground'
                                        "
                                        aria-hidden="true"
                                    />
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
                    class="mt-10 rounded-2xl border bg-card p-6"
                    data-test="tiers-cta"
                >
                    <h2 class="font-display text-xl tracking-tight">
                        {{ $t('tiers.ctaTitle') }}
                    </h2>
                    <p
                        class="mt-2 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ $t('tiers.ctaBody') }}
                    </p>
                    <Link
                        :href="contact()"
                        class="mt-4 inline-flex h-9 items-center gap-1.5 rounded-full bg-primary px-4 text-sm font-medium text-primary-foreground transition hover:opacity-90"
                        data-test="tiers-cta-link"
                    >
                        {{ $t('tiers.cta') }}
                    </Link>
                </section>
            </div>
        </main>
    </div>
</template>

<style scoped>
/*
 * Long-form prose styling (no typography plugin): scoped to the rendered
 * markdown article, locale-agnostic, and consistent with the privacy page.
 */
.tiers-markdown :deep(h2) {
    margin-top: 2.5rem;
    font-size: 1.5rem;
    line-height: 2rem;
    letter-spacing: -0.025em;
    font-weight: 600;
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
