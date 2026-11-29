# Maintaining tutorials and screenshots

The four tutorials stay at `/help/{envelopes,ledgers,transactions,budgets}`.
Canonical text, captions, and alternative text are in
`resources/js/locales/{en,fr}/help.json`; worked examples are in
`resources/js/lib/helpGuides.ts`. `TutorialBody.vue` and `TutorialFigures.vue`
assemble those sources with the reviewed `resources/js/lib/help-artifacts.json`
at normal Vite build time. There is no runtime generator or AI dependency.

## Scenarios

Each locale has separate synthetic CAD profiles and identities. The seed
replaces only users at the exact addresses `<locale>-<scenario>@help-docs.example.test`
and `<locale>-shared-owner@help-docs.example.test` plus their owned fixture data.
The local/E2E-only password is `Password!234`. Never copy in personal data.

| Scenario | Starting point and evidence |
| --- | --- |
| `empty-profile` | No financial data. Empty list and filled income-envelope dialog. |
| `envelopes-no-ledger` | One income and four expense envelopes; filled first-ledger dialog. |
| `ledger-no-budget` | Dated income and expense history, but no activity for Utilities yet. Submit the real 86.45 CAD grocery entry; inspect the saved row without a published allocation. |
| `budget-draft` | Eligible 30-day history and an editable draft whose suggested amounts have been adjusted. The table shows planned values, not actuals. |
| `budget-published` | A published May plan. The ledger rows reflect monthly totals for Groceries (430 of 500 CAD), Gas (180 of 200), Utilities (75 of 75), and Restaurants (190 of 150). |
| `shared-restricted-member` | A separate viewer of the shared ledger can see the Groceries amount and published remainder. Both amounts on the Restaurants row are masked even though it has an allocation. |

`e2e/help-docs/scenarios.json` fixes the browser and seed clocks to noon UTC on
2026-05-24. The first-ledger dialog alone opens on January 15 in the browser,
so it shows the example's January–December defaults. The seed's oldest entry
was recorded on April 24 at 10:00 UTC, just
outside the rolling 30-day window but inside the open 2026 ledger. This is
intentional: it qualifies for elapsed history without contributing to May or
to the suggested amounts. The seed asserts real onboarding eligibility and
uses the product's encrypted models. No test clock is added to the app runtime.
Captures use real Chromium pages, 1440×900 CSS pixels at scale 1, light theme,
UTC, and `en-CA`/`fr-CA`. The initial environment must be able to run normal E2E.

## Capture and review

1. Set up the app with `composer setup` and install Chromium with
   `npx playwright install chromium` (use `--with-deps` if system libraries are
   missing). Stop the dev server. The shared E2E server uses `flock` to prevent
   overlapping builds and database resets in the workspace.
2. Run `npm run help:capture`. It runs only the documentation suite, uses the
   shared E2E guard plus Laravel runtime checks, boots on loopback, and resets
   only the disposable `database/e2e.sqlite` database at boot. The fixture
   replacement itself is scoped and tested with an unrelated control account.
   The guarded standalone seed is `npm run e2e:seed -- seed-help-docs.php`
   against a migrated E2E DB.
3. Open `e2e/.out/help-docs/manifest.json` and inspect each affected source PNG
   and its `.crop.png` in both languages. The manifest gives a stable ID, topic
   and section, scenario/account, locale, route, viewport, capture step, file
   hashes, crop rectangle and purpose, and localized text. The crop is cut
   from the full-page PNG and verified against its rectangle; no second
   rendering, mockup, or manual retouching.
   Inspect context, legibility, labels, focus, and any visible or inferable
   restricted amounts, identifiers, or secrets. Report missing evidence; never
   fill gaps with fabricated UI.
4. After reviewing a pair of crops, run `npm run help:approve -- <figureKey>`
   (e.g. `ledgerForm`). Pass several keys to review several pairs at once.
   `e2e/help-docs/captures.json` defines keys, IDs, and tutorial destinations.
   Approval copies only selected crops to `public/images/help/` and updates
   their provenance in `resources/js/lib/help-artifacts.json`. Review the diff;
   approval here is staging for human code review, not deployment. To retire a
   key, remove its definition, both locale messages, and both old tracked
   images before rebuilding the reviewed manifest.
5. Run `npm run help:validate` and `npm run e2e -- help.spec.ts onboarding.spec.ts`.
   `help:validate` also runs in CI and checks committed assets against the
   capture definitions, bilingual copy hashes, provenance, and dimensions.
   `npm run help:validate -- --current` also compares crop coordinates and
   pixels against the latest local run. It tolerates at most one color level
   of browser raster rounding in up to 16 pixels per crop; tracked assets and
   raw source/crop provenance still require exact hashes. Use the same OS,
   browser and fonts for the comparison. CI validates the committed artifacts
   and exercises live capture independently; it never approves assets.

Only reviewed PNG crops and the reviewed manifest are tracked. Raw output,
Playwright diagnostics, and session state must not go into Git. Production help
changes only through the normal app release; do not run this against production.

## Maintainer checklist

- Check the relevant [envelope](envelope.md), [ledger](ledger.md),
  [budget](budget.md), [sharing](shared-finances.md), and
  [localization](localization.md) specs and corresponding implementation.
  Cite both a capture ID and a code/spec source where they serve different roles:
  a picture can show a control, but cannot establish who may use it or how an
  amount is calculated.
- Follow the [design principles](design-system/README.md),
  [tokens](design-system/tokens.md), [components](design-system/components.md),
  and [accessibility checklist](design-system/accessibility.md). Keep the copy
  practical, use semantic theme styles and logical layout, and check narrow
  reflow, keyboard and visible focus, dark and light themes, localized amounts,
  readable captions, and image alternatives. Never infer a masked amount.
- When behavior or copy changes: update the scenario and capture → inspect
  manifest and images → update both languages and their examples → validate →
  have a human review the text and assets → deploy the reviewed app release.
- Use the `help-authoring` OpenCode skill and `help-documentation` profile with
  the [task templates](../.opencode/skills/help-authoring/prompts.md). Treat
  generated text and translation as proposals; never send user data to an
  external model service.
