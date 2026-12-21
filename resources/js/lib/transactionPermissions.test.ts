import { describe, expect, it } from 'vitest';
import {
    canDeleteTransaction,
    canUpdateTransaction,
} from './transactionPermissions';

describe('canUpdateTransaction', () => {
    const own = { masked: false, user: { id: 12 } };

    it('uses the delete policy but never allows masked rows to be edited', () => {
        expect(canUpdateTransaction(own, 'owner', 4, true)).toBe(true);
        expect(canUpdateTransaction(own, 'contributor', 12, true)).toBe(true);
        expect(canUpdateTransaction(own, 'contributor', 4, true)).toBe(false);
        expect(canUpdateTransaction(own, 'viewer', 12, true)).toBe(false);
        expect(canUpdateTransaction(own, 'owner', 12, false)).toBe(false);
        expect(
            canUpdateTransaction({ ...own, masked: true }, 'owner', 12, true),
        ).toBe(false);
    });
});

describe('transaction deletion permissions', () => {
    it('preserves manual-entry permissions and closed-ledger protection', () => {
        const own = { user: { id: 1 } };
        const other = { user: { id: 2 } };
        const former = { user: { id: null } };
        expect(canDeleteTransaction(own, 'owner', 1, true)).toBe(true);
        expect(canDeleteTransaction(other, 'owner', 1, true)).toBe(true);
        expect(canDeleteTransaction(former, 'owner', 1, true)).toBe(true);
        expect(canDeleteTransaction(own, 'contributor', 1, true)).toBe(true);
        expect(canDeleteTransaction(other, 'contributor', 1, true)).toBe(false);
        expect(canDeleteTransaction(former, 'contributor', 1, true)).toBe(
            false,
        );
        expect(canDeleteTransaction(own, 'viewer', 1, true)).toBe(false);
        expect(canDeleteTransaction(own, null, 1, true)).toBe(false);
        expect(canDeleteTransaction(own, 'owner', 1, false)).toBe(false);
        // Every ledger row is a manual entry now: deletion follows the
        // recorder's permissions, with no generated-row carve-out.
        expect(
            canDeleteTransaction({ user: { id: 1 } }, 'owner', 1, true),
        ).toBe(true);
    });
});
