// ---- Shared finances (docs/shared-finances.md) -----------------------------

export type ResourcePermission = 'owner' | 'contributor' | 'viewer';

/** Envelopes add "none" (metadata-only visibility). */
export type EnvelopePermission = ResourcePermission | 'none';

export type FinancialProfile = {
    id: number;
    name: string;
    currency: string;
    currency_revision: number;
    is_owner: boolean;
    /** The caller's default membership flag — exactly one per user. */
    is_default: boolean;
};

export type ProfileMember = {
    id: number;
    name: string;
    email: string;
    is_owner: boolean;
    joined_at: string; // ISO date time
};

export type ProfileInvite = {
    id: number;
    email: string;
    role: string; // the role granted on acceptance — only 'collaborator' today
    awaiting_verification: boolean; // reserved by a registration pending email verification
    expires_at: string; // ISO date time
};

/** Invite context passed to the Register page via Fortify view composition. */
export type InviteContext = {
    profile: string;
    inviter: string;
    email: string;
    role: string;
};

/**
 * A profile member with their effective permission on a resource
 * (implicit viewer for members without an explicit share row). `explicit`
 * is false for those implicit viewers — they have no share row and cannot
 * be revoked.
 */
export type ResourceMember = {
    user_id: number;
    name: string;
    email: string;
    permission: ResourcePermission;
    explicit: boolean;
};

// ---- Envelope (docs/envelope.md) -----------------------------------------

export type Envelope = {
    id: number;
    name: string;
    direction: 'expense' | 'revenue';
    color: string;
    permission: EnvelopePermission;
};

// ---- Schedules (docs/scheduled-transactions.md) ----------------------------

export type SchedulePeriod =
    'once' | 'weekly' | 'biweekly' | 'monthly' | 'yearly';

export type EnvelopeSchedule = {
    id: number;
    envelope_id: number;
    /** Signed by the envelope direction, in integer minor units (-12345 = 123.45 expense). */
    amount: number;
    period: SchedulePeriod;
    start_date: string; // ISO date
    end_date: string | null; // inclusive ISO date
    weekdays: number[]; // ISO weekdays, Mon = 1 … Sun = 7
    day_of_month: number | null;
    month: number | null;
    /** null = no reminder, 0 = same day, n = n units before. */
    reminder_days: number | null;
    /** The unit of `reminder_days`; null (legacy) counts days. */
    reminder_unit: 'day' | 'month' | null;
    created_at: string | null;
    updated_at: string | null;
    /** At most five upcoming ISO dates, today included. */
    next_occurrences: string[];
};

// ---- Budget (docs/budget.md) -----------------------------------------------

export type BudgetEnvelopeType = 'fixed' | 'variable';

export type Budget = {
    id: number;
    profile_id: number;
    effective_year: number;
    effective_month: number;
    published_at: string | null;
    created_at: string;
    permission: ResourcePermission;
};

export type BudgetEnvelope = {
    envelope_id: number;
    name: string;
    color: string;
    direction: 'expense' | 'revenue';
    amount: number; // signed: positive for revenue, negative for expense
    type: BudgetEnvelopeType;
    /** Bumped on every update; edits PATCH the value they were made against. */
    revision: number;
};

export type BudgetDetail = Budget & {
    envelopes: BudgetEnvelope[];
    shares: ResourceMember[];
};

// ---- Ledger (docs/ledger.md) -----------------------------------------------

export type LedgerStatus = 'open' | 'closed';

export type Ledger = {
    id: number;
    profile_id: number;
    name: string;
    start_date: string; // ISO date, e.g. "2026-01-01"
    end_date: string; // ISO date
    starting_balance: number; // signed: positive = cash/assets, negative = debt
    closed_at: string | null;
    status: LedgerStatus;
    created_at: string;
    permission: ResourcePermission;
};

export type Transaction = {
    id: number;
    ledger_id: number;
    envelope_id: number;
    name: string; // envelope name
    color: string;
    direction: 'expense' | 'revenue';
    /** null + masked: true when the envelope is metadata-only for the user. */
    amount: number | null; // signed currency units, up to two decimal places
    masked: boolean;
    /** Optional user-authored context; null when absent or masked. */
    note: string | null;
    event_at: string; // ISO date "2026-10-15" (stored at 00:00:00)
    created_at: string;
    /** Allocated amount minus transactions for the month (null when masked or unallocated). */
    remaining_allocated?: number | null;
    /** id is null for deleted users ("Former member"). */
    user: { id: number | null; name: string };
};
