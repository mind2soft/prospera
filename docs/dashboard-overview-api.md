# Financial overview API

This is the backend contract for the customizable dashboard (#126). The
current dashboard continues to use its original widget endpoints. This
migration only creates `dashboard_overviews`; it does not read, reset, or
delete the original configurations or any financial records. The UI cutover,
browser cache, and retirement of the old endpoints are follow-up work.

All routes are authenticated and profile members only (`404` for other
users). Layouts are personal to a `(user, profile)` pair. Successful responses
are private and marked `no-store` for HTTP caches.

| Method | Route under `/api/dashboard/{profile}` | Contract |
| --- | --- | --- |
| GET | `/layout` | Reads `{revision, period, widgets}` in display order. First access seeds five widgets and `1m`; an empty saved layout does not reseed. |
| PUT | `/layout` | Replaces the ordered list using `{expected_revision, period, widgets}`. The revision advances once under a row lock. A stale save returns `409` with the current revision and period. |
| GET | `/data?period=1m&revision=1&timezone=America/Toronto` | Uses only the caller's saved layout. The period and revision must match that layout or the response is `409`. `timezone` is optional; invalid IANA zones return `422`. The usual `X-Prospera-Currency-Revision` precondition applies to money data. |

## Widget configuration

| `type` | `view_type` | Selection |
| --- | --- | --- |
| `summary` | `income`, `expenses`, `net` | Revenue only for income, expenses only for expenses, either for net. |
| `cash_flow` | `bars`, `line` | Revenue and expense envelopes. |
| `spending_breakdown` | `bar`, `donut` | Expense envelopes; donut is limited to six categories. Optional published-budget overlay. |
| `envelope_trend` | `line`, `bars` | Revenue and expense envelopes. |

Full widget definitions include `type`, `view_type`, `column_width` (1–5),
`title` (optional; blank normalizes to null), `budget_overlay` (optional;
false by default), and a `selection` list of `{kind: "envelope", envelope_id}`
and `{kind: "group", name, envelope_ids}` entries. Groups are flat; each
contains one or more envelopes of the same direction. No envelope can occur
more than once in a widget. Limits are 20 widgets per layout and 50 envelopes
per widget. Starter widgets share a selection of up to 50 amount-visible
envelopes, with room for both directions when available.

On save, omit `id` to create a widget; the server assigns it. An ID must refer
to a widget in the caller's current layout. Omit an existing widget from the
list to remove it. Send only `{id}` to keep a widget definition unchanged (for
example, while reordering or changing period). A restricted layout entry
returns only `{id, column_width, status: "restricted"}`; to replace that
definition, submit a new complete configuration against the ID.

## Batch payload

The response includes `revision`, `period`, `currency` (from the profile),
inclusive `from` and `to` calendar dates, `resolution`, and `buckets` (ordered
`{from, to}` dates). Date presets end on the requester's local today:

- `1d`, `1w`, `1m`: one, seven, or thirty calendar dates, bucketed by day.
- `3m`, `6m`: subtract three or six calendar months, clamping the start to
  the target month's last date when needed. Bucket by ISO week.
- `1y`: subtract twelve calendar months with the same clamping; bucket by
  calendar month. All buckets are clipped to the requested range.

`widgets` is an object keyed by widget ID. A restricted result is exactly
`{status: "restricted"}`. An available result is `{status: "available", envelopes}`
where each envelope row includes `id`, `name`, `direction`, and `amounts_minor`
(signed minor units as decimal integer strings, one entry per bucket in order).
Zero buckets are explicit. Money uses strings to avoid rounding large integers
when parsing JSON in JavaScript. The client sums these series to calculate groups and metrics: income
is positive, spending is presented as a positive magnitude, and net is
income minus spending. Group names and titles come from layout configuration,
not the data endpoint.

An opted-in expense row also includes `allocation_minor` (the same string
format) if it has allocations
on published budgets in months the range touches. This is the sum of those
monthly allocations, not prorated; draft budgets and other profiles do not
contribute. Missing allocations do not suppress actuals. The response's
`ledger_boundaries` contains distinct `starts` and `ends` dates in the range
if there is an available timeline. These dates never filter totals.

If any selection is unavailable, the whole widget is restricted, including
otherwise-visible rows and allocation data. The server resolves all selections
first under shared envelope locks, deduplicates IDs needed by available widgets, and streams matching
non-deleted rows across all profile ledgers (including closed ledgers) once
in bounded chunks. It decrypts and sums in PHP, never in SQL. No transaction
rows are returned. To measure a full overlapping batch across a year with
20 widgets and 50 envelopes in a disposable SQLite database:

```sh
php scripts/benchmark-dashboard-aggregation.php --rows=50000 --type=overview_batch
```
