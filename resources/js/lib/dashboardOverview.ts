import { ApiError, api } from '@/lib/api';
import { data } from '@/routes/data/dashboard';
import { index, save } from '@/routes/data/dashboard/layout';

export const periods = ['1d', '1w', '1m', '3m', '6m', '1y'] as const;
export type Period = (typeof periods)[number];
export const views = {
    summary: ['income', 'expenses', 'net'],
    cash_flow: ['bars', 'line'],
    spending_breakdown: ['bar', 'donut'],
    envelope_trend: ['line', 'bars'],
} as const;
export type WidgetType = keyof typeof views;
export type Direction = 'revenue' | 'expense';
export type Selection =
    | { kind: 'envelope'; envelope_id: number }
    | { kind: 'group'; name: string; envelope_ids: number[] };

export type WidgetConfig = {
    type: WidgetType;
    view_type: (typeof views)[WidgetType][number];
    column_width: number;
    title: string | null;
    budget_overlay: boolean;
    selection: Selection[];
};
export type Widget = { id: string; column_width: number } & (
    | WidgetConfig
    | { status: 'restricted' }
);
export type Layout = {
    layout_id: number;
    revision: number;
    period: Period;
    widgets: Widget[];
};
export type WidgetWrite = { id: string } | (WidgetConfig & { id?: string });
export type DateRange = { from: string; to: string };
export type EnvelopeSeries = {
    id: number;
    name: string;
    direction: Direction;
    amounts_minor: string[];
    allocation_minor?: string;
};
export type Available = { status: 'available'; envelopes: EnvelopeSeries[] };
export type Batch = DateRange & {
    layout_id: number;
    period: Period;
    revision: number;
    currency: string;
    resolution: 'day' | 'week' | 'month';
    buckets: DateRange[];
    widgets: Record<string, Available | { status: 'restricted' }>;
    ledger_boundaries: { starts: string[]; ends: string[] };
};

export function isDashboardAccessRejection(error: unknown): boolean {
    return (
        error instanceof ApiError && [401, 403, 404, 419].includes(error.status)
    );
}

export const overviewApi = {
    layout: (dashboardUserId: number, profileId: number, signal: AbortSignal) =>
        api<Layout>(index(profileId), { signal, dashboardUserId }),
    save: (
        dashboardUserId: number,
        profileId: number,
        layout: Layout,
        period: Period,
        widgets: WidgetWrite[],
    ) =>
        api<Layout>(save(profileId), {
            dashboardUserId,
            profileId,
            body: {
                layout_id: layout.layout_id,
                expected_revision: layout.revision,
                period,
                widgets,
            },
        }),
    batch: (
        dashboardUserId: number,
        profileId: number,
        layout: Layout,
        timezone: string,
        signal: AbortSignal,
    ) =>
        api<Batch>(
            data(profileId, {
                query: {
                    layout_id: layout.layout_id,
                    period: layout.period,
                    revision: layout.revision,
                    timezone,
                },
            }),
            {
                dashboardUserId,
                profileId,
                signal,
            },
        ),
};

/** A newer membership can seed a new row starting at revision 1. */
export function compareLayouts(a: Layout, b: Layout): number {
    return a.layout_id - b.layout_id || a.revision - b.revision;
}

export function selectionIds(item: Selection): number[] {
    return item.kind === 'envelope' ? [item.envelope_id] : item.envelope_ids;
}

export const sum = (values: bigint[]): bigint =>
    values.reduce((total, value) => total + value, 0n);

export function widgetSeries(
    widget: WidgetConfig,
    result: Available,
    bucketCount: number,
) {
    const envelopes = new Map(result.envelopes.map((row) => [row.id, row]));
    return widget.selection.flatMap((item, key) => {
        const rows = selectionIds(item).map((id) => envelopes.get(id));
        const first = rows[0];
        if (!first || rows.some((row) => row === undefined)) {
            return [];
        }
        const amounts = Array.from({ length: bucketCount }, (_, bucket) =>
            sum(rows.map((row) => BigInt(row?.amounts_minor[bucket] ?? '0'))),
        );
        const allocations = rows.flatMap((row) =>
            row?.allocation_minor === undefined
                ? []
                : [BigInt(row.allocation_minor)],
        );
        return [
            {
                key,
                name: item.kind === 'group' ? item.name : first.name,
                direction: first.direction,
                amounts,
                total: sum(amounts),
                allocation: allocations.length ? sum(allocations) : null,
            },
        ];
    });
}

const moneyFormatters = new Map<string, Intl.NumberFormat>();
const fractionFormatters = new Map<string, Intl.NumberFormat>();

/** Format exact hundredths without converting large decimal values to doubles. */
export function overviewMoney(
    amount: bigint,
    currency: string,
    locale: string,
): string {
    const key = `${locale}:${currency}`;
    let formatter = moneyFormatters.get(key);
    if (!formatter) {
        formatter = new Intl.NumberFormat(locale, {
            style: 'currency',
            currency,
            currencyDisplay: 'narrowSymbol',
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
        moneyFormatters.set(key, formatter);
    }
    let fractionFormatter = fractionFormatters.get(locale);
    if (!fractionFormatter) {
        fractionFormatter = new Intl.NumberFormat(locale, {
            minimumIntegerDigits: 2,
            useGrouping: false,
        });
        fractionFormatters.set(locale, fractionFormatter);
    }
    const magnitude = amount < 0n ? -amount : amount;
    const whole = magnitude / 100n;
    const cents = fractionFormatter.format(magnitude % 100n);
    // A negative zero whole part keeps the locale's sign for amounts below 1.
    const signedWhole = amount < 0n ? (whole === 0n ? -0 : -whole) : whole;
    return formatter
        .formatToParts(signedWhole)
        .map((part) => (part.type === 'fraction' ? cents : part.value))
        .join('');
}
