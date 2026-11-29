<script setup lang="ts">
import { computed, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import { useLocale } from '@/composables/useLocale';
import { formatCalendarDate } from '@/lib/calendar';
import {
    type Available,
    type Batch,
    overviewMoney,
    sum,
    type WidgetConfig,
    widgetSeries,
} from '@/lib/dashboardOverview';

const props = defineProps<{
    widget: WidgetConfig;
    result: Available;
    batch: Batch;
}>();
const { t } = useI18n();
const { locale } = useLocale();
const labelId = useId();
const money = (amount: bigint) =>
    overviewMoney(amount, props.batch.currency, locale.value);
const magnitude = (amount: bigint) => (amount < 0n ? -amount : amount);
const series = computed(() =>
    widgetSeries(props.widget, props.result, props.batch.buckets.length),
);
const income = computed(() =>
    sum(
        series.value
            .filter((row) => row.direction === 'revenue')
            .map((row) => row.total),
    ),
);
const expenses = computed(() =>
    sum(
        series.value
            .filter((row) => row.direction === 'expense')
            .map((row) => row.total),
    ),
);
const metric = computed(() =>
    props.widget.view_type === 'income'
        ? income.value
        : props.widget.view_type === 'expenses'
          ? -expenses.value
          : income.value + expenses.value,
);
const ranked = computed(() =>
    [...series.value].sort((a, b) =>
        magnitude(a.total) > magnitude(b.total)
            ? -1
            : magnitude(a.total) < magnitude(b.total)
              ? 1
              : a.key - b.key,
    ),
);
const maximum = computed(() =>
    ranked.value.reduce(
        (max, row) =>
            [row.total, row.allocation ?? 0n].reduce((current, value) => {
                if (magnitude(value) > current) return magnitude(value);
                return current;
            }, max),
        0n,
    ),
);
const totalSpending = computed(() =>
    sum(ranked.value.map((row) => magnitude(row.total))),
);
const ratio = (value: bigint, total: bigint) =>
    total === 0n ? 0 : Number(value) / Number(total);
const palette = [
    'var(--chart-1)',
    'var(--chart-2)',
    'var(--chart-3)',
    'var(--chart-4)',
    'var(--chart-5)',
    'var(--chart-expense)',
];
const color = (index: number) => palette[index % palette.length];
const slices = computed(() => {
    let offset = 0;
    return ranked.value.map((row) => {
        const size = ratio(magnitude(row.total), totalSpending.value) * 100;
        const slice = { offset, size };
        offset += size;
        return slice;
    });
});

const timeline = computed(() =>
    props.widget.type !== 'cash_flow'
        ? series.value
        : (['revenue', 'expense'] as const).map((direction, key) => ({
              key,
              direction,
              name: t(`dashboard.overview.direction.${direction}`),
              amounts: props.batch.buckets.map((_, bucket) =>
                  sum(
                      series.value
                          .filter((row) => row.direction === direction)
                          .map((row) => row.amounts[bucket]),
                  ),
              ),
          })),
);
const extent = computed(() => {
    let low = 0n;
    let high = 0n;
    for (const row of timeline.value) {
        for (const amount of row.amounts) {
            if (amount < low) low = amount;
            if (amount > high) high = amount;
        }
    }
    return { low, high };
});
const x = (bucket: number) =>
    ((bucket + 0.5) * 600) / Math.max(1, props.batch.buckets.length);
const y = (amount: bigint) =>
    extent.value.high === extent.value.low
        ? 80
        : 8 +
          144 *
              ratio(
                  extent.value.high - amount,
                  extent.value.high - extent.value.low,
              );
const stroke = (index: number) =>
    props.widget.type === 'cash_flow'
        ? index === 0
            ? 'var(--chart-revenue)'
            : 'var(--chart-expense)'
        : color(index);
const dash = (index: number) =>
    index % 3 === 0 ? undefined : index % 3 === 1 ? '6 3' : '2 3';
const barWidth = computed(() =>
    Math.min(
        30,
        480 /
            (Math.max(1, props.batch.buckets.length) *
                Math.max(1, timeline.value.length)),
    ),
);
const date = (value: string) =>
    formatCalendarDate(value, locale.value, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
const tick = (value: string) =>
    formatCalendarDate(value, locale.value, { month: 'short', day: 'numeric' });
const bucketLabel = (from: string, to: string) =>
    from === to
        ? date(from)
        : t('dashboard.overview.dateBounds', {
              from: date(from),
              to: date(to),
          });
</script>

<template>
    <p
        v-if="widget.type === 'summary' && series.length"
        class="mt-3 font-currency text-2xl leading-tight wrap-break-word tabular-nums"
        :class="metric < 0n ? 'text-destructive' : ''"
    >
        <bdi>{{ money(metric) }}</bdi>
    </p>
    <p v-else-if="!series.length" class="py-5 text-sm text-muted-foreground">
        {{ $t('dashboard.overview.noSelection') }}
    </p>
    <div
        v-else-if="widget.type === 'spending_breakdown'"
        class="space-y-4 pt-3"
    >
        <svg
            v-if="widget.view_type === 'donut' && totalSpending > 0n"
            viewBox="0 0 120 120"
            class="mx-auto size-36 -rotate-90"
            aria-hidden="true"
        >
            <circle
                v-for="(slice, index) in slices"
                :key="index"
                cx="60"
                cy="60"
                r="43"
                fill="none"
                stroke-width="22"
                pathLength="100"
                :stroke="color(index)"
                :stroke-dasharray="`${slice.size} ${100 - slice.size}`"
                :stroke-dashoffset="-slice.offset"
            />
        </svg>
        <ol
            class="max-h-80 space-y-4 overflow-auto"
            :class="
                widget.view_type === 'donut' ? 'list-decimal ps-5' : 'list-none'
            "
        >
            <li
                v-for="(row, index) in ranked"
                :key="row.key"
                class="space-y-1.5 pe-1"
            >
                <div
                    class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 text-sm"
                >
                    <span
                        class="min-w-0 wrap-break-word"
                        :style="
                            widget.view_type === 'donut'
                                ? {
                                      borderInlineStart: `3px solid ${color(index)}`,
                                      paddingInlineStart: '0.35rem',
                                  }
                                : undefined
                        "
                        >{{
                            row.name
                        }}</span
                    >
                    <bdi class="ms-auto font-currency break-all tabular-nums">{{
                        money(magnitude(row.total))
                    }}</bdi>
                </div>
                <div
                    v-if="
                        widget.view_type !== 'donut' && row.allocation !== null
                    "
                    aria-hidden="true"
                    class="h-0.5 overflow-hidden rounded-full bg-muted"
                >
                    <div
                        class="h-full bg-muted-foreground"
                        :style="{
                            width: `${ratio(magnitude(row.allocation), maximum) * 100}%`,
                        }"
                    />
                </div>
                <div
                    v-if="widget.view_type !== 'donut'"
                    aria-hidden="true"
                    class="h-2 overflow-hidden rounded-full bg-muted"
                >
                    <div
                        class="h-full rounded-full bg-chart-expense"
                        :style="{
                            width: `${ratio(magnitude(row.total), maximum) * 100}%`,
                        }"
                    />
                </div>
                <div
                    v-if="row.allocation !== null"
                    class="text-xs text-muted-foreground"
                >
                    {{ $t('dashboard.overview.allocation') }} ·
                    <bdi class="font-currency tabular-nums">{{
                        money(magnitude(row.allocation))
                    }}</bdi>
                </div>
            </li>
        </ol>
    </div>
    <div v-else class="space-y-3 pt-3">
        <div
            v-if="extent.high !== extent.low"
            aria-hidden="true"
            class="flex flex-wrap justify-between gap-2 font-currency text-xs text-muted-foreground tabular-nums"
        >
            <bdi>{{ money(extent.low) }}</bdi
            ><bdi>{{ money(extent.high) }}</bdi>
        </div>
        <svg
            viewBox="0 0 600 160"
            preserveAspectRatio="none"
            class="h-36 w-full"
            aria-hidden="true"
        >
            <line
                x1="0"
                x2="600"
                :y1="y(0n)"
                :y2="y(0n)"
                stroke="var(--border)"
                vector-effect="non-scaling-stroke"
            />
            <template v-for="(row, index) in timeline" :key="row.key">
                <template v-if="widget.view_type === 'line'">
                    <polyline
                        :points="
                            row.amounts
                                .map(
                                    (amount, bucket) =>
                                        `${x(bucket)},${y(amount)}`,
                                )
                                .join(' ')
                        "
                        fill="none"
                        :stroke="stroke(index)"
                        stroke-width="2"
                        :stroke-dasharray="dash(index)"
                        vector-effect="non-scaling-stroke"
                    />
                    <circle
                        v-if="row.amounts.length === 1"
                        :cx="x(0)"
                        :cy="y(row.amounts[0])"
                        r="4"
                        :fill="stroke(index)"
                    />
                </template>
                <rect
                    v-for="(amount, bucket) in widget.view_type === 'bars'
                        ? row.amounts
                        : []"
                    :key="bucket"
                    :x="x(bucket) + (index - timeline.length / 2) * barWidth"
                    :width="barWidth * 0.88"
                    :y="Math.min(y(amount), y(0n))"
                    :height="Math.abs(y(amount) - y(0n))"
                    :fill="stroke(index)"
                />
            </template>
        </svg>
        <div
            aria-hidden="true"
            class="flex justify-between gap-2 text-xs text-muted-foreground"
        >
            <span>{{ tick(batch.from) }}</span
            ><span v-if="batch.to !== batch.from">{{ tick(batch.to) }}</span>
        </div>
        <ul
            v-if="timeline.length <= 6"
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
        >
            <li
                v-for="(row, index) in timeline"
                :key="row.key"
                class="flex min-w-0 items-center gap-1.5"
            >
                <svg class="h-3 w-5 shrink-0" aria-hidden="true">
                    <line
                        x1="0"
                        x2="20"
                        y1="6"
                        y2="6"
                        :stroke="stroke(index)"
                        stroke-width="3"
                        :stroke-dasharray="
                            widget.view_type === 'line'
                                ? dash(index)
                                : undefined
                        "
                    />
                </svg>
                <span class="wrap-break-word"
                    >{{ row.name
                    }}<template v-if="widget.type === 'envelope_trend'">
                        ·
                        {{
                            $t(`dashboard.overview.direction.${row.direction}`)
                        }}</template
                    ></span
                >
            </li>
        </ul>
        <details class="border-t pt-2 text-sm">
            <summary
                :id="labelId"
                class="w-fit cursor-pointer rounded-sm font-medium focus-visible:ring-2 focus-visible:ring-ring"
            >
                {{ $t('dashboard.history.showData') }}
            </summary>
            <section
                :aria-labelledby="labelId"
                :tabindex="0"
                class="mt-2 max-h-72 overflow-auto rounded-md border focus-visible:ring-2 focus-visible:ring-ring"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">
                                {{ $t('dashboard.history.period') }}
                            </th>
                            <th
                                v-for="row in timeline"
                                :key="row.key"
                                scope="col"
                                class="px-3 py-2 text-end"
                            >
                                {{ row.name
                                }}<template
                                    v-if="widget.type === 'envelope_trend'"
                                >
                                    ·
                                    {{
                                        $t(
                                            `dashboard.overview.direction.${row.direction}`,
                                        )
                                    }}</template
                                >
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(bucket, index) in batch.buckets"
                            :key="bucket.from"
                            class="border-t"
                        >
                            <th
                                scope="row"
                                class="px-3 py-2 text-start font-normal whitespace-nowrap"
                            >
                                {{ bucketLabel(bucket.from, bucket.to) }}
                            </th>
                            <td
                                v-for="row in timeline"
                                :key="row.key"
                                class="px-3 py-2 text-end font-currency whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ money(row.amounts[index]) }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </details>
    </div>
</template>
