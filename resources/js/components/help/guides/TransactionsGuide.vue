<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import ExampleTransactions from '@/components/help/ExampleTransactions.vue';
import TryItNow from '@/components/help/TryItNow.vue';
import TutorialBody from '@/components/help/TutorialBody.vue';
import ThirtyDayStrip from '@/components/onboarding/ThirtyDayStrip.vue';
import type { Journey } from '@/lib/onboardingJourney';

const props = defineProps<{ journey: Journey | null; readOnly: boolean }>();
const { t } = useI18n();
const challenge = computed(() => props.journey?.challenge ?? null);
const done = computed(
    () =>
        props.journey?.stages.find((stage) => stage.id === 'challenge')
            ?.status === 'done',
);
const text = computed(() => {
    const c = challenge.value;
    if (done.value) return t('help.transactions.challenge.done');
    if (c === null || !c.started) return t('help.transactions.challenge.first');
    return c.missing > 0
        ? t(
              'help.transactions.challenge.progress',
              { day: c.day, n: c.missing },
              c.missing,
          )
        : t('help.transactions.challenge.allCovered', { day: c.day });
});
const cta = computed(() => {
    if (props.journey && !props.journey.hasLedger) {
        return props.journey.envelopes.ready
            ? {
                  label: t('help.transactions.challenge.noLedger'),
                  href: '/ledger?create=1',
              }
            : {
                  label: t('help.ledgers.challenge.lockedCta'),
                  href: '/envelopes',
              };
    }
    return {
        label: t('help.transactions.challenge.cta'),
        href: '/ledger#add-transaction',
    };
});
</script>

<template>
    <TutorialBody topic="transactions" :step-count="4">
        <template #example><ExampleTransactions /></template>
    </TutorialBody>

    <TryItNow
        topic="transactions"
        :text="text"
        :done="done"
        :read-only="readOnly"
        page-href="/ledger"
        :cta="cta"
        :next="{
            label: $t('help.common.nextGuide', {
                title: $t('help.budgets.title'),
            }),
            href: '/help/budgets',
        }"
    >
        <ThirtyDayStrip
            v-if="challenge"
            :days="challenge.days"
            :started="challenge.started"
        />
    </TryItNow>
</template>
