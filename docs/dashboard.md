# Dashboard

The dashboard answers three questions at a glance: what came in, what went
out, and where it went. It uses every ledger in the selected financial
profile, open or closed. No budget or active ledger is needed. Widgets and
their order are personal to each profile member; other members cannot edit or
read that layout.

## Date range and starter overview

The single range selector controls all widgets and is saved with the layout.
The default is 1M (30 calendar dates ending today). Today is determined in the
browser’s timezone. 1D, 1W and 1M show daily totals; 3M and 6M use ISO weeks;
1Y uses calendar months. The first and last buckets are clipped to the range.
See the [API contract](dashboard-overview-api.md) for exact bounds.

On first use, the profile gets Income, Expenses, Net cash flow, Income and
expenses over time, and Spending breakdown. Starter widgets select only
envelopes whose amounts the member can see. Removing them all leaves an empty
dashboard; it does not seed again.

## Make it yours

**Add widget** opens a catalog organized by the questions each widget answers.
Choose a type, then select the envelopes, title, width and supported visual
style. Choose envelopes individually or combine envelopes of the same direction
in a named group. Each envelope can appear only once in a widget. Blank titles
use the localized default. A donut is available for up to six categories.

| Widget | What it shows |
| --- | --- |
| Summary metric | Income, positive expense magnitude, or income less expenses. |
| Income and expenses over time | Signed daily, weekly or monthly series, shown as columns or lines. |
| Spending breakdown | Expense totals ranked by magnitude, as horizontal bars or a donut. Optionally add published budget allocations as a secondary reference. |
| Envelope trend | Signed series for selected envelopes or groups, shown as lines or columns. |

Use **Show exact values** on a timeline for a date-by-date table. Amounts use
the profile currency and active language. Groups and totals are calculated
with exact integer minor units from the authorized per-envelope bucket sums;
no client code receives or decrypts transaction rows.

Drag the grip to move a widget, or focus it and use the arrows, Home or End.
The widget actions menu also has **Move earlier** and **Move later**. The
dashboard announces the confirmed position. Column width (1–5) is clamped to
the available width; rows of compact tiles share an otherwise partial row
evenly. The reading order remains the saved order. Removal is
confirmed and affects widget settings only.

## Saves, permissions and browser cache

- Range changes, reorders and confirmed removals save immediately; the widget
  editor saves once on submission. All writes use the layout revision. If
  another tab wins a save, the dashboard reloads the winning layout and never
  reapplies the stale edit automatically.
- The overview reads one saved layout and one aggregate batch for its revision.
  Batches refresh on return to the tab and periodically while visible. Ledger,
  transaction, envelope/share and budget changes invalidate the
  dashboard and its cache; schedule changes never do (schedules only notify).
- A widget is completely **Restricted** if any selected envelope is not
  amount-visible. The title, labels, values, chart and overlay are absent;
  only generic content and layout controls remain. The server checks all
  selections before scanning authorized transactions. The browser also binds
  dashboard requests to the identity in the mounted app shell.
- IndexedDB is optional. A complete authorized batch can be shown provisionally
  while refreshing, after a fresh layout check for the same user/profile.
  Snapshots are tied to the schema, currency revision, layout ID and revision,
  range, timezone and local date. Either endpoint's restriction evicts the
  previous snapshot. A shared IndexedDB generation fences requests started in
  other tabs before a purge. Logout purges the departing user's snapshots.
  Missing, blocked or failed IndexedDB falls back to the active network result
  only, never Web Storage.

The cutover retires the old per-widget routes and tables. Old configurations
are not imported; new-schema layouts and all financial records are preserved.
