# Phase 5 Plan: Complaints

**Status:** ✅ Built and cross-reviewed (2026-11-20).
**Sources:** the original Arabic PDF (§5 complaints and privacy, the role table) + `SYSTEM_STUDY.md` §13 + CP1–CP3.
**Design:** worker 1 (module, data, routing) and worker 4 (visibility matrix), merged and agreed by both.
**Team:** slave1 + slave4.

This is the highest-risk area of the system: every rule below is covered by a role × level × party × state test matrix.

---

## 1. Levels and routing

| Level | Handler | Forced when the accused is… |
|---|---|---|
| **Normal (N)** | The complainant's **current** department manager first; Administration & HR only after the manager **forwards** it or on the overdue escalation (hidden from them before, counts included). A complainant who is a manager, or a department without a manager → Administration directly. | a colleague, an unrelated manager or an unrelated department |
| **Confidential (CF)** | Administration & HR pool (hr / administration roles) | a manager **above the complainant** (direct or up the chain), or the complainant's own department / an ancestor as an entity |
| **Very confidential (VC)** | The **CEO** + delegates the CEO records personally | Administration/HR staff (hr / administration roles, the Admin & HR director, members of departments flagged Admin/HR), the Admin/HR department, or the deputy CEO |
| **Owner (OW)** | The **owner** + a delegate the owner records (board / independent channel) | the **CEO** (or: complainant = CEO and Admin/HR accused) |

- 1–5 accused per complaint; the **strictest** forced level wins. An accused **department** forces the strictest of
  its department rule and the level its current manager would force if named (owner decision, 2026-11-20).
  The complainant is never a party of their own complaint. The owner can't be accused in v1.
- The forced level and routing department are frozen at filing; party checks are evaluated live.
- The complainant (while open) and the handler may **raise** the level, never lower it. Earlier handlers lose access,
  counts and notifications at once (the form warns that they have already seen it).
- If the only possible handler is the complainant or accused → the Admin & HR director, else the owner channel.
- No filing on behalf of someone else (CP1: no anonymity). A closed complaint can't be reopened; a new one may
  reference it (CP3).

## 2. Visibility

- **Party exclusion beats every role:** an accused person never sees the complaint anywhere (list, detail, counts,
  dashboards, notifications, reports). Unknown or hidden → **404**, never 403.
- **Complainant:** own complaint only: status, level, a role label (never the handler's name), shared messages,
  closing note, own attachments. Comments while open; read-only after closing.
- **Current handlers of the current level:** everything, including the complainant's identity, internal messages,
  attachments and the access log.
- The CEO never sees N/CF (not even counts); Administration/HR never see VC/OW (not even counts); the owner sees only
  OW plus the access-log **metadata** (who / when / action, never content) of all complaints.
- deputy_ceo, system_admin, colleagues, unrelated managers: nothing (default deny). system_admin has no complaint
  endpoints at all.
- **Disclosure** after closing (any level, the handler's choice, default no): chosen accused people and/or the
  accused's manager see the status + closing note only.
- **Auditor:** a monthly endpoint with counts only: confidential (CF + VC combined) and overdue (all levels except OW);
  values 1–2 shown as "<3"; complaints where the auditor is a party are excluded; no per-department breakdown.
- No complaint badge or count on employee files; Phase 6 reports carry no complaint data.

## 3. Privacy controls

- **No `audit_logs` entries for complaints** (administration and system_admin can read the audit log): the
  AuditLogger refuses complaint subjects. A separate append-only **complaint access log** records every read and
  action.
- Complaint content and files are **encrypted** in the database and on disk (no content search).
- Notifications are **content-free** ("a complaint needs your attention" + a link): never the subject, names or level.
- Complaints, messages and logs can never be edited or deleted (database triggers).
- **Role-grant lock-down (A23):** only the owner may grant or remove the ceo / owner roles; system_admin can't give
  itself hr, administration, ceo, deputy_ceo or owner; every grant or removal of these 5 roles notifies the owners +
  CEO and is audited. Complaint access is hard-coded (no toggleable permission); HR's delegations never apply.

## 4. Overdue

10 working days from submission (setting). N / CF → escalated once to the designated **Admin & HR director**
(setting), **never the CEO**. VC / OW → a reminder to the handler only.

## 5. Execution plan

- **Lead:** migrations + triggers + ERD, the Admin/HR department flag + settings, the AuditLogger refusal, the
  role-grant lock-down, morph names.
- **slave1:** models + enums, forced-level resolution and routing, `ComplaintVisibility` (the single source of truth for
  every query, count and recipient list), submit / preview / show / list / raise / forward / take / assign / close +
  disclosure, overdue escalation, CEO and owner delegations, the accused picker.
- **slave4:** messages, encrypted attachments with signed downloads, the access-log endpoint (+ owner oversight),
  content-free notifications, auditor stats, manager dashboard counts, and the **full visibility test matrix**.
- Cross-review (slave4 reviews visibility, slave1 reviews notifications/stats), then integration, docs, gate, push.
