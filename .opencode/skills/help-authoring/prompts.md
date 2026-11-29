# Help authoring task templates

Apply this rubric to **each** prompt: load `help-authoring`; read
`docs/design-system/{README,tokens,components,accessibility}.md` and the relevant
product spec. Work in both languages, use locale-aware amounts and dates, keep
screenshots subordinate to plain-language steps, and check accessibility,
responsive reflow, themes, and masked-data safety. Cite capture IDs and code or
spec locations separately. Report gaps rather than inventing evidence.

## Update a topic after a UI change

> Update `<topic>` for `<changed control or behavior>`. Check the relevant
> routes, labels and flags. Refresh the affected capture IDs, inspect their
> exact source/crops, then propose EN/FR step, caption and alt changes. Preserve
> the help URL and setup actions. Report differences and validation results.

## Add a scenario

> Add `<scenario>` to demonstrate `<task/state>`. Explain why an existing
> identity is insufficient. Seed only named synthetic accounts with supported
> permissions, dates and amounts, and check the real UI before capturing.
> Provide a stable ID, useful source-linked crop, and both localized figure
> messages. Show that rerunning the seed replaces only its fixture data.

## Audit claims and evidence

> Audit `<topic>` against `<capture IDs>` and the underlying code/spec. For
> each material claim show the relevant code/spec and what the actual image
> does or does not establish. Flag stale controls, inaccessible instructions,
> amount or permission leaks, and unsupported claims in severity order.

## Translate and review

> Review EN and FR for `<topic>`. Compare step labels with each rendered UI,
> inspect both captures' captions and alternatives, and check key/placeholder
> parity, localized dates and money, reflow, and tone. Treat translations as
> proposed edits for human review, not changes to production content.
