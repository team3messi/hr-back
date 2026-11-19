# Phase 7 Plan: Contracts, Thank-you Letters, Warnings, Circulars, Memos

**Status:** ✅ Built and cross-reviewed (2026-11-20).
**Sources:** the Arabic PDF (§2, §6, §7) + `SYSTEM_STUDY.md` §7, §8, §14–16 + L1/L2. **Design:** worker 3.
**Team:** slave3 + slave4.

## 1. Decisions (project owner, 2026-11-20)

| # | Topic | Decision |
|---|---|---|
| G1 | PDF | **mPDF** (Arabic shaping, RTL). HR edits letter templates with placeholders (audited); a letter's text is frozen at issue; a signed scan can be uploaded; the PDF is archived into the employee file. |
| G2 | Contract renewal | Alert **30 days** before any contract with an end date → HR + Administration. HR adds status + recommendation (reminded after 2 working days); Administration decides renew / not renew within **5 working days from the alert** (daily reminder when late). HR informs the employee (notification + optional generated letter). "Renew" doesn't create the new contract by itself (HR records it); "not renew" doesn't terminate anyone. The department manager is not involved. |
| G3 | Thank-you letters | Drafted by Administration or the CEO; the **CEO approves = issued** (numbered); the employee is notified and acknowledges; archived into the file; the manager only sees that one was issued. |
| G4 | Warnings | Started by a manager's documented recommendation **or** by HR. HR records + notifies; the employee has **3 working days** to respond (text + file); HR proposes note / warning / final warning; **Administration approves or rejects**; HR informs. Never on the manager's proposal alone. The manager sees status + final level only; archived into the file, hidden from managers; no expiry in v1. |
| G5 | Circulars | A manager → own department subtree (acknowledgment optional). Administration → department heads (acknowledgment **required**) or all employees / chosen departments (optional). Recipients frozen at publishing; read + acknowledgment tracked; reminder after 2 working days, then every 2 while pending. No editing; the author or Administration may withdraw (reason, recipients notified). Pending acknowledgments feed the Phase 6 department report. |
| G6 | Memos (مطالعات) | Employee → department manager → Administration on the approval engine (on behalf allowed; a manager's own memo goes up the tree). A **leave** memo becomes an **approved leave** at final approval (balance / overlap rules apply; failure blocks approval). A **problem** memo becomes a tracked **issue** (open / in progress / resolved / closed) handled by Administration; the reporter + manager see it. |
| G7 | Numbering | Per year: thank-you TL-, warnings WR-, circulars CR-, memos MM- (handovers keep HO-), via one shared numbering service. |

## 2. Modules and data

- **Letters:** `letter_templates`, `thank_you_letters`, `warnings` (one row per case), the renderer + PDF, signed copy, archive.
- **Contracts:** `contract_renewal_cases` on the existing contracts; the daily renewal-alert job.
- **Circulars:** `circulars`, `circular_recipients` (read / acknowledged); `AcknowledgmentStats` for the Phase 6 report; reminder job.
- **Memos:** `memos` (Approvable, request type `memo`, chain manager → administration), `issues` + status history.
- Permissions: `letters.templates.manage` (hr), `thank_you.draft` (administration, ceo), `thank_you.approve` (ceo), `warnings.manage` (hr), `warnings.decide` (administration), `contracts.renewals.manage` (hr), `contracts.renewals.decide` (administration), `circulars.publish_org` (administration), `circulars.view_all` (administration, hr), `memos.view_all` (administration, hr), `issues.manage` (administration).

## 3. Execution

- **Lead (Stage 1):** migrations + ERD, enums, permissions, morph names, request type `memo` + chain, the shared numbering service, template seeding, the `LetterRenderer` interface, the package, skeletons, scheduler entries.
- **slave4 (Letters):** templates, rendering + PDF, signed copy, archive, thank-you letters, warnings + deadlines, their notifications.
- **slave3 (Contracts, circulars, memos):** renewal cases + job, circulars + acknowledgments + reminders + the Phase 6 hook, memos on the engine with conversion to leave / issue, issues, their notifications.
- Cross-review, integration, docs, gate, push.
