<script setup lang="ts">
/**
 * The shared shell for the public, guest-facing pages (Welcome, Tiers,
 * Privacy, Contact, ContactSent): one header, one footer, one rhythm, so the
 * public surface of the product speaks with a single voice. Pages render
 * their content through the default slot and may layer ambient decoration
 * behind everything through the `backdrop` slot — the shell positions it,
 * the page authors it. Pages may also add a quiet, page-specific mention to
 * the footer meta line (e.g. a document's last-updated date) through the
 * `footer-note` slot. The header and footer links carry the data-test
 * attributes the e2e specs assert (github-button, tiers-link, privacy-link,
 * tiers-footer-link); the footer GitHub link deliberately has no title, so
 * `getByTitle` stays unambiguous.
 *
 * The authenticated app and the auth pages keep their own layouts.
 */
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import GithubIcon from '@/components/GithubIcon.vue';
import { dashboard, login, privacy, register, tiers } from '@/routes';
import { show as contact } from '@/routes/contact';

const page = usePage();
const isSignedIn = computed(() => Boolean(page.props.auth?.user));
const githubRepoUrl = computed(() => page.props.githubRepoUrl);
const copyrightYear = new Date().getFullYear();
</script>

<template>
    <div
        class="relative flex min-h-screen flex-col bg-background text-foreground antialiased"
    >
        <!-- Page-authored ambient layer (decorative, never interactive). -->
        <slot name="backdrop" />

        <header
            class="sticky top-0 z-20 border-b border-border/60 bg-background/75 backdrop-blur-md"
        >
            <nav
                class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-6"
                :aria-label="$t('public.nav.label')"
            >
                <Link
                    :href="isSignedIn ? dashboard() : '/'"
                    class="group flex items-center gap-2.5 rounded-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                >
                    <span
                        class="flex size-8 items-center justify-center rounded-lg bg-linear-to-br from-brand to-emerald-700 text-white shadow-sm shadow-brand/30 transition group-hover:shadow-md group-hover:shadow-brand/40"
                    >
                        <AppLogoIcon class="size-5" />
                    </span>
                    <span class="font-display text-2xl tracking-tight"
                        >Prospera</span
                    >
                </Link>

                <div class="flex items-center gap-1 text-sm">
                    <Link
                        :href="tiers()"
                        class="hidden h-9 items-center rounded-full px-3.5 font-medium text-muted-foreground transition hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring sm:inline-flex"
                        data-test="tiers-link"
                    >
                        {{ $t('tiers.link') }}
                    </Link>
                    <Link
                        :href="privacy()"
                        class="hidden h-9 items-center rounded-full px-3.5 font-medium text-muted-foreground transition hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring sm:inline-flex"
                    >
                        {{ $t('privacy.link') }}
                    </Link>
                    <Link
                        :href="contact()"
                        class="hidden h-9 items-center rounded-full px-3.5 font-medium text-muted-foreground transition hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring sm:inline-flex"
                    >
                        {{ $t('public.nav.contact') }}
                    </Link>
                    <a
                        :href="githubRepoUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex size-9 items-center justify-center rounded-full text-muted-foreground transition hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                        :title="$t('contact.tooltip')"
                        :aria-label="$t('contact.tooltip')"
                        data-test="github-button"
                    >
                        <GithubIcon class="size-5" />
                    </a>

                    <template v-if="isSignedIn">
                        <Link
                            :href="dashboard()"
                            class="ml-2 inline-flex h-9 items-center gap-1.5 rounded-full bg-primary px-4 font-medium text-primary-foreground shadow-sm shadow-primary/20 transition hover:-translate-y-px hover:shadow-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                        >
                            {{ $t('welcome.nav.openDashboard') }}
                        </Link>
                    </template>
                    <template v-else>
                        <Link
                            :href="login()"
                            class="hidden h-9 items-center rounded-full px-3.5 font-medium text-muted-foreground transition hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring sm:inline-flex"
                        >
                            {{ $t('auth.login.submit') }}
                        </Link>
                        <Link
                            :href="register()"
                            class="ml-2 inline-flex h-9 items-center gap-1.5 rounded-full bg-primary px-4 font-medium text-primary-foreground shadow-sm shadow-primary/20 transition hover:-translate-y-px hover:shadow-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                        >
                            {{ $t('welcome.nav.getStarted') }}
                        </Link>
                    </template>
                </div>
            </nav>
        </header>

        <main class="relative flex-1">
            <slot />
        </main>

        <footer class="border-t">
            <div class="mx-auto max-w-6xl px-6 py-12">
                <div
                    class="flex flex-col items-start justify-between gap-8 sm:flex-row sm:items-center"
                >
                    <div class="max-w-xs">
                        <div class="flex items-center gap-2.5">
                            <span
                                class="flex size-7 items-center justify-center rounded-md bg-linear-to-br from-brand to-emerald-700 text-white"
                            >
                                <AppLogoIcon class="size-4" />
                            </span>
                            <span class="font-display text-xl tracking-tight"
                                >Prospera</span
                            >
                        </div>
                        <p
                            class="mt-3 text-sm leading-relaxed text-muted-foreground"
                        >
                            {{ $t('public.footer.blurb') }}
                        </p>
                    </div>

                    <nav
                        class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm"
                        :aria-label="$t('public.footer.label')"
                    >
                        <Link
                            :href="contact()"
                            class="rounded transition hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                            >{{
                                $t('contact.landing.cta')
                            }}</Link
                        >
                        <Link
                            :href="privacy()"
                            class="rounded transition hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                            data-test="privacy-link"
                            >{{
                                $t('privacy.link')
                            }}</Link
                        >
                        <Link
                            :href="tiers()"
                            class="rounded transition hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                            data-test="tiers-footer-link"
                            >{{
                                $t('tiers.link')
                            }}</Link
                        >
                        <a
                            :href="githubRepoUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="rounded transition hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                            >GitHub</a
                        >
                    </nav>
                </div>

                <!-- The wrapper owns the footer meta-line register (hairline,
                     size, muted color): children inherit it and stay
                     class-free. -->
                <div
                    class="mt-10 flex flex-col gap-1 border-t border-border/60 pt-6 text-xs text-muted-foreground sm:flex-row sm:items-center sm:justify-between"
                >
                    <p>
                        {{
                            $t('public.footer.copyright', {
                                year: copyrightYear,
                            })
                        }}
                    </p>
                    <slot name="footer-note" />
                </div>
            </div>
        </footer>
    </div>
</template>
