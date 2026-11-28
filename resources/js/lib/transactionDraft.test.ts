import { describe, expect, it } from 'vitest';
import type { Transaction } from '@/types';
import {
    isValidTransactionAmount,
    transactionBaseline,
    transactionChanges,
} from './transactionDraft';

function row(overrides: Partial<Transaction> = {}): Transaction {
    return {
        id: 1,
        ledger_id: 2,
        envelope_id: 3,
        scheduled: false,
        name: 'Groceries',
        color: '#334455',
        direction: 'expense',
        amount: -12,
        masked: false,
        note: null,
        event_at: '2026-10-21',
        created_at: '2026-10-21T12:00:00Z',
        user: { id: 1, name: 'Member' },
        ...overrides,
    };
}

describe('transaction edit draft', () => {
    it('prefills a single row and normalizes direction, ISO calendar date and empty notes', () => {
        const expected = {
            envelopeId: 3,
            amount: 12,
            date: '2026-10-21',
            note: '',
        };
        expect(transactionBaseline([row()])).toEqual(expected);
        expect(
            transactionBaseline([
                row(),
                row({ id: 2, note: '', event_at: '2026-10-21T00:00:00Z' }),
            ]),
        ).toEqual(expected);
    });

    it('compares each field across the complete selection, using positive amounts', () => {
        const first = row();
        const second = row({
            id: 2,
            envelope_id: 4,
            amount: 12,
            direction: 'revenue',
            note: 'Oct invoice',
        });
        const group = transactionBaseline([first, second]);
        expect(group).toEqual({
            envelopeId: null,
            amount: 12,
            date: '2026-10-21',
            note: null,
        });
        expect(
            transactionBaseline([
                first,
                second,
                row({ id: 3, amount: -20, event_at: '2026-10-25' }),
            ]),
        ).toEqual({ envelopeId: null, amount: null, date: null, note: null });
    });

    it('omits blanks and unchanged values and sends only changed fields', () => {
        const baseline = transactionBaseline([row({ note: 'Bus trip' })]);
        const draft = {
            envelopeId: 3,
            amount: '12.00',
            date: '',
            note: '   ',
            clearNote: false,
        };
        expect(transactionChanges(baseline, draft)).toEqual({});
        expect(
            transactionChanges(baseline, { ...draft, envelopeId: 5 }),
        ).toEqual({ envelope_id: 5 });
        expect(
            transactionChanges(baseline, {
                ...draft,
                amount: '20.05',
                date: '2026-11-01',
                note: '  Train  ',
            }),
        ).toEqual({ amount: 20.05, event_at: '2026-11-01', note: 'Train' });
        expect(
            transactionChanges(baseline, {
                ...draft,
                note: 'ignored',
                clearNote: true,
            }),
        ).toEqual({ clear_note: true });
    });

    it('does not supply a default for any mixed field', () => {
        const mixed = transactionBaseline([
            row(),
            row({
                amount: -45,
                envelope_id: 7,
                event_at: '2026-10-20',
                note: 'Train',
            }),
        ]);
        const draft = {
            envelopeId: null,
            amount: '',
            date: '',
            note: '',
            clearNote: false,
        };
        expect(transactionChanges(mixed, draft)).toEqual({});
        expect(transactionChanges(mixed, { ...draft, amount: '1.25' })).toEqual(
            { amount: 1.25 },
        );
    });

    it.each(['0', '-1', '2.345', '1000000000', '1e-2', ''])(
        'rejects the amount %j',
        (amount) => {
            expect(isValidTransactionAmount(amount)).toBe(false);
        },
    );
});
