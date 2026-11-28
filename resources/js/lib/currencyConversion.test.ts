import { describe, expect, it } from 'vitest';
import { normalizeConversionRate } from '@/lib/currencyConversion';

describe('conversion rate input', () => {
    it.each([
        ['1', '1'],
        [' 0,83 ', '0.83'],
        ['0.000000000000000001', '0.000000000000000001'],
        [
            '123456789012345678.123456789012345678',
            '123456789012345678.123456789012345678',
        ],
    ])('preserves exact decimals (%s)', (input, expected) => {
        expect(normalizeConversionRate(input)).toBe(expected);
    });

    it.each([
        '',
        '0',
        '0,00',
        '-1',
        'Infinity',
        '1e-4',
        '1,234.5',
        '0.0000000000000000001',
    ])('rejects invalid rates (%s)', (input) =>
        expect(normalizeConversionRate(input)).toBeNull(),
    );
});
