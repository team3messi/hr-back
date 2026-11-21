# Phase 9 Plan: Role Model v2 and Final-Review Fixes

**Status:** ✅ Built and cross-reviewed (2026-11-21); independent security audit next.
**Sources:** the owner's role clarification (2026-11-21), the 4 final-review audits (PDF traceability: 173 ✅ / 44 ⚠️ /
6 ❌ of 223 requirements; security & privacy; test coverage; go-live readiness). Go-live and coverage fixes are already
pushed (`c2bf9b4`).

---

## 1. Decisions (project owner, 2026-11-21)

| # | Topic | Decision |
|---|---|---|
| V1 | Roles | **CEO → Deputy CEO → HR → department head (automatic) → employee**, plus **system admin** (technical) and the optional **storekeeper**. The roles `owner`, `administration` and `auditor` are **removed**: Administration is merged into **HR** (the PDF's single "الإدارة والموارد البشرية" role). |
| V2 | Complaints against the CEO | Go to the **Deputy CEO** alone, outside HR and hidden from the CEO (PDF §5 + §7-4 name the company owner, who isn't a system role). If the Deputy CEO is also accused, filing is refused with a message to contact management directly. Owner delegations are removed. |
| V3 | Two-party decisions | HR proposes / recommends; the **Deputy CEO** gives the final decision: **warnings** (approve / reject) and **contract renewals** (renew / not renew). |
| V4 | Auditor views | Merged into the **Deputy CEO**: monthly complaint counts (no names; excluded when a party) and the evaluation completion / consistency report. |
| V5 | Storekeeper | Kept as an optional role, granted / removed by **HR**. |
| V6 | Role grants | Granting / removing **CEO, Deputy CEO, HR or system admin: only the CEO**, never to oneself. The first CEO is created on the server (`php artisan identity:grant-role <email> ceo`). The system admin can no longer grant any sensitive role. |
| V7 | Sensitive accounts (disable, temporary password) | The CEO's account: only the Deputy CEO. The Deputy CEO's account: only the CEO. HR and system admin accounts: the CEO or the Deputy CEO. Other employees: HR. Never one's own account. |
| V8 | Permissions | The system admin edits **ordinary** permissions; **sensitive** permissions (financial data, all employees, accounts, roles, audit log, evaluations, warnings, letters, renewals) and the **system admin role itself** only by the CEO. |
| V9 | Notifications | Every sensitive role / account / permission change notifies the **CEO and the Deputy CEO**. |
| V10 | Thank-you letters | Drafted by HR or the CEO; issued by the CEO's approval; a letter **to the CEO** is approved by the **Deputy CEO**. Managers see only that a letter was issued (no download). |
| V11 | Audit log | Everyone with audit access sees who / what / when / which fields; the **values** of personal, free-text and financial fields are shown only to HR ("hidden" for the system admin). Complaints stay out of the audit log. |
| V12 | Manager away | **Reverses R19**: a manager on leave keeps their approvals and can decide from anywhere (PDF §2); rerouting happens only through the normal reminder → escalation deadlines or a delegate. |
| V13 | Renewal: informing the employee | HR must mark "informed" within **2 working days** of the decision (setting); daily reminder to HR when late; the Deputy CEO is told once overdue. |
| V14 | Admin panel | Request types stay fixed (6 types). The remaining hard-coded timings become **editable settings** (comment window, acknowledgment / circular reminder intervals, reminder / escalation job times). |
| V15 | Access-log oversight | Moves from the owner to the **Deputy CEO**: the access-log metadata (who / when / action, never content; complainant and disclosed people masked) of all complaints. Each complaint's current handlers still see its own log. |
| V16 | Deputy CEO and complaints they don't handle | Only the monthly counts (no names; excluded as a party) and the V15 access-log oversight. In that oversight, the complainant, disclosed people, the **accused**, the **level / channel**, the complaint number and its id are all hidden; complaints appear under an opaque, non-sequential reference that reveals neither time nor order. |
| V17 | Complaints against the Deputy CEO | Forced very confidential → handled by the **CEO**; the Deputy CEO is a party and never sees it (lists, counts, notifications, oversight). A complaint naming **both** the CEO and the Deputy CEO is refused *(business decision, to be confirmed: listed in the security audit)*. |
| V18 | Decisions about the top roles | The decider is **never the subject**: warnings and renewals about the Deputy CEO are decided by the **CEO**; about the CEO, by the **Deputy CEO**. HR can never finalize either. Every decision is audit-logged (no private text). |
| V19 | Terminating protected accounts | HR **prepares and submits** the termination of an HR member, a system admin, the CEO or the Deputy CEO; it takes effect only when the **CEO or the Deputy CEO approves** it (never the subject; the CEO's termination is approved by the Deputy CEO). On approval the account closes immediately: sessions, API tokens, refresh tokens and remember-me tokens are revoked. Ordinary employees: HR terminates directly, as before. |
| V20 | Executive seats | At most **one** active CEO and **one** active Deputy CEO, **never the same person**, enforced by the database (`executive_seats`: one row per seat, one seat per person, synced by a trigger on role assignments) and tested under concurrency. Cross-check decisions (cases about the CEO or the Deputy CEO: warnings, renewals, terminations, thank-you letters to the CEO, complaints against either) can **never be delegated**. A **vacant** seat blocks those actions (they stay pending); they are never handed to the remaining holder. Seats are reassigned on the server (`identity:grant-role` / `identity:revoke-role`), audit-logged. |
| V20a | Seat holder leaves | A CEO / Deputy CEO whose account is disabled or terminated leaves the seat **vacant** for every seat-dependent action (they wait). The role stays recorded until the seat is moved on the server (`identity:revoke-role`, then `identity:grant-role`, both audited). Consequently there is no "last active CEO" guard (the "last active system admin" guard stays), so the Deputy CEO's approval of the CEO's termination (V19) works. |
| V20b | Seats per person; account creation | Executive seats require an employee-linked account and are unique per **employee** (one person can't hold both seats through two accounts; enforced in the database). Sensitive accounts never get a password shown on screen: a password-reset link is emailed to the account itself. Only an active CEO creates employee-less accounts, and only as system admins. Nobody edits the permissions of a role they hold; the seat-bound permissions are fixed. |
| V22 | No eligible HR handler | A normal / confidential complaint that no HR member may handle (the only ones are the accused, the complainant, or inside the accused manager's department) **waits** in the HR channel with no handler, with a content-free alert to the HR director if eligible; it is never handed to the Deputy CEO or the CEO. |
| V23 | Oversight actors (refines V15 / V16) | In the Deputy CEO's oversight, an access by an **assigned handler at that moment** (any channel) shows a uniform "assigned handler" label: no name, role or id. An access by **anyone else** (system admin, delegate, HR outside the channel, …) shows the full name and role. No filter or totals by user. Executive seat holders are parties of an accused department only when named or as its manager. |
| V21 | Further hardening (review) | Email changes on sensitive accounts follow V7 (HR can't redirect the CEO's email); nobody changes the roles of their **own** account (incl. storekeeper); the system admin can't edit the permissions of any role it may grant; `approval_chains.manage`, `attendance.manage`, `leave.record_any_date` and `delegations.manage` are sensitive; the medical document type gets a code and locked flags; more audit fields redacted (warning level / decision, renewal decision, leave type, user name). |

**Known limits and open business decisions (owner, 2026-11-21; to be written into `SECURITY_AUDIT.md`):**
- V16 residual: a stable anonymous reference still reveals the number of distinct complaints, and access timestamps are
  inherent to a log. Accepted, because the Deputy CEO already sees the monthly counts; the real control is that
  complaints where the Deputy CEO is a party are excluded entirely.
- V23 residual: a named non-handler access (e.g. a CEO delegate) can still hint at the channel.
- V17: refusing a complaint that names both the CEO and the Deputy CEO is a business decision to be confirmed.
- V19: the Deputy CEO approving the **CEO's termination** is the same conflict of interest; built as the default, alternative: handled outside the system by the owner or a board.
- V18: the Deputy CEO deciding warnings / renewals **about the CEO** is a conflict of interest (a subordinate deciding on
  their superior). Built as the default; the alternative is that CEO cases are handled outside the system by the owner or
  a board.

## 2. Fixes that follow the PDF or earlier decisions (no new rule)

**Privacy and security** (security + traceability audits):
- Normal complaints never reach the CEO or the Deputy CEO through the manager route (PDF §5 table): such a route goes to
  HR instead.
- A confidential complaint against a manager is hidden from HR staff inside that manager's own department subtree.
- One person can't hold the CEO / Deputy CEO role together with HR (a combined account would see every complaint
  level); the complaint handler pool requires a linked employee record (closes the "stand-in account" hole).
- Temporary passwords follow V7 (closes the account-takeover hole).
- Complaint list and attachment-list reads are access-logged too (PDF §5: every authorized access is logged).
- System document types (warning, contract letter, medical) can't be made visible to managers; the thank-you letter type
  is hidden from managers' downloads (G3 / V10).
- A leave memo can't bypass the medical-report rule (E5).
- Signed file links: unknown and forbidden ids answer the same; downloads re-check access.
- Push subscriptions are removed and queued notifications skipped when an account is disabled.
- `GET leave-requests` / `GET handovers` no longer fail (500) for accounts without an employee record.

**Missing / partial versus the PDF:**
- The employee is notified when a manager submits a request **on their behalf** (PDF §7-6).
- The Deputy CEO is told when HR recommends a renewal; HR is told when a department report is submitted.
- Month-end alert: the remaining count includes sub-department managers and the hired-by-the-15th rule; the link opens
  the form list directly.
- Warnings: the employee's response and the decision (approved **or** rejected) are archived into the file (PDF §6).
- Tests for the behaviour that was built but not proven (hourly leave through the chain, stock unchanged until handover,
  holidays in the evaluation dates, complaint database triggers, …).

## 3. Data migration

Existing `administration` holders become `hr`; `owner` and `auditor` roles are removed (their holders get a notice to the
CEO); approval-chain steps with role `administration` become `hr`; Phase 9 permissions recomputed by the seeder; owner
delegations revoked. There is no production data yet, so this is mainly for the dev / test databases.

## 4. Execution

- **Lead:** migration + enums + role defaults + seeders + settings; docs (ERD, SYSTEM_STUDY, PROGRESS, API_CHANGELOG,
  FRONTEND_GUIDE, README), OpenAPI export.
- **slave4 (Identity, Shared audit, Letters):** V6–V11 (grants, accounts, temporary passwords, permission guard,
  notifications, audit-log redaction), thank-you and warning changes (V3, V10, archive).
- **slave1 (Complaints, Performance):** V2, V4, V15 and the complaint privacy fixes; the visibility matrix rebased on the
  new roles.
- **slave2 (Workflow, Store, Department reports):** V12, chain roles, store rights to HR, month-end alert, report
  notification, V14 timings, the 500 fixes.
- **slave3 (Contracts, Memos, Circulars, Requests):** V3 renewals, V13, the medical rule for leave memos, on-behalf
  notifications, signed-file checks.
- Cross-review, the full gate, push.
