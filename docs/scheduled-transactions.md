# Scheduled transactions

## Implementation status

[Issue #15](https://github.com/mind2soft/prospera/issues/15) was delivered
incrementally. **The recurrence resolver, encrypted storage, owner-only
definition API, the owner-only schedules drawer on the Envelopes page, the
daily payment reminders (`schedules:remind`), the daily schedule
notifications (`schedules:notify`, issue
[#162](https://github.com/mind2soft/prospera/issues/162)) and the
notify-only refactor of issue
[#161](https://github.com/mind2soft/prospera/issues/161) — schedules are
definitions that only notify, never record — are implemented.**

## Calendar rules (implemented)

`App\Services\Schedules\ScheduleRule` is an immutable, validated value object
containing only recurrence fields, not amounts, ownership, or permissions:

| Field | Rule |
| --- | --- |
| `period` | `once`, `weekly`, `biweekly`, `monthly`, or `yearly` |
| `startDate` | Required ISO `YYYY-MM-DD`, first eligible date |
| `endDate` | Optional inclusive ISO date, on/after `startDate` |
| `weekdays` | Required for weekly/biweekly only; one or more ISO weekdays (Mon = 1, Sun = 7), deduplicated and sorted |
| `dayOfMonth` | Required for monthly/yearly only; integer 1–31 |
| `month` | Required for yearly only; integer 1–12 |

Unused fields must be empty (`[]` for weekdays, `null` for day/month).
Invalid periods, dates, bounds, or period-specific fields throw
`InvalidArgumentException`. Dates must be real Gregorian calendar dates
in years 0001–9999; relative dates, timestamps and overflowing dates are not
accepted.

`ScheduleOccurrenceResolver::resolve($rule, $from, $to)` returns unique,
chronologically sorted ISO dates in the **inclusive intersection** of the
query window and the rule bounds. The query requires valid ISO dates and
`from <= to`. Disjoint windows return `[]`.

- **Once:** exactly `startDate`.
- **Weekly:** each selected weekday on/after `startDate`, every seven days.
- **Biweekly:** each selected weekday's first occurrence on/after
  `startDate`, then every 14 days. Equivalently, the first occurrence anchors
  a seven-day active window followed by seven inactive days. This does not
  use ISO week parity or restart at a query/year boundary. For example,
  starting Wed 2026-03-04 with Mon + Thu selected gives Mar 5, 9, 19, 23
  (not Mar 5, 16, 19). A later query keeps those same anchors.
- **Monthly:** `dayOfMonth` in each eligible month, clamped to that month's
  last day. Day 31 gives Jan 31, Feb 28/29, Mar 31, Apr 30: clamping never
  changes subsequent months' requested day.
- **Yearly:** `month` + `dayOfMonth`, with the same clamping. Feb 29 becomes
  Feb 28 in non-leap years and returns to Feb 29 in leap years.

Dates are calendar labels, not instants. UTC midnight is used internally only
as a stable arithmetic container; no timezone conversion or current-clock
lookup occurs. Consumers act on the dates themselves: the daily runs resolve
occurrences and claim them per date.

The resolver jumps by recurrence intervals, not every elapsed day since the
schedule began. Callers should use bounded windows such as one reminder
lead. Resolving consecutive, non-overlapping windows produces the same
occurrences as resolving their combined window, allowing deterministic
catch-up after downtime. Notification and reminder idempotency is **not**
resolver-level: the claim tables below enforce it with unique indexes.

```php
use App\Services\Schedules\ScheduleOccurrenceResolver;
use App\Services\Schedules\ScheduleRule;

$rule = new ScheduleRule('monthly', '2026-01-01', dayOfMonth: 31);
$dates = (new ScheduleOccurrenceResolver)->resolve($rule, '2026-02-01', '2026-03-31');
// ['2026-02-28', '2026-03-31']
```

## Encrypted storage (implemented)

`EnvelopeSchedule` persists the recurrence fields above using snake_case
column names, with `envelope_id`, `amount`, nullable `reminder_days` with its
`reminder_unit` (`day`, also for legacy nulls, or `month`),
timestamps, and `deleted_at`. `weekdays` is JSON (empty for non-weekly rules).
`start_date`/`end_date` stay ISO date strings, not timestamps. `rule()` adapts
the model directly to the tested recurrence resolver.

- `amount` is a **signed integer in minor units**: `-12345` means an expense
  of 123.45 currency units. Unlike `Transaction::amount`, this internal model
  does not convert currency units to/from minor units. The definition API
  accepts an integer minor-unit magnitude and signs it from the envelope's
  direction. A future UI must convert human currency input exactly once.
  Fractional minor-unit values are rejected; zero is allowed.
- Amounts use the existing AES-256-GCM format and guarded Eloquent writes.
  The AAD binds the envelope key scope/id, table/column, and start date.
  Moving a schedule to another envelope is forbidden; changing its start
  date requires assigning its amount in the same save. The amount is hidden
  from default array/JSON serialization; the API's explicit owner-authorized
  serializer exposes it only after locking and rechecking ownership.
- Schedule amounts use **envelope-scoped data keys**, not a default or
  arbitrarily selected financial profile's keys. An envelope can span several
  profiles; changing/deleting a profile or transferring the envelope must not
  strand its schedules. See [key lifecycle](encryption.md#envelope-scoped-keys).
- The first schedule save creates its envelope's key lazily in the same
  transaction; no key is created merely by creating an envelope. A missing
  key for an existing schedule fails closed instead of creating a replacement.
- Saves validate recurrence fields, reminder lead times (null, or with the
  `day` unit 0–366 `EnvelopeSchedule::MAX_REMINDER_DAYS`, with the `month`
  unit 0–12 `EnvelopeSchedule::MAX_REMINDER_MONTHS`),
  and amount sign, including `saveQuietly`/eventless saves. HTTP validation,
  authorization and resource serialization are implemented separately at the
  API boundary. Numeric day/month/reminder fields must be integers, not
  floats or numeric strings, at this internal boundary.
- Writers lock the envelope before schedules/keys, serializing first-key
  creation, direction changes, deletion, and key rotation. Active schedules
  block explicit envelope deletion and direction changes. Deleted schedules
  are purged before an otherwise valid direction change; envelope/account
  deletion cascades schedule and key rows. Profile membership alone never
  makes a schedule profile-owned. Ownership follows the envelope.
- Schedules are soft-deleted and included in amount-key rotation, pruning,
  and verification. Schedules never record transactions, so there are no
  generated rows to keep consistent (see
  [Notify-only](#notify-only-implemented)).

## Definition API (implemented)

All endpoints live in the session-authenticated, verified-email **web**
middleware group, including CSRF protection for writes. The envelope owner
alone may list or mutate schedule definitions. A visible envelope's profile
co-members/referencing-profile members receive **403**, even with an envelope
viewer/contributor grant; outsiders and stale grantees without a current
profile relationship receive **404**. Nested bindings reject schedules of
another envelope and exclude soft-deleted schedules.

| Method | Path | Response |
| --- | --- | --- |
| `GET` | `/api/envelopes/{envelope}/schedules` | `200 { schedules: [...], meta: { current_page, last_page, per_page, total } }` |
| `POST` | `/api/envelopes/{envelope}/schedules` | `201 { schedule: ... }` |
| `PATCH` | `/api/envelopes/{envelope}/schedules/{schedule}` | `200 { schedule: ... }` |
| `DELETE` | `/api/envelopes/{envelope}/schedules/{schedule}` | `204`, soft-deletes the definition |

Writes accept JSON. Required create fields: `period`, `start_date`, `amount`.
The **input** `amount` is a nonnegative integer minor-unit magnitude, capped
at 99,999,999,999 (the same maximum currency value as manual transactions).
The **output** `amount` is signed by the envelope direction and still in
minor units. For example, POST `amount: 12345` on an expense envelope returns
`amount: -12345`, representing a 123.45 expense. Numeric strings, booleans,
fractional minor units, and negative magnitudes are rejected. Ownership and
storage metadata (`id`, `envelope_id`, `profile_id`, `user_id`, `deleted_at`,
`created_at`, `updated_at`) must not be supplied, even as null.

The app sends the active `profile` ID (a query parameter for GET, a JSON
field for POST/PATCH). The envelope owner must also be a member of that
profile. Reads return its encrypted amount if present; a newly referenced
profile starts with the same numeric value as the envelope template. On
create, that number initializes both the template and the selected profile.
An amount edit updates only that profile, while recurrence and reminder edits
still affect every profile using the envelope. A write without `profile`
may set the template only on an unshared, unconverted envelope and cannot
replace a scoped amount. Stale or ambiguous amount writes receive `428`.

The migration creates a profile amount for every existing schedule/envelope
reference in budgets or ledger history, including closed and soft-deleted
rows. It does not clone schedule IDs: the scoped amount refers to the
original recurrence. A currency conversion modifies that profile's amount
only, including when a profile-specific value had not yet been saved for a
referenced schedule.

Recurrence fields follow the canonical rules above. The API requires unique
integer ISO weekdays in a JSON list; the model/resolver also normalize their
order. End dates are inclusive and may not precede the start date.
`reminder_days` may be null (no reminder) or, with the `reminder_unit`
(`day`, the legacy default, or `month`), 0–366 days or 0–12 months before
the occurrence (see [Payment reminders](#payment-reminders)). Unused
weekday/day/month fields must be empty/null.

PATCH accepts partial definitions and validates the merged result against
the **fresh locked row**, not stale route-bound data. When the period changes,
omitted fields that are no longer relevant are cleared automatically;
explicitly supplied irrelevant fields still cause 422. For example, changing
monthly → weekly with `weekdays: [1, 4]` clears the old `day_of_month`.
Changing the start date explicitly re-binds the existing encrypted template
without changing its value. Profile amounts are bound to the schedule ID,
not its date. Metadata-only changes leave ciphertext unchanged.
An empty PATCH is a no-op.

Responses expose the recurrence fields, signed minor-unit amount, timestamps
and `next_occurrences`. `next_occurrences` holds at most **five**
upcoming ISO dates, inclusive of today. Optional IANA `timezone` on GET/POST/PATCH chooses the requesting
owner's calendar day; without it the application timezone (UTC) applies,
matching [LocalCalendar](budget.md). Dates themselves are never shifted.
The preview uses the canonical resolver over a bounded period-specific
window (35/70 days, five months, or five years), starting no earlier than the
schedule start; distant future schedules and year 9999 are supported.

GET is id-ordered and paginated (`page`, default 1; `per_page`, default 50,
maximum 100). A composite `(envelope_id, id)` index supports scoped listing
and key maintenance. Authorization occurs before validation, is rechecked
under the envelope row lock, and precedes amount decryption. Reads take a
shared envelope lock; writes take an exclusive envelope lock before schedule
rows, consistently with key rotation and envelope lifecycle operations.

Schedules never record ledger rows (see [Notify-only](#notify-only-implemented)):
create and update touch definitions only, and DELETE soft-deletes the
definition in the same database transaction. Reminders and notifications
follow the stored `reminder_days` on the next daily
[reminder run](#payment-reminders) / [notification run](#schedule-notifications-implemented).
The Envelopes page drawer below is the UI
entry point.

## Notify-only (implemented)

Issue [#161](https://github.com/mind2soft/prospera/issues/161) made
schedules **definitions that only notify**: no code path writes, changes or
deletes ledger rows from a schedule. Every ledger row is a manual
transaction a user entered — the owner records each payment themselves, and
the daily runs below tell them what is coming and what passed.

### The data migration

The one-time migration
`2026_12_21_000001_remove_scheduled_ledger_concept` cleans the old
auto-recording history at deployment, inside a single transaction:

- **Future rows are deleted** — every auto-recorded row whose `event_at` is
  later than the execution-time now, **without exception**: pending
  deletions included (the query builder bypasses the soft-delete scope).
- **Past rows are converted** — every auto-recorded row at or before now
  becomes a manual transaction as if the envelope owner had entered it:
  attributed to the envelope owner (`user_id`), amount and date untouched,
  and stamped with the note **"legacy scheduled record"** (encrypted at
  rest; the migration proves the round trip before writing). A row whose
  envelope has no existing owner gets no attribution (`user_id` null) — the
  satisfaction job never counts such rows.
- **Provenance leaves** — the `schedule_id` column goes with its
  `(ledger_id, schedule_id, event_at)` unique index, its index and its
  restrictive FK.

`tests/Feature/RemoveScheduledLedgerConceptMigrationTest.php` covers the
delete/convert rules and the boundary.

### What left with the concept

- The reconciliation pipeline is gone: no `ScheduleReconciler`, no
  `ReconcileScheduleLedgers` / `ReconcileLedgerSchedules` jobs, no daily
  `schedules:sync`, and no budget-publish or ledger create/reopen triggers.
- The ledger schema carries no schedule provenance, and the API and UI
  expose no generated-row concept: no `scheduled` flag, no **Scheduled**
  badge, no "System" author, and no carve-outs in deletion, batch updates,
  note suggestions or permissions — every row is an ordinary manual
  transaction.
- Schedule deletion (`App\Services\Schedules\ScheduleDeletion`) is a
  soft-delete only: the envelope lock serializes concurrent envelope
  changes, ownership is rechecked on the fresh locked row, and no ledger
  rows are touched.
- The envelope-limit check remains **per manual recording**
  (`CheckEnvelopeLimit`, dispatched after commit from the recording
  endpoint); the reconciliation-driven group variant is gone. See
  [notifications](notifications.md).

## UI (implemented)

On the Envelopes page, the envelope menu (shown to the **owner** only) has a
**Schedules** item opening a right drawer
(`resources/js/components/schedules/ScheduleDrawer.vue`). Contributors and
viewers never get the item; the API refuses them anyway.

- **List** — view-only rows, each with a localized summary built by
  `resources/js/lib/schedule.ts` (`describeSchedule`): the rule ("Bi-weekly
  on Mon and Thu", "Monthly on day 31 (or the last day of shorter months)"),
  the bounds ("From Mar 1, 2026" / "From … to …"), the reminder ("No
  reminder", "Remind on the day", "Remind 3 days before", "Remind 1 month
  before", pluralized) and the
  API's next dates. Dates, weekday/month names, lists and numbers use the
  active locale's `Intl` formatters. The amount is shown with `Currency.vue`
  in the active profile's currency (minor units ÷ 100, display only).
  Schedule definitions and edits remain envelope-wide; switching profiles
  does not convert the shared amount. Edit and delete icon buttons, an **Add schedule** button and
  an empty state complete the drawer; load errors offer a retry.
- **Dialog** (`ScheduleDialog.vue`) — amount, repeat period, start (or the
  one-off date), optional end date, weekday toggles (weekly/bi-weekly),
  day of month (monthly/yearly), month (yearly), and a reminder select
  (None / Same day / 1–3 days / 1 week / 2 weeks / 1 month before, plus a
  free "Days before" input for any other lead time — also how pre-#117
  schedules without a preset keep editing). Only the fields of the chosen
  period are shown and sent; the others are sent empty. The weekday, day of
  month and month default from the start date until the user sets them (or
  the edited schedule defines them). The typed amount is
  converted to integer minor units from its digits (never by float
  multiplication) and sent unsigned: the server signs it. Client validation
  mirrors the server rules; server `422` messages are shown on their fields
  (`weekdays.N` → weekdays). Editing is dialog-only (no in-place editing).
- Every read and write goes through TanStack Vue Query
  (`resources/js/composables/scheduleQueries.ts`). Writes refresh the
  envelope's schedule list — schedules never record ledger rows, so no
  ledger report or dashboard figure can change underneath a definition edit.
- All copy lives under `envelopes.schedules`
  (`resources/js/locales/{en,fr}/envelopes.json`).
- `e2e/schedules.spec.ts` covers create → edit → delete of the definition
  alone: the ledger stays untouched throughout.

## Payment reminders

`php artisan schedules:remind` (`App\Console\Commands\SendScheduleReminders`)
runs daily (`->daily()->withoutOverlapping()->onOneServer()`) and queues
[`App\Mail\PaymentReminder`](../app/Mail/PaymentReminder.php) emails, gated
by the **Payment reminders** toggle ([notifications](notifications.md)).

### When

Each active (not soft-deleted) schedule with a non-null `reminder_days` `n`
reminds every occurrence `D` with `D − lead ≤ today ≤ D`, where the lead is
`n` days (unit `day`, the legacy default) or `n` calendar months (unit
`month`). `n = 0` reminds on the day itself. Occurrences come from the
canonical resolver over the window `[today, today + lead]` (the application
calendar day, UTC, like `ledgers:notify-expired`). Schedules with a null
`reminder_days` and soft-deleted schedules get none. The window math lives
in `App\Services\Schedules\ScheduleReminderWindow::upcoming` — extracted
with [#162](https://github.com/mind2soft/prospera/issues/162) and shared
with the daily [schedule notifications](#schedule-notifications-implemented),
so both runs act on exactly the same occurrences.

- **Calendar-month leads.** The `month` unit uses calendar-month arithmetic,
  never a fixed number of days: an occurrence `D` is reminded from
  `D − n months`, computed with `subMonthsNoOverflow`. When that calendar day
  does not exist, the window opens on the **last day of the shorter month** —
  July 31 is reminded from June 30, March 31 from February 28 (or 29). The
  run resolves occurrences past the window's far edge and keeps exactly those
  whose clamped reminder start date has arrived.
- **Catch-up, never late.** A run missed during downtime is caught up by the
  next run while the occurrence is still today or later. An occurrence that
  has already passed is **skipped, not sent late**: a reminder after the
  fact is noise rather than a warning.
- **Bounded lead.** `reminder_days` is validated to at most 366 days or 12
  months (`EnvelopeSchedule::MAX_REMINDER_DAYS` / `MAX_REMINDER_MONTHS`,
  mirrored by `MAX_REMINDER_DAYS` in `resources/js/lib/schedule.ts`; the
  month bound needs no frontend mirror — the month lead is a fixed one-month
  preset and the free input is day-only) by the API and the model, so a
  run's window never spans more than a year.
- Reminding depends only on the recurrence definition: every occurrence of
  the rule is reminded, whatever the budget coverage is — an occurrence in
  a month without a published budget yet (e.g. the 1st of next month,
  reminded three days before) is still reminded.

### Once per occurrence and recipient

`schedule_reminders` holds one row per (schedule, occurrence date,
recipient), with a unique index that **is** the atomic claim. The row is
inserted (`insertOrIgnore`) and the mail queued in the same transaction —
the `database` queue commits them together — so re-runs, overlapping runs,
job retries and catch-up never double-send. Users filtered out at dispatch
(unverified, toggle off) are not claimed: re-enabling reminders before the
occurrence still reminds them.

The claim is keyed on the date. An edit that moves an occurrence re-arms the
reminder for the **new date only**; a reminder already queued for the old
date no longer matches the schedule and is suppressed at send time. Rows
cascade with their schedule (hard deletion only — soft-deleted schedules
keep them) and with the recipient's account. Each run first prunes the
claims of occurrences before today: those dates are never reminded again,
so the table only holds claims that still prevent a double send.

### Recipients

The envelope **owner** plus every member of the **profiles referencing the
envelope** — the profiles with a published budget assigning it
(`Budget::publishedAssigning`), i.e. the profiles whose ledgers the envelope
feeds. Draft-only assignments do not count.
Recipients are deduplicated (one email per user per occurrence, however many
profiles they share), **verified only**, and **re-resolved at send time**: a
member who left the profile, or a profile whose budgets no longer assign the
envelope, gets nothing.

### Send time

The mailable carries IDs only (schedule id, occurrence date, recipient id) —
no name, address or amount rides in the (encrypted) queue payload. At send
time it re-checks that the schedule still exists, is not soft-deleted, still
has a reminder and still occurs on that date, that the date has not passed,
that the recipient is still eligible (above) and verified, and the
`User::wantsNotification(NotificationSettings::PAYMENT_REMINDERS)` gate
(master and per-type).

- **Amount masking.** The recipient's envelope permission is resolved at
  send time. Below `viewer` (`none`, metadata-only profile members) the email
  shows the envelope name and the date only — no amount line at all.
- **Amount.** Shown positive in the profile currency only when exactly one
  of the recipient's profiles has a published assignment for the envelope.
  Otherwise the reminder gives the name and date only, even if several
  profiles use the same currency. The server decrypts the matched profile's
  amount (or its template default) only after the permission and profile
  checks; SQL does not compute on encrypted amounts.
- **Localization.** Subject and plain-text body follow `users.locale`
  (fallback `en`), from `lang/{en,fr}/mail.php` (`payment_reminder`). The
  text view prints with `{!! !!}` (no `&amp;`) and ends with the "Manage your
  notifications" link to Settings → Notifications.

## Schedule notifications (implemented)

[Issue #162](https://github.com/mind2soft/prospera/issues/162) turns the
same occurrences into **notification-center** rows
([notifications](notifications.md)): the envelope **owner** alone learns —
in their bell, plus the generic heads-up email gated on the
**announcements** toggle — when an occurrence is upcoming and when it
passed unrecorded. A manual recording matching the schedule's amount
**resets** the announcements for that occurrence.

### The daily run

`php artisan schedules:notify`
(`App\Console\Commands\NotifyScheduleOccurrences`) runs daily
(`->daily()->withoutOverlapping()->onOneServer()`) over **every active
schedule**:

- **Upcoming** — occurrences whose reminder window has opened: exactly the
  `schedules:remind` lead math, shared through
  `ScheduleReminderWindow::upcoming`. Schedules with a null
  `reminder_days` have no window and are never upcoming.
- **Passed** — occurrences in `[today − 31 days, yesterday]`
  (`ScheduleReminderWindow::PASSED_LOOKBACK_DAYS`): every schedule, with
  or without a reminder. The window is longer than one day to catch
  occurrences missed during scheduler downtime; an occurrence due **today**
  is still upcoming, never passed.

The run iterates schedules in chunks (`chunkById(200)`, envelope
eager-loaded), reports and continues past a failing schedule, and exits
non-zero when any schedule failed. It never reads transactions — the
satisfaction job below is the only writer of that state.

### State: `schedule_occurrence_notifications`

One row per (schedule, occurrence date) — the unique index **is** the row
identity — with three nullable flags: `upcoming_notified_at` and
`passed_notified_at` (the per-kind claims) and `satisfied_at`. Each claim
is atomic: `insertOrIgnore` wins the row, or an
`UPDATE … WHERE <column> IS NULL AND satisfied_at IS NULL` adopts an
existing row. The center row and the queued heads-up email commit **inside
the claim's transaction** (the `database` queue commits the job row with
the claim), so re-runs, overlapping runs and catch-ups never
double-announce, and a rolled-back run leaves neither behind. The claim is
keyed on the date: an edit moving an occurrence re-arms only the new date.
Rows cascade with their schedule (hard deletion only — soft-deleted
schedules keep them) and are pruned once older than 45 days — slack beyond
the 31-day lookback, so the prune and the announce order within a run
never matters.

The center row is written for the owner **always**; only the heads-up
email is gated (verified + `announcements` toggle, checked at dispatch and
re-checked at send time — the standard contract). The payload carries the
envelope name and the occurrence date in `isoFormat('LL')` under the
owner's preferred locale (fallback `en`) and nothing else — the `data`
column is plaintext JSON, so no amount ever rides along (see
[encryption](encryption.md)). Actions are app-internal: upcoming →
`/envelopes`, passed → `/ledger`. Copy lives under
`notifications.schedules.{upcoming,passed}.{title,body,action}`
(`resources/js/locales/{en,fr}/notifications.json`).

### Reset: manual recordings satisfy occurrences

Recording a manual transaction dispatches
[`App\Jobs\CheckScheduleSatisfaction`](../app/Jobs/CheckScheduleSatisfaction.php)
**after commit** (ID-only payload; the row is re-loaded and every value
re-resolved at run time, so a transaction deleted before the job ran
simply skips). The job pairs the recording with the schedule's **closest
occurrence** within `[event date − 31 days, event date + 31 days]` — a tie
keeps the earlier date, and one transaction satisfies **at most one**
occurrence — when the recorded magnitude is within

```
max($1, 1% of the scheduled amount)   (inclusive boundary)
```

of the schedule's amount for the recording's ledger profile
(`ProfileScheduleAmounts::read`; a published budget may override the
template default). Comparison happens in PHP in exact minor units — SQL
never computes on encrypted amounts. "Recorded" means **manual**
transactions — after the notify-only refactor every ledger row is one —
with the single exception of authorless rows (`user_id` null: legacy rows
the removal migration converted for envelopes whose owner no longer
exists), which never satisfy. Satisfaction stamps `satisfied_at`, which
suppresses **both** kinds for that (schedule, occurrence): the daily
run's claim update and the announcement both check the flag.

### Since #161: the announcements are the whole story

Schedules never record ledger rows
([Notify-only](#notify-only-implemented)), so a **passed** announcement now
fires exactly when an occurrence went by with no payment recorded for it —
the announcement is the owner's reminder to record the payment, not a
duplicate of an automatic one. Recording a matching manual transaction is
what resets the system's expectation of it (the reset above): once the
occurrence is satisfied, neither kind announces any more, and an occurrence
satisfied before the daily run reaches it is never announced at all.

The recurrence unit suite runs without a database or Laravel boot:

```bash
vendor/bin/phpunit tests/Unit/Schedules
vendor/bin/phpunit tests/Feature/EnvelopeScheduleStorageTest.php tests/Unit/Security
vendor/bin/phpunit tests/Feature/EnvelopeScheduleApiTest.php
php artisan test tests/Feature/PaymentReminderTest.php tests/Feature/ScheduleNotificationTest.php tests/Feature/RemoveScheduledLedgerConceptMigrationTest.php
php artisan test --filter='EnvelopeLimitNotificationTest'
npx vitest run resources/js/lib/schedule.test.ts
TZ=UTC npm run e2e -- e2e/schedule-api.spec.ts e2e/schedules.spec.ts e2e/ledger.spec.ts e2e/notifications.spec.ts e2e/schedule-notifications.spec.ts
```
