import type { TransactionChanges } from '@/lib/ledgerApi';
import type { Transaction } from '@/types';

/** null means mixed (or no selection); an empty note is a common value. */
export function transactionBaseline(rows: readonly Transaction[]) {
    function common<T>(read: (row: Transaction) => T): T | null {
        if (rows.length === 0) return null;
        const first = read(rows[0]);
        return rows.every((row) => read(row) === first) ? first : null;
    }

    return {
        envelopeId: common((row) => row.envelope_id),
        amount: common((row) =>
            row.amount === null ? null : Math.abs(row.amount),
        ),
        date: common((row) => row.event_at.slice(0, 10)),
        note: common((row) => row.note?.trim() ?? ''),
    };
}

export function isValidTransactionAmount(value: string): boolean {
    return (
        /^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/.test(value) && Number(value) > 0
    );
}

export function transactionChanges(
    baseline: ReturnType<typeof transactionBaseline>,
    draft: {
        envelopeId: number | null;
        amount: string;
        date: string;
        note: string;
        clearNote: boolean;
    },
): TransactionChanges {
    const note = draft.note.trim();

    return {
        ...(draft.envelopeId !== null &&
        draft.envelopeId !== baseline.envelopeId
            ? { envelope_id: draft.envelopeId }
            : {}),
        ...(isValidTransactionAmount(draft.amount) &&
        Number(draft.amount) !== baseline.amount
            ? { amount: Number(draft.amount) }
            : {}),
        ...(draft.date && draft.date !== baseline.date
            ? { event_at: draft.date }
            : {}),
        ...(draft.clearNote
            ? { clear_note: true as const }
            : note && note !== baseline.note
              ? { note }
              : {}),
    };
}
