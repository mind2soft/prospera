<script setup lang="ts">
import { useExampleMoney } from '@/composables/useExampleMoney';
import { EXAMPLES } from '@/lib/helpGuides';

const money = useExampleMoney();
</script>

<template>
    <figure class="grid gap-3 rounded-xl border bg-card p-4 text-sm">
        <figcaption class="font-medium">
            {{ $t('help.budgets.tutorial.example') }}
        </figcaption>
        <dl class="grid gap-3">
            <div v-for="row in EXAMPLES.budget" :key="row.key">
                <dt class="font-medium">
                    {{ $t(`onboarding.starter.expense.${row.key}`) }}
                </dt>
                <dd class="text-muted-foreground">
                    {{
                        $t('help.budgets.tutorial.comparison', {
                            planned: money.format(row.planned),
                            spent: money.format(row.spent),
                        })
                    }}
                    {{
                        $t(
                            row.spent === row.planned
                                ? 'help.budgets.tutorial.at'
                                : row.spent > row.planned
                                  ? 'help.budgets.tutorial.over'
                                  : 'help.budgets.tutorial.under',
                            {
                                amount: money.format(
                                    Math.abs(row.planned - row.spent),
                                ),
                            },
                        )
                    }}
                </dd>
            </div>
        </dl>
    </figure>
</template>
