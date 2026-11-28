<script setup lang="ts">
import { computed } from 'vue';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { useLocale } from '@/composables/useLocale';
import { formatCalendarDate } from '@/lib/calendar';

const props = defineProps<{
    month: string;
    firstMonth: string;
    lastMonth: string;
}>();
const emit = defineEmits<{ navigate: [step: -1 | 1] }>();
const { locale } = useLocale();
const label = computed(() =>
    formatCalendarDate(props.month, locale.value, {
        month: 'long',
        year: 'numeric',
    }),
);
</script>

<template>
    <fieldset
        class="flex max-w-full items-center gap-2"
        data-testid="transaction-month"
    >
        <legend class="sr-only">{{ $t('ledger.calendar.label') }}</legend>
        <Button
            type="button"
            variant="outline"
            size="icon"
            :disabled="month <= firstMonth"
            :aria-label="$t('ledger.calendar.previousMonth')"
            @click="emit('navigate', -1)"
        >
            <Icon
                name="chevron-left"
                class="size-4 rtl:rotate-180"
                aria-hidden="true"
            />
        </Button>
        <span
            aria-live="polite"
            class="min-w-0 text-center text-sm font-medium"
            >{{
                label
            }}</span
        >
        <Button
            type="button"
            variant="outline"
            size="icon"
            :disabled="month >= lastMonth"
            :aria-label="$t('ledger.calendar.nextMonth')"
            @click="emit('navigate', 1)"
        >
            <Icon
                name="chevron-right"
                class="size-4 rtl:rotate-180"
                aria-hidden="true"
            />
        </Button>
    </fieldset>
</template>
