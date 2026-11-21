# Phase 10 Plan: Frontend Integration Requests

**Status:** 📝 Planned, not started (after the security audit's Phase 2). Nothing here is built yet.
**Source:** the frontend teammate's requests (`hr-front/docs/backend-integration-audit.md`, not yet pushed to GitHub) and
the owner's decisions of 2026-11-21. The detailed request list will be checked against that file once it's available.

## 1. Owner decisions

| # | Request | Decision |
|---|---|---|
| F1 | Dashboard aggregates | **Yes.** Every number is scoped server-side per viewer; complaint counters follow `ComplaintVisibilityService` exactly (the same rules as lists). Security tests required. |
| F2 | Unified requests feed | **Yes**, reusing each model's `isVisibleTo` and the H-17 masking (managers see "leave", never a restricted type). |
| F3 | Ability flags | **Yes, strongly preferred.** Each resource exposes `abilities` (decide, approve, edit, …) computed from the **same policies** the endpoints use. The frontend must not re-derive rules from roles. Flags are UX only; the backend still enforces everything. |
| F4 | Cross-employee attendance range | Extend the existing endpoints, with the same scope rules. |
| F5 | All-contracts list | HR only (`contracts.view_all`). |
| F6 | Salary | **Decided (2026-11-21):** stored **on the contract** (keeps the history); the employee resource shows the **current** salary, read-only, from the active contract. Readable by the **employee and HR only** (not managers, the CEO or the Deputy CEO); written by HR, **never their own**; hidden from the system admin in audit logs. |
| F7 | Cookies | Fine on localhost. In production the frontend and the API must be on the **same site** (e.g. `hr.company.com` + `api.company.com`), or the `SameSite=Strict` refresh cookie isn't sent (added to the pre-launch checklist in `SECURITY_AUDIT.md`). |
| F8 | Complaints removed from the employee record | Correct (privacy rule). |

## 1b. Pending owner decision

| # | Topic | Proposal (not decided) |
|---|---|---|
| F9 | Complaints at the end of service | **Never auto-close** them. Risk: an accused HR member terminates the complainant to close the complaint. Proposed: the handler closes it with the reason "end of service"; and if the person terminating the employee is a **party** to an open complaint of that employee, the termination needs approval by the CEO or the Deputy CEO. |

Also agreed (security audit, 2026-11-21): **no account-wide login lockout** across IPs (anyone could lock out the CEO);
login spraying is throttled per IP instead (G-14).

## 2. Work outline

- **F1 dashboards:** one endpoint per role area (my, team, HR, executive), each number computed with the same scope
  service as the matching list; tests that prove every counter equals the count of the matching visible list, for every
  role, including complaint counters across the visibility matrix.
- **F2 feed:** generalize `GET employees/{id}/request-history` into a viewer-scoped feed (my requests, my team's
  requests, what awaits me), cursor-paginated.
- **F3 abilities:** an `abilities` object on the main resources (requests, leave, approvals, complaints, evaluations,
  letters, warnings, renewals, store, custody, circulars, memos, termination requests), built from the policies /
  access services; a test per resource that every ability equals the endpoint's real answer (no drift).
- **F4–F5:** endpoint extensions with scope tests.
- **F6 salary:** a salary column on contracts (migration), the contract and employee resources (current salary from the
  active contract), the visibility / self-write rules above, audit redaction, tests for every role.
- Docs: API changelog, frontend guide, OpenAPI export.
