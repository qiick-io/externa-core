# 0031 App UI Standards Adopted

## Status
Accepted

## Context
UI standards adopted on 2026-12-08. The app-ui pages linked here are the source of truth.

## Decision
- Sections that reveal content use `@qiick/collapsible-section` with a chevron (UI rule 19 in standards/rules/ui.md; check F51 warns until 2027-03-01).
- Sensitive actions put step-up fields only in the confirmation modal (UI rule 17, docs/sensitive-actions.md; see 0033).
- Multi-step flows use `@qiick/stepper` in the header; finished steps are clickable to go back; stepper is full width in drawers and modals and has a round offset focus ring (UI rule 20, docs/stepper.md).
- Long forms are split into sections with dividers and "?" help.
- The API key form is one shared app-ui component that products never fork (app-ui #429).

## Consequences
- Consistent UI patterns across all qiick products
- Shared components prevent fork drift
- Step-up confirmation standardized (see 0033, 0035)

## Links
- Refines: App UI
- Related: 0033 Step-up Confirmation Standard