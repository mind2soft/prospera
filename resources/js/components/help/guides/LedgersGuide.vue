<script setup lang="ts">
import { computed } from 'vue';
import TryItNow from '@/components/help/TryItNow.vue';
import TutorialBody from '@/components/help/TutorialBody.vue';
import type { Journey } from '@/lib/onboardingJourney';

const props = defineProps<{ journey: Journey | null; readOnly: boolean }>();
const locked = computed(() => props.journey?.envelopes.ready === false);
const done = computed(() => props.journey?.hasLedger === true);
</script>

<template>
    <TutorialBody topic="ledgers" :step-count="4" />

    <TryItNow
        topic="ledgers"
        :text="
            $t(
                done
                    ? 'help.ledgers.challenge.done'
                    : 'help.ledgers.challenge.text',
            )
        "
        :done="done"
        :read-only="readOnly"
        page-href="/ledger"
        :cta="
            locked
                ? {
                      label: $t('help.ledgers.challenge.lockedCta'),
                      href: '/envelopes',
                  }
                : {
                      label: $t('help.ledgers.challenge.cta'),
                      href: '/ledger?create=1',
                  }
        "
        :next="{
            label: $t('help.common.nextGuide', {
                title: $t('help.transactions.title'),
            }),
            href: '/help/transactions',
        }"
    />
</template>
