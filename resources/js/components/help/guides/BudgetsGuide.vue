<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import BudgetVsActualExample from '@/components/help/BudgetVsActualExample.vue';
import TryItNow from '@/components/help/TryItNow.vue';
import TutorialBody from '@/components/help/TutorialBody.vue';
import RequirementList from '@/components/onboarding/RequirementList.vue';
import { useLocale } from '@/composables/useLocale';
import type { Journey } from '@/lib/onboardingJourney';

const props = defineProps<{ journey: Journey | null; readOnly: boolean }>();
const { t } = useI18n();
const { locale } = useLocale();

const requirements = computed(() => {
    const c = props.journey?.challenge;
    if (!c || props.journey?.complete) return [];
    return [
        {
            label: t('onboarding.requirements.history'),
            value: t('onboarding.requirements.historyValue', { days: c.days }),
            done: c.days >= c.total,
        },
        {
            label: t('onboarding.requirements.envelopes'),
            value: t(
                'onboarding.requirements.envelopesValue',
                { covered: c.covered, n: c.totalEnvelopes },
                c.totalEnvelopes,
            ),
            done: c.missing === 0 && c.totalEnvelopes > 0,
        },
    ];
});

const challenge = computed(() => {
    if (props.journey?.complete) {
        return {
            text: t('help.budgets.challenge.done'),
            label: t('help.budgets.challenge.openCta'),
            href: '/budget',
        };
    }
    if (props.journey?.canCreateBudget) {
        return {
            text: t('help.budgets.challenge.ready'),
            label: t('help.budgets.challenge.createCta'),
            href: '/budget?create=1',
        };
    }
    const c = props.journey?.challenge;
    const unlockDate = c?.unlockDate;
    const text = unlockDate
        ? t('help.budgets.challenge.notReady', {
              date: new Intl.DateTimeFormat(locale.value, {
                  month: 'long',
                  day: 'numeric',
              }).format(unlockDate),
          })
        : c?.started
          ? t('help.budgets.challenge.waitingEnvelopes')
          : t('help.budgets.challenge.notStarted');
    if (props.journey && !props.journey.hasLedger) {
        return props.journey.envelopes.ready
            ? {
                  text,
                  label: t('help.transactions.challenge.noLedger'),
                  href: '/ledger?create=1',
              }
            : {
                  text,
                  label: t('help.ledgers.challenge.lockedCta'),
                  href: '/envelopes',
              };
    }
    return {
        text,
        label: t('help.budgets.challenge.recordCta'),
        href: '/ledger#add-transaction',
    };
});
</script>

<template>
    <TutorialBody topic="budgets" :step-count="4">
        <template #result><BudgetVsActualExample /></template>
    </TutorialBody>

    <TryItNow
        topic="budgets"
        :text="challenge.text"
        :read-only="readOnly"
        page-href="/budget"
        :cta="challenge"
    >
        <RequirementList v-if="requirements.length" :items="requirements" />
    </TryItNow>
</template>
