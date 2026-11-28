<script setup lang="ts">
import { computed } from 'vue';
import TryItNow from '@/components/help/TryItNow.vue';
import TutorialBody from '@/components/help/TutorialBody.vue';
import EnvelopeSlotMeter from '@/components/onboarding/EnvelopeSlotMeter.vue';
import StarterEnvelopeChips from '@/components/onboarding/StarterEnvelopeChips.vue';
import { useEnvelopeOptions } from '@/composables/envelopeQueries';
import { type Journey, stageHref } from '@/lib/onboardingJourney';

const props = defineProps<{ journey: Journey | null; readOnly: boolean }>();
const envelopesQuery = useEnvelopeOptions();
const ownedNames = computed(() =>
    (envelopesQuery.data.value ?? [])
        .filter((envelope) => envelope.permission === 'owner')
        .map((envelope) => envelope.name),
);
const done = computed(() => props.journey?.envelopes.ready === true);
</script>

<template>
    <TutorialBody topic="envelopes" :step-count="4">
        <template #example>
            <div class="rounded-xl border bg-card p-4">
                <StarterEnvelopeChips
                    :mode="readOnly || journey === null ? 'static' : 'link'"
                    :existing-names="journey ? ownedNames : []"
                />
            </div>
        </template>
    </TutorialBody>

    <TryItNow
        topic="envelopes"
        :text="
            $t(
                done
                    ? 'help.envelopes.challenge.done'
                    : 'help.envelopes.challenge.text',
            )
        "
        :done="done"
        :read-only="readOnly"
        page-href="/envelopes"
        :cta="{
            label: $t('help.envelopes.challenge.cta'),
            href: journey
                ? stageHref('envelopes', journey)
                : '/envelopes?new=revenue',
        }"
        :next="{
            label: $t('help.common.nextGuide', {
                title: $t('help.ledgers.title'),
            }),
            href: '/help/ledgers',
        }"
    >
        <EnvelopeSlotMeter
            v-if="journey"
            :revenue="journey.envelopes.revenue"
            :expense="journey.envelopes.expense"
        />
    </TryItNow>
</template>
