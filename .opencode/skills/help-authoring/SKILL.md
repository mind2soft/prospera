---
name: Prospera Help Authoring
description: Write, update, translate, or audit Prospera tutorials using named Playwright captures and verified product behavior.
---

1. Read `docs/help-authoring.md` and `docs/onboarding.md`. Select the relevant
   task template in `prompts.md` beside this skill.
2. Read `docs/design-system/{README,tokens,components,accessibility}.md` and the
   relevant product specification, then check the implementation. Verify every
   claim about navigation, permissions, calculations, and eligibility. Use
   calm task-first copy, localized money/dates, semantic theme styling, logical
   layout, and the documented light/dark, reflow, keyboard and WCAG checks.
3. Use `npm run help:capture` in the isolated E2E environment. Inspect the
   exact source and crop for each cited ID in `e2e/.out/help-docs/manifest.json`.
   Compare the figure with its task and visible result. A screenshot does not
   prove a policy. Do not invent screenshots, reconstruct amounts, show masked
   data or identifiers, or use production or personal data.
4. Propose edits in both English and French together. Keep prerequisites,
   numbered steps, a concrete example, expected result, recovery, and a next
   action. Figures are supporting evidence, with localized captions and useful
   alt text; no step depends on reading the image. Preserve live setup links.
5. Run validation and report what you checked: capture IDs, code/spec sources,
   checks run, and gaps. Never approve unfamiliar images or publish directly.
   Proposed text and images require normal human review and app deployment.
