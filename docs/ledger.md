# Ledger

Financial lifecycle and key maintenance use the shared
[root-lock protocol](financial-locking.md); transaction writes remain
ledger-first. The ledger deletion model method acquires that root even for
non-HTTP callers, before permanently deleting active or pending transactions.

A ledger provides a yearly financial record of transactions. Paired with
budgets, it helps adjust expenses so income and spending either balance out,
or yield dividends.

Creating a ledger is part of first-run setup: the profile owner needs at least
one revenue and three expense envelopes first. This does not change the
separate rule that **recording transactions** only requires an envelope and
ledger access; no budget is needed. See [Getting started](onboarding.md) for
the 30-day first-budget checklist and [Budgets](budget.md) for the initial
draft behavior.

## Concepts

- **Ledger** — a yearly financial record spanning a `start_date` → `end_date`
  range, with a **starting balance** (cash, investments, debts) and an
  **open**/**closed** state.
- **Transaction** — a money movement recorded against one of the user's
  envelopes — envelopes are the **only** requirement; budgets are only
  necessary for reporting (see below). Stored in the ledger.
- **Closed ledger** — a ledger that is read-only: transactions can no longer
  be added or deleted. Closed manually via the actions menu (and can be
  re-opened).

## Data Schema

```typescript
type Ledger = {
    id: number; // PK
    profile_id: number; // FK: financial_profiles.id
    name: string; // e.g. "2026"
    start_date: string; // ISO date, e.g. "2026-01-01"
    end_date: string; // ISO date, e.g. "2026-12-31"
    starting_balance: number; // signed: positive = cash/assets, negative = debt
    closed_at: string | null; // ISO date time; null = open
    status: 'open' | 'closed'; // derived from closed_at (serialized enum)
    expired_notified_at: string | null; // server-side only (never serialized): set when the
                        // daily run first detects the ledger past its end date while
                        // open — at most once ever (issue #50, docs/notifications.md)
    created_at: string; // ISO date time
};

type ResourcePermission = 'owner' | 'contributor' | 'viewer';

type LedgerPermission = {
    ledger_id: number; // FK: ledgers.id (table: ledger_permissions)
    user_id: number; // FK: users.id — must be a profile member
    permission: ResourcePermission;
    created_at: string; // ISO date time
    updated_at: string; // ISO date time
};

type Transaction = {
    id: number; // PK
    ledger_id: number; // FK: ledgers.id
    user_id: number; // FK: users.id, nullable with nullOnDelete — who entered the transaction
    envelope_id: number; // FK: envelopes.id
    amount: number; // same number rule as for BudgetEnvelope
    event_at: string; // ISO date time, stored at 00:00:00
    created_at: string; // ISO date time
};

// Server-side only (never serialized): `deleted_at` marks a pending
// deletion, restorable for 3 minutes (see docs/undoable-deletion.md).

// The transaction payload also carries the envelope's display info:
// { name, color, direction } and the entering user's { id, name }
// ("Former member" for deleted users).
```

## Storage Conventions

### Amount sign convention

The user enters a positive transaction amount with up to two decimal places;
the server negates amounts for envelopes with direction `expense`, so
arithmetic works naturally. Revenues are stored positive. Transaction amounts
are encrypted as integer minor units (for example, `12.34` is stored as
`1234`); starting balances remain whole currency units. Display uses the
profile's currency even without a budget. Both are **encrypted
at rest** (see [Encryption at rest](encryption.md)): totals are computed in the
application, never in SQL. Budget assignments continue to use whole currency
units.

An owner changing the profile currency converts starting balances and every
transaction, including closed-ledger and temporarily deleted rows. Closing a
ledger still blocks ordinary edits; converting the whole profile changes
amounts only and preserves dates and authorship.

### Starting balance

The starting balance represents the sum of cash, investments, and debts.
Because the app only accepts positive numbers, the creation form asks for a
positive amount plus a **balance type** selector — `cash` (positive) or
`debt` (negative). In the creation payload `starting_balance` is always sent
**positive**; `starting_balance_type` (`cash` | `debt`) selects the stored
sign — the server negates the amount for `debt`. It is stored at ledger
level and surfaces at closing time and in future dashboards/analytics.

### Allocation reporting

Transactions are **independent of budgets** — no budget is required to
record them, and they never reference one (there is no `budget_id` on
transactions). Since budgets are bound to a month and year (see
[Budget — Budget lifecycle](budget.md#budget-lifecycle)), allocation
reporting simply matches transactions to the **published budget of their
month**: for a displayed month, "remaining allocated" is the envelope's
allocated amount on that month's published budget minus the transactions
recorded against that envelope within the displayed month. Months without
a published budget (or envelopes without an allocation on it) report as
unallocated ("remaining allocated" shows as `—`). Both sides are summed by
the server from the decrypted amounts. Crossing that allocation is what
triggers the **envelope limit exceeded** email
([notifications.md](notifications.md)) — per ledger, on the recording
that crosses.

- Deleting a budget does not affect transactions (data is independent).
- **Envelopes referenced by transactions cannot be deleted.**

### Ledger lifecycle

- Ledgers are scoped to the **current profile** (`profile_id`) and visible to
  the profile's members per resource permissions — members have read-only
  visibility by default (see [Shared Finances](shared-finances.md) and
  [Permissions](#permissions)).
- **Open** ledgers accept transactions as long as the event date falls within
  the ledger's range — **no entry can be entered past the ledger's end date**.
- **Closing** is a manual action (ledger actions menu). Closed ledgers are
  read-only: transactions can no longer be added, edited or deleted. A closed ledger
  can be re-opened.
- **Retention prune** — a ledger is never auto-closed and is **kept for
  7 years after its end date**, then deleted by the daily run
  (`php artisan retention:prune`, issue #61) with all of its transactions,
  pending deletions included — open and closed ledgers alike, shared
  profiles included; no advance notice is sent. Boundaries, exceptions and
  operator cautions: [data retention](retention.md).
- **Expiry notification** — a ledger is never auto-closed, but once an open
  ledger's end date has passed, the daily run
  (`php artisan ledgers:notify-expired`) emails the owner and the profile
  members once, when it first detects it (`ledgers.expired_notified_at`,
  sent at most once per ledger ever; re-opening never re-arms it — see
  [notifications.md](notifications.md)). Ledgers have no update endpoint
  today, so an end date cannot change; **if one is added later, moving the
  end date must clear `expired_notified_at`** so the run re-detects the
  ledger against its new period.
- **Contributor-transaction notification** — a transaction recorded by
  anyone but the ledger owner queues one email to the ledger's current
  owner (resolves ownership transfers at send time), masked per envelope
  permission like the ledger API — see
  [notifications.md](notifications.md).
- **Serialization** — close/reopen and every transaction create, delete and
  restore acquire the ledger's row lock (`SELECT … FOR UPDATE`) first and
  re-read the read-only state under it: a close that commits first rejects
  subsequent writes with the read-only validation error, while a write in
  flight commits before a concurrent close is applied. The documented lock
  order is ledger row (exclusive) → envelope row (shared) → transaction row
  (exclusive). Lifecycle/key-maintenance operations that also require profile
  roots take those first, then prelock all relevant ledger roots in global ID
  order before budget, envelope, or transaction mutations; see
  [financial write serialization](financial-locking.md).
- **Deleting a ledger deletes ALL of its transactions** (cascade), pending
  deletions included. The UI always warns about this.
- **Every transaction is manual** — schedules never record ledger rows (see
  [scheduled transactions](scheduled-transactions.md), issue #161): the
  ledger rows of a scheduled expense are the payments the envelope owner
  records themselves, and the daily schedule runs only
  [notify](scheduled-transactions.md#schedule-notifications-implemented).

### Ownership

The ledger creator is the owner — there is no `owner_id` column on `ledgers`;
ownership is the `'owner'` row in `ledger_permissions`. Ownership can be
transferred from the Share drawer to a profile member; the previous owner
becomes `contributor`. When the owner is removed from the profile or their
account is deleted, the ledger auto-transfers to the profile owner (see
[Shared Finances](shared-finances.md)).

## Permissions

| Permission    | Ledger                                                       | Transactions                                                                                                     |
| ------------- | ------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------- |
| `owner`       | Full control (create, close/reopen, share, transfer, delete) | Can add to `contributor`+ envelopes; can update or delete anyone's eligible entries (see exceptions below) |
| `contributor` | Read-only on the ledger itself (no close/delete)             | Can add to `contributor`+ envelopes; can update or delete **only their own** eligible entries |
| `viewer`      | Read-only                                                    | Read-only (no add, update, or delete) |

- **Profile members can view ledgers by default** (viewer-equivalent), even
  without a permission row.
- **Only the owner can add transactions**, unless a member is explicitly
  granted `contributor` on the ledger — and **everyone**, the ledger owner
  included, may only add transactions to envelopes on which they are
  `contributor`+ (see [Envelope](envelope.md)).
- **Only the profile owner can create ledgers**; collaborators get `403`, and
  non-members (or unknown profiles) get `404`.
- **Transaction deletion** (open ledgers only): the ledger owner can delete
  any transaction; a ledger contributor can delete only their own entries;
  viewers cannot delete. A deletion can be **undone** for 3 minutes, under
  the same rules: the transaction is soft-deleted, then purged (see
  [Undoable deletion](undoable-deletion.md)).
- **Transaction update** (open ledgers only, batch): the ledger owner can
  update any transaction; a ledger contributor can update only their own
  entries; viewers cannot. **Masked rows are not
  editable either**: a row on an envelope the caller lacks envelope-`viewer+`
  permission on fails with `forbidden` — updating or re-assigning it would
  disclose its hidden amount. Updates are **sparse** and **batched**:
  `PATCH /api/ledgers/{ledger}/transactions/batch` applies only the supplied
  shared fields to every requested row (at most 100 per request). A positive
  entered `amount` is stored signed by the effective envelope direction;
  changing the envelope alone preserves each row's positive amount magnitude
  and recomputes the stored sign from the new direction. A blank `note` never
  clears a note — clearing requires the explicit `clear_note` flag.
  Row-specific failures (unknown id, a row of another ledger, a
  pending-deletion row, a masked row, insufficient
  permission) are reported per id with a stable code (`not_found`,
  `forbidden`) and never disclose rows the caller cannot see;
  shared-field failures (malformed amount, unusable envelope, date outside
  the ledger period, closed ledger) reject the whole request without
  changing any row.
- **Amount masking** — transaction rows on envelopes the user lacks
  envelope-`viewer`+ permission on show the envelope's metadata with masked
  amounts (`—`) and masked "remaining allocated"; the server masks them
  (amount `null` + `masked` flag) — raw amounts never reach such clients (see
  [Envelope](envelope.md)). Budget planned amounts are budget data and are
  not masked by envelope permissions.

## API

All endpoints require authentication (session + CSRF). The frontend consumes
them via **TanStack Query** (`@tanstack/vue-query`) — this is an application-wide requirement for server
data fetching.

| Method   | Path                                       | Description                                                                                                                                                                                                                                    |
| -------- | ------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET`    | `/api/ledgers`                             | List ledgers of the given `profile_id` (optional query param; the current profile is tracked client-side) — without it, ledgers of all the caller's profiles (newest first)                                                                    |
| `POST`   | `/api/ledgers`                             | Create a ledger in the current profile (`name`, `start_date`, `end_date`, `starting_balance` — always sent positive, `starting_balance_type` = `cash` \| `debt` selects the stored sign; profile owner only)                                   |
| `DELETE` | `/api/ledgers/{ledger}`                    | Delete the ledger **and all of its transactions** (owner only)                                                                                                                                                                                 |
| `POST`   | `/api/ledgers/{ledger}/close`              | Close the ledger (read-only; owner only)                                                                                                                                                                                                       |
| `POST`   | `/api/ledgers/{ledger}/reopen`             | Re-open a closed ledger (owner only)                                                                                                                                                                                                           |
| `GET`    | `/api/ledgers/{ledger}/transactions`       | Transactions filtered by `from_date` and `to_date` (query params; at most 366 days, `422` on `to_date` otherwise). Rows on envelopes the requester lacks envelope-`viewer`+ permission on are **masked server-side**: `amount: null` + `masked: true` (metadata only — name, color, direction) |
| `POST`   | `/api/ledgers/{ledger}/transactions`       | Add a transaction (`envelope_id`, `amount`, `event_at`, optional `note` of at most 200 characters, encrypted at rest) — ledger owner or contributor, who must also be contributor+ on the target envelope                                      |
| `PATCH`  | `/api/ledgers/{ledger}/transactions/batch` | Batch sparse update of manual transactions: a non-empty, unique `transaction_ids` list (at most 100) plus zero or more of `envelope_id`, positive `amount`, `event_at`, `note` (at most 200 characters) and `clear_note` (mutually exclusive with `note`); omitted fields mean unchanged. Returns one result per requested id in request order — `{ id, status: "updated", transaction }` or `{ id, status: "failed", code }` with a stable code (`not_found`, `forbidden`). Shared-field failures return the standard validation response and change no rows. Same per-row update rules as the deletion (ledger owner: any entry; contributor: own entries); rows on envelopes the caller cannot view, pending-deletion and foreign-ledger rows fail per row without disclosure |
| `GET`    | `/api/ledgers/{ledger}/transaction-notes`  | Note autocomplete: the 10 latest distinct notes on `envelope_id` (query param) across the ledger's profile, newest first; pending-deletion rows excluded. Same rights as recording (`403` for viewers, `422` without contributor+ on the envelope) |
| `PATCH`  | `/api/transactions/{transaction}/note`     | Set or clear (`note: null`) a manual transaction's note (open ledgers only; same rules as the deletion; the envelope must be visible to the caller)                                                                                            |
| `DELETE` | `/api/transactions/{transaction}`          | Delete a transaction (open ledgers only; ledger owner: any transaction; ledger contributor: own entries only; viewer: none). Soft delete: restorable for 3 minutes, then purged ([Undoable deletion](undoable-deletion.md))                    |
| `POST`   | `/api/transactions/{transaction}/restore`  | Undo a deletion within the 3-minute window (same rules as the deletion; authors still need contributor+ on the envelope; `422` past the window or on a closed ledger, `404` once purged)                                                     |
| `GET`    | `/api/ledgers/{ledger}/shares`             | List shares — profile members with their effective permission and an `explicit` flag (`false` = implicit viewer, not revocable)                                                                                                               |
| `POST`   | `/api/ledgers/{ledger}/shares`             | Assign a permission to a **profile member** (`user_id`, `permission` — `owner` is rejected with a validation error; use transfer-ownership)                                                                                                    |
| `PATCH`  | `/api/ledgers/{ledger}/shares/{userId}`    | Change a member's permission (owner only; `owner` is rejected — use transfer-ownership)                                                                                                                                                        |
| `DELETE` | `/api/ledgers/{ledger}/shares/{userId}`    | Revoke a share                                                                                                                                                                                                                                 |
| `POST`   | `/api/ledgers/{ledger}/transfer-ownership` | Transfer ownership to a member (`user_id`); the previous owner becomes `contributor`                                                                                                                                                           |

## User Interface

### Creating a ledger

The user must create a ledger by providing:

- a **starting month and year** (defaults to the current month and year; the
  starting date is always the first day of the selected month),
- an **ending month and year** (defaults to December of the current year; the
  ending date is always the last day of the selected month),
- a **name** (defaults to the full year),
- a **starting balance** with a **cash/debt** selector (amounts are only
  entered as positive numbers; `0` is allowed; see
  [Starting balance](#starting-balance)).

The year selectors offer the current year, the previous seven years, and the
next three years.

The start month cannot be later than the end month. If a selection would make
the range invalid, the other endpoint moves to that month. The API enforces
the first-of-month and last-of-month boundaries as well. Existing ledger
periods are expanded to their containing calendar months during migration;
balances and transactions are not changed.

When a ledger is closed, the profile owner can choose **Create next ledger**
from its actions menu. The new ledger starts on the day after the previous
ledger ends (the first of the following month); that start month and year are
locked. Its suggested end date preserves the previous ledger's inclusive
calendar-month span and lands on the last day of a month, but can be changed
before creation. For example, a 12-month January–December ledger is followed
by another January–December ledger in the next year. A March–September ledger
spans seven calendar months, so its successor defaults to October–April.

### Selector row

Once a ledger is created, a dropdown shows the current and past ledgers with
their states: **Open** or **Closed**. Next to it, like for the budget
interface, an actions menu with:

- **Close / Reopen** — toggles the ledger's read-only state.
- **Create next ledger** — shown for a closed ledger to the profile owner;
  starts a contiguous period with the same suggested calendar-month span (see
  [Creating a ledger](#creating-a-ledger)).
- **Delete** — deletes the ledger (and all of its transactions); asks for
  confirmation.
- **Share** — the unified Google Drive-like drawer (right side, not a dialog)
  listing the profile's members with their effective permission — the owner
  row first, labeled **Owner**; permission changes and ownership transfer,
  with revoke available only for members holding an explicit share row (see
  [Shared Finances](shared-finances.md)).

### Displayed month and transaction date

The previous/next month buttons above the table change only the month shown
in the report. They stop at the ledger's period boundaries. The form has its
own date picker: choosing a date does not change the reported month or the
selected rows. A transaction is shown in the month of its saved date.

The form date defaults to today's local date in Add mode, or the nearest
ledger boundary if today is outside the period. The initial report shows the
month containing that default date. New or changed dates must fall within
the ledger period; they are stored at `00:00:00`.

### Adding and updating transactions

Entering a transaction should be as easy as selecting one of the user's
envelopes and entering an amount — no budget is required. The envelope picker
client-side filters `GET /api/envelopes` (see [Envelope](envelope.md)) to
entries with `permission` `owner` or `contributor`. Enter a positive amount;
the envelope determines the stored sign. Adding an entry in a different month
doesn't move the table; the confirmation includes the date in that case.

With no rows selected, the form adds transactions. Select up to 100 eligible
rows using the table checkboxes to switch it to **Update**. A single row
prefills all fields. With several rows, only shared values are prefilled;
mixed fields start blank (amounts compare by absolute magnitude). A selection
change discards the unsaved draft. Switching ledger or displayed month clears
the selection; editing the form date does not.

Updates send only changed, non-blank values. An entered amount replaces the
magnitude on each selected row. Changing only the envelope preserves those
magnitudes but uses the new envelope's direction. A blank note does not
clear it: tick **Clear notes on selected transactions** to remove the notes
instead. Masked rows and rows the user cannot update have no
selection checkbox. Changing fields other than the envelope does not require
contributor access to the current envelope, but replacing it does.

Submitting **Update** immediately clears the selection and returns to Add
mode. The client refreshes transaction reports (including allocations and
any old/new month membership) and shows success, row-specific failure
reasons, or a request error without assuming the update succeeded. Navigating
away keeps the result summary; the failure details are shown in the month
and ledger where the edit was submitted. If the report refresh fails, the
table offers a retry instead of presenting old data as current.

The table (sorted chronologically ascending) shows:

- the day of the transaction (`event_at`),
- the envelope name (colour-coded chip),
- the amount (positive for revenue, negative for expenses) — **masked** (`—`)
  for envelopes the user lacks envelope-`viewer`+ permission on
  (server-masked; see [Permissions](#permissions)),
- the optional note, available from its amount on hover, focus, or tap,
- the **remaining envelope's allocated budget** — allocated amount on the
  displayed month's published budget minus transactions for that envelope
  within the displayed month — masked (`—`) under the same rule, and also
  `—` when the envelope is unallocated for that month (see
  [Allocation reporting](#allocation-reporting)),
- the user avatar (user name and formatted `created_at` as tooltip) —
  "Former member" for rows without an author: deleted accounts, and the
  unattributable legacy rows the
  [scheduled-ledger migration](scheduled-transactions.md) converted for
  envelopes whose owner no longer exists,
- a delete button to remove the transaction (open ledgers only; the ledger
  owner can delete any transaction, a ledger contributor only their own
  entries). The deletion runs at once, without confirmation; the toast offers
  **Undo** for 30 seconds ([Undoable deletion](undoable-deletion.md)).

### Read-only states

- **Closed ledger** — an amber banner states the ledger is read-only; the
  entry form, row checkboxes, and delete buttons are hidden.
- **No envelopes** — when the user has no envelope they may record against,
  an informational banner states that envelopes are required to record
  transactions, with a link to manage envelopes.
- **Insufficient permission** — members without the right to add transactions
  (viewer, or contributor lacking envelope permission) get the entry form
  hidden with an informational banner.

## UX Conventions

Same as the budget page: reusable shadcn-vue components, Iconify (Material
Symbols) icons, automatic saving, and confirmation before irreversible
changes (ledger deletion). Undoable changes (transaction deletion) run at once
and offer an undo instead ([Undoable deletion](undoable-deletion.md)).
