import { describe, expect, it } from 'vitest';
import {
    type Available,
    overviewMoney,
    type WidgetConfig,
    widgetSeries,
} from '@/lib/dashboardOverview';

describe('dashboard aggregates', () => {
    it('preserves integer precision in bucket and published allocation sums', () => {
        const result: Available = {
            status: 'available',
            envelopes: [
                {
                    id: 1,
                    name: 'Food',
                    direction: 'expense',
                    amounts_minor: ['-9007199254740993', '-1'],
                    allocation_minor: '-1100',
                },
                {
                    id: 2,
                    name: 'Rent',
                    direction: 'expense',
                    amounts_minor: ['-2', '-20'],
                    allocation_minor: '-500',
                },
                {
                    id: 3,
                    name: 'Other',
                    direction: 'expense',
                    amounts_minor: ['-3', '0'],
                },
            ],
        };
        const widget: WidgetConfig = {
            type: 'spending_breakdown',
            view_type: 'bar',
            title: null,
            column_width: 2,
            budget_overlay: true,
            selection: [
                { kind: 'group', name: 'Home', envelope_ids: [1, 2] },
                { kind: 'envelope', envelope_id: 3 },
            ],
        };
        expect(widgetSeries(widget, result, 2)).toEqual([
            {
                key: 0,
                name: 'Home',
                direction: 'expense',
                amounts: [-9007199254740995n, -21n],
                total: -9007199254741016n,
                allocation: -1600n,
            },
            {
                key: 1,
                name: 'Other',
                direction: 'expense',
                amounts: [-3n, 0n],
                total: -3n,
                allocation: null,
            },
        ]);
    });

    it('formats large values and negative cents in the profile currency without coercion', () => {
        expect(overviewMoney(900719925474101699n, 'CAD', 'en-CA')).toBe(
            '$9,007,199,254,741,016.99',
        );
        expect(overviewMoney(-5n, 'EUR', 'en-CA')).toBe('-€0.05');
        expect(overviewMoney(10100n, 'EUR', 'fr-CA')).toBe('101,00\u00a0€');
    });
});
