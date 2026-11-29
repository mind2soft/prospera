<script setup lang="ts">
import { computed } from 'vue';
import GuideSection from '@/components/help/GuideSection.vue';
import TutorialFigures from '@/components/help/TutorialFigures.vue';
import { useExampleMoney } from '@/composables/useExampleMoney';
import { useLocale } from '@/composables/useLocale';
import { EXAMPLES, type GuideTopic } from '@/lib/helpGuides';

const props = defineProps<{ topic: GuideTopic; stepCount: number }>();
const { locale } = useLocale();
const money = useExampleMoney();
const key = computed(() => `help.${props.topic}.tutorial`);
const formats = computed(() => {
    const month = new Intl.DateTimeFormat(locale.value, {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    });
    const wholeUnits = new Intl.NumberFormat(locale.value);
    return {
        opening: month.format(new Date(Date.UTC(EXAMPLES.year, 0, 1))),
        closing: month.format(new Date(Date.UTC(EXAMPLES.year, 11, 1))),
        balance: wholeUnits.format(EXAMPLES.startingBalance),
        groceries: money.format(EXAMPLES.budget[0].planned),
        gas: money.format(EXAMPLES.budget[1].planned),
        restaurants: money.format(EXAMPLES.budget[2].planned),
    };
});
</script>

<template>
    <GuideSection id="before" :title="$t('help.common.before')">
        <p>{{ $t(`${key}.before`) }}</p>
        <TutorialFigures :topic="topic" section="before" />
    </GuideSection>

    <GuideSection id="steps" :title="$t(`${key}.title`)">
        <ol class="grid list-decimal gap-3 ps-6">
            <li v-for="step in stepCount" :key="step" class="ps-1">
                {{ $t(`${key}.step${step}`, formats) }}
            </li>
        </ol>
        <TutorialFigures :topic="topic" section="steps" />
        <div v-if="$slots.example" class="mt-5">
            <slot name="example" />
        </div>
    </GuideSection>

    <GuideSection id="result" :title="$t('help.common.result')">
        <p>{{ $t(`${key}.result`) }}</p>
        <div v-if="$slots.result" class="mt-5">
            <slot name="result" />
        </div>
        <TutorialFigures :topic="topic" section="result" />
    </GuideSection>

    <GuideSection id="recovery" :title="$t('help.common.recovery')">
        <p>{{ $t(`${key}.recovery`) }}</p>
        <TutorialFigures :topic="topic" section="recovery" />
    </GuideSection>
</template>
