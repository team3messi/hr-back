# Next steps (parked)

## Right before Phase 11 group 3 (owner, 2026-11-22: group 3 is postponed until after go-live)

Parked guard work (the owner stopped it: it doesn't speed up group 2). The rules already in force stay:
`CLAUDE.md` A.18 (new-module checklist) and A.20 (risk-based audit tiers, `PHASE_11_PLAN.md` §0.4).

| # | Guard | What it does |
|---|---|---|
| G-S1 | Route sweep | Every API route × every account type (incl. a system admin without an employee record): no 5xx; a fixture registry per route parameter; an unregistered parameter fails the test. |
| G-S2 | Upper-case-id sweep | Every route with a uuid parameter answers the same with the id upper-cased (G-47 regressions). |
| G-S3 | Request bodies in the OpenAPI lint | Every POST / PUT / PATCH with input documents a typed body (also closes triage rows B2-5, B4-4, WA-1). |
| G-S4 | Abilities coverage (auditor) | Every resource with `abilities` is a family in the auditor's flag-vs-endpoint harness. |

Notes for G-S4 (auditor, `SECURITY_AUDIT.md` §10.3): `ClearanceResource` has `abilities` but no harness family yet, and its pinned keys (`add_item`, `issue_certificate`, `resolve`) differ from the §6b derived names, so the harness needs an explicit-key option.

`CLAUDE.md` A.19 describes these sweeps; it becomes binding once they exist.

## Waiting for the owner

- The frontend requests triage (`FRONTEND_REQUESTS_TRIAGE.md`): 17 rows to build, after approval.
- Phase 11 group 3 (onboarding, recruitment, training, correspondence): after go-live; its open questions are in
  `PHASE_11_PLAN.md` §0.3.

## Later (owner, 2026-11-23)

- Make the renewal timings editable settings if needed (today fixed: case opens 30 days before the contract ends, per the
  requirements PDF; decision due 5 working days later).

## Before go-live

The mandatory pre-launch checklist in `SECURITY_AUDIT.md` §7 (incl. #14: the device connection decided and tested on the
real iFace950 Plus).
