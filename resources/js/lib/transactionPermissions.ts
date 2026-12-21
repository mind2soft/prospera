/**
 * Whether the current user may delete a ledger row: the ledger owner, or a
 * contributor for the rows they recorded themselves. The server enforces
 * the same rules (docs/ledger.md).
 */
export function canDeleteTransaction(
    transaction: { user: { id: number | null } },
    permission: string | null,
    currentUserId: number,
    open: boolean,
): boolean {
    if (!open) return false;
    return (
        permission === 'owner' ||
        (permission === 'contributor' &&
            transaction.user.id !== null &&
            transaction.user.id === currentUserId)
    );
}

export function canUpdateTransaction(
    transaction: Parameters<typeof canDeleteTransaction>[0] & {
        masked: boolean;
    },
    permission: string | null,
    currentUserId: number,
    open: boolean,
): boolean {
    return (
        !transaction.masked &&
        canDeleteTransaction(transaction, permission, currentUserId, open)
    );
}
