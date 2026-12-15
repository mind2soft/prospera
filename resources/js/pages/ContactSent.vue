<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import PublicShell from '@/components/PublicShell.vue';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';

/**
 * The "message sent" confirmation, inside the shared public shell: one calm,
 * centered moment — a success mark, the headline, the body, and the way home.
 */
const page = usePage();
const isSignedIn = computed(() => Boolean(page.props.auth?.user));
</script>

<template>
    <Head :title="$t('contact.sent.title')" />

    <PublicShell>
        <template #backdrop>
            <div
                aria-hidden="true"
                class="pointer-events-none absolute inset-x-0 top-0 h-80 bg-linear-to-b from-brand-container/60 to-transparent"
            />
        </template>

        <div
            class="mx-auto flex w-full max-w-md flex-col items-center px-6 py-24 text-center sm:py-32"
        >
            <span
                class="flex size-16 items-center justify-center rounded-full bg-success/10 text-success ring-1 ring-success/20"
            >
                <svg
                    aria-hidden="true"
                    class="size-8"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    viewBox="0 0 24 24"
                >
                    <path
                        d="m5 13 4 4L19 7"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    />
                </svg>
            </span>
            <h1 class="mt-8 font-display text-4xl tracking-tight text-balance">
                {{ $t('contact.sent.title') }}
            </h1>
            <p class="mt-4 leading-relaxed text-pretty text-muted-foreground">
                {{ $t('contact.sent.body') }}
            </p>
            <Button as-child class="mt-10">
                <Link :href="isSignedIn ? dashboard() : '/'">
                    {{ $t('contact.sent.backHome') }}
                </Link>
            </Button>
        </div>
    </PublicShell>
</template>
