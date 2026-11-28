<script setup lang="ts">
import { computed } from 'vue';
import { useExampleMoney } from '@/composables/useExampleMoney';
import { useLocale } from '@/composables/useLocale';
import { EXAMPLES } from '@/lib/helpGuides';

const { locale } = useLocale();
const money = useExampleMoney();

const rows = computed(() => {
    const format = new Intl.DateTimeFormat(locale.value, {
        day: 'numeric',
        month: 'long',
        timeZone: 'UTC',
    });
    return EXAMPLES.transactions.map((row) => ({
        ...row,
        name: `onboarding.starter.${row.direction}.${row.key}`,
        date: format.format(
            new Date(Date.UTC(EXAMPLES.year, EXAMPLES.month, row.day)),
        ),
    }));
});
</script>

<template>
    <div class="overflow-hidden rounded-xl border bg-card">
        <table class="w-full table-fixed text-sm">
            <caption
                class="border-b px-4 py-2 text-start text-xs font-medium text-muted-foreground uppercase"
            >
                {{ $t('help.transactions.tutorial.example') }}
            </caption>
            <thead>
                <tr class="border-b text-start">
                    <th scope="col" class="p-2 text-start sm:px-4">
                        {{ $t('help.transactions.tutorial.date') }}
                    </th>
                    <th scope="col" class="p-2 text-start sm:px-4">
                        {{ $t('ledger.form.envelope') }}
                    </th>
                    <th scope="col" class="p-2 text-end sm:px-4">
                        {{ $t('ledger.form.amount') }}
                    </th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <tr v-for="row in rows" :key="row.key">
                    <td class="p-2 text-muted-foreground tabular-nums sm:px-4">
                        {{ row.date }}
                    </td>
                    <td class="p-2 sm:px-4">
                        {{ $t(row.name) }}
                    </td>
                    <td class="p-2 text-end font-medium tabular-nums sm:px-4">
                        <span class="font-currency">{{
                            money.format(row.amount)
                        }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
