# Security

This document describes how the HR system protects its data, how its security was tested, what the operator of the
server is responsible for, and how to report a vulnerability. Business rules cited as `V8`, `F6`, … are listed in
[`DECISIONS.md`](DECISIONS.md); deployment steps are in [`DEPLOYMENT.md`](DEPLOYMENT.md).

## 1. Security design

### Authentication

- **Sign-in** by email or employee number and password. Passwords need at least 8 characters with a letter and a
  number; passwords over 72 bytes are refused.
- **Tokens.** Sign-in returns a short-lived access token (15 minutes), kept in the browser's memory only, and a
  refresh token in an `HttpOnly`, `Secure`, `SameSite=Strict` cookie. Each refresh replaces the refresh token; reusing
  an old one ends that sign-in on every device. A sign-in also ends after 30 days without activity.
- **Password changes.** Users can change their password at any time; known default passwords are refused. By the
  client's decision V36 there is no forced change at first sign-in: a new or reset account works at once with the
  password it was given. Changing the
  password signs out every other device and invalidates file links issued before the change.
- **Password reset** is by emailed link. An email change is confirmed from the new address; on a sensitive account
  (HR, system admin, CEO, Deputy CEO) it also needs a second person's approval. A reset for an account without an email
  needs the approval of a second person.
- **Disabled accounts** cannot sign in or use any existing token; leavers' accounts are disabled automatically at
  termination, and their records are kept.

### Authorization

- **Roles and permissions.** Six roles (employee, HR, CEO, Deputy CEO, system admin, storekeeper) carry default
  permissions; the department head's rights follow automatically from heading a department. Permissions can be
  adjusted per role in the app.
- **Sensitive permissions** (those that reach personal, financial or confidential data, or grant powers) are changed
  only by the CEO (V8), never by oneself, and every change to a sensitive role, account or permission notifies the CEO
  and the Deputy CEO (V9).
- **Separation of duties.** Nobody approves, decides or administers their own request, record or account (H-04); a
  case about an HR member is handled by another HR member, and by the CEO or Deputy only when none is available.
  Recommender and decider are always different people.
- **List scoping.** Every list is first limited to what the viewer may see (own records, the departments they head,
  or a "view all" permission), and only then filtered. A filter can never widen the result.
- **Hidden records answer "not found".** A record the viewer may not know exists answers 404 on every route, so its
  existence is never revealed.
- **Abilities.** Each record tells the screen which actions the current user may take, computed from the same rules
  that protect the actions themselves.
- **Financial data** (salary) is visible only to the employee and HR (F6); it is omitted, not blanked, for everyone
  else.

### Complaint confidentiality

- Complaint content, messages and attachments are encrypted with a **dedicated key**, separate from the application
  key and stored outside the application directory. Without that key, complaints cannot be read.
- Routing by level (normal, confidential, very confidential) follows the accused's position; people who are parties,
  or who are excluded by the rules, see nothing: no record, no count, no notification.
- Every access to a complaint is recorded in a separate access log; complaints are never deleted.

### Two-person approvals

Changes with high impact wait for a second person and take effect only when approved: fingerprint-device registration
and address changes, schedule overrides covering past days, terminations of protected accounts, password resets of
accounts without an email, and email changes on sensitive accounts. The requester can never approve their own request.

### Audit log

- Every create, update and delete of business records, and every sensitive action, is recorded with who, what and
  when. Rows are append-only: the database refuses to change or delete them.
- Personal, free-text and financial values in the log are shown as `[hidden]` to readers without HR (V11).
  Confidential records (complaints, confidential correspondence) never store values in the general log.

### Files

- Files (documents, contracts, certificates, attachments, exports) are stored privately and downloaded only through
  **signed links valid for 5 minutes**, issued after a permission check and re-checked when used.
- **Uploads** are checked for type (by content), extension and size (usually PDF, JPG or PNG up to 10 MB; photos up to
  2 MB). Spreadsheet imports read values only, never formulas.

### Rate limits

Sign-in attempts are limited per login and per network address; password-reset requests, token refresh, complaint
filing and messaging, exports and the employee picker are rate-limited.

### Errors

Errors are returned in the user's language (Arabic or English) with a plain message and never include internal
details (no stack traces, queries or file paths) in production.

### Production check

`php artisan hr:production-check` refuses a server configuration that is unsafe: debug mode on, a non-production
environment, a mail transport that writes to logs, a missing or reused complaints key, publicly served private
storage, or accounts with a known default password. Run it on every deployment.

## 2. How it was tested

| Suite | Tests |
|---|---|
| Feature tests (behaviour of every module through the API) | 1,867 |
| Security tests (`tests/Security`: one or more tests per finding and per access rule) | 789 |
| Unit tests | 49 |
| **Total** | **2,705** |

Counts are the number of test cases written (`it(…)` / `test(…)`); data-driven cases run more often. Every test runs
on every change; a change is accepted only when all of them pass. In addition, every API response in the tests is
checked against the published API description.

Security testing followed a "test first" method: for each finding, a test reproducing the problem was written before
the fix, the fix was verified by that test, and the test stays in the suite so the problem cannot return. Fixes were
then re-checked by attempting to bypass them.

### Findings by severity (all reviews)

Counts of the findings listed in §3 (each sub-case counted with its finding; decisions marked "rule" not counted):

| Severity | Found | Fixed | Accepted risk | Deferred |
|---|---|---|---|---|
| Critical | 1 | 1 | 0 | 0 |
| High | 9 | 8 | 0 | 1 |
| Medium (incl. Medium-High) | 11 | 11 | 0 | 0 |
| Low-Medium | 14 | 14 | 0 | 0 |
| Low | 39 | 34 | 5 | 0 |
| Info | 9 | 9 (fixed, documented or resolved) | 0 | 0 |

The deferred High finding is G-04 (fingerprint device connection): the device endpoint is **switched off** until the
connection method is decided and tested on the real device (pre-launch checklist item 13). One Low finding (G-25) is
partly fixed and counted as fixed. Accepted risks are listed in §3 with their compensating controls.

### Final review (2026-11-25)

A final review before delivery covered everything changed since the previous full review (approval routing V29, the
bilingual API V28, complaints V30, list exports V31, the labels dictionary V32, the permissions catalog, summary
objects, HR go-live imports V35, notifications and the delivery cleanup) plus secrets, dependencies and production
readiness. It was split into three parts run in parallel.

- **Secrets:** none in the working tree or the full history of the API and root repositories (the only key in
  history is the published test key, which the production check refuses).
- **Dependencies:** `composer audit` reported no advisories and no abandoned packages. The frontend's `npm audit`
  needs network access and must be run by the frontend owner (pre-launch checklist).
- **Findings:** no critical or high; 3 medium and 11 low, all fixed with a test written first:

| Id | Severity | Area | Description | Status |
|---|---|---|---|---|
| FR-HI1 | Medium | HR imports | An account email on an existing terminated employee created an active account. | Fixed |
| FR-HI2 | Medium | HR imports | The department-head flag did not require the right to manage the organization. | Fixed |
| RA-3 | Medium | Complaints | A CEO seat change could move a complaint to the Deputy CEO although the Deputy filed it or was a party, leaving nobody able to handle it. | Fixed: such a complaint stays in its channel; if nobody there may handle it, it waits and a content-free alert is sent (V22) |
| FR-HI3 | Low | HR imports | Creating an account through an import did not require the right to manage accounts. | Fixed |
| FR-HI4 | Low | HR imports | An applied import kept its parsed rows (personal values). | Fixed: rows deleted after apply |
| FR-HI5 | Low | HR imports | A contract import could confirm a salary to an uploader not allowed to see salaries. | Fixed |
| RA-1 | Low | Store | Handover print links answered 403 instead of 404 for a handover the caller may not see. | Fixed |
| RA-2 | Low | Requests | Actions on a request the caller may not see answered 403 instead of 404. | Fixed |
| RC-01 | Low | Production check | An insecure refresh cookie or a non-HTTPS frontend / CORS origin passed the production check. | Fixed |
| RC-02 | Low | Files | Some authenticated file downloads allowed private caching. | Fixed: `no-store` |
| RC-03 | Low | Files | Printable handover pages had no Content Security Policy. | Fixed |
| RC-04 | Low | Headers | API responses lacked `nosniff`, referrer and framing headers. | Fixed |
| RC-05 | Low | Passwords | A user could choose a password the production check flags as a known default. | Fixed: refused at every password change |
| EMP-SCOPE | Low | Employees | Reported: "a department manager gets all employees". Verified: no leak; `GET employees` and every sub-resource and export are limited to the manager's departments (sub-departments included) and themselves; the frontend was reading the decided employee picker (`GET employees/options`: active employees' id, number and name only). An employee outside the viewer's scope answered 403 instead of 404. | Fixed: 404, as for every hidden record |

### Client decision V36 (2026-11-25)

The client removed the forced password change at first sign-in (decision V36). Two security tests changed with it;
every other assertion is unchanged:

| Test | Before | After |
|---|---|---|
| HR import, new accounts (`HrImportEmployeesTest`, accounts case) | a new account had `must_change_password` true | `must_change_password` is false; the one-time password still opens the account and is never stored, logged, audited or shown again |
| Print link after a password reset (`A3PrintFileBypassProbeTest`) | set up by flagging a forced change; the old link answered 403 | set up by a real password reset; the old link still answers 403 |

Granting a sensitive role ends the account's sessions; since V40 (client decision) it no longer replaces the password (G-22, partly superseded).

## 3. Finding ids

Ids cited in code comments and tests. Ids marked "rule" are decisions taken during the reviews and implemented as
rules; letter suffixes (`G-04a`, `G-10b`, …) are sub-cases of the same finding.

| Id | Severity | Area | Description | Status |
|---|---|---|---|---|
| G-01 (G-01b) | High | Complaints | A complaint delegate could see a very confidential complaint about a disabled executive. | Fixed |
| G-02 | High | Complaints | A former HR member set as complaint escalation contact kept access after losing HR. | Fixed |
| G-03 | High | Accounts | Plain temporary passwords let HR take over an ordinary account unnoticed. | Fixed (the holder is notified when a temporary password is issued); the forced first-sign-in change was later removed by the client's decision V36 |
| G-04 (G-04a, G-04b) | High | Attendance | The fingerprint push endpoint identifies devices by serial number and address only. | Deferred: endpoint off until the connection method is decided |
| G-05 | Medium-High | Attendance | The system admin could register a device and open the push endpoint from any address. | Fixed |
| G-06 (G-06c) | High | Roles | The CEO could move the Deputy CEO seat through the API. | Fixed |
| G-07 | High | Organization | HR could make itself a department head. | Fixed |
| G-08 (G-08a, G-08b) | Medium | Roles, complaints | Some role combinations let a system admin see complaint content. | Fixed |
| G-09 | Medium | Complaints | A complaint's level was not re-checked when the accused's position changed. | Fixed |
| G-10 (G-10a, G-10b) | Medium | Separation of duties | HR could act on its own records (balance, punches). | Fixed |
| G-11 | Medium | Store | The storekeeper could hand items to themselves. | Fixed |
| G-12 | Medium | Performance | Reassigning an evaluation gave a lasting view to an unrelated person. | Fixed |
| G-13 | Medium | Performance | The consistency report revealed grade distributions per evaluator. | Fixed |
| G-14 | Medium | Sign-in | No address-wide limit on failed sign-ins. | Fixed (no account lockout, by design) |
| G-15 | Low-Medium | Accounts | Notices of changes between the CEO and the Deputy missed the subject. | Fixed |
| G-16 | Low-Medium | Leave | Restricted (medical) leave types were visible to managers in reports. | Fixed |
| G-17 | Low-Medium | Complaints | A complaint naming both executives was accepted while a seat was vacant. | Fixed |
| G-18 | Low-Medium | Complaints | The "no handler" alert could go to an ineligible person. | Fixed |
| G-19 | Low | Complaints | Complaint delegations were not logged and could be edited. | Fixed |
| G-20 | Low | Files | A generic route could serve private storage. | Fixed |
| G-21 | Low | Notifications | Some emails and push messages named the employee concerned. | Fixed |
| G-22 | Low-Medium | Accounts | Granting a sensitive role kept existing credentials and sessions. | Sessions fixed; password kept by V40 (accepted) |
| G-23 | Low | Audit log | The attempted login and contract file names were visible to the system admin. | Fixed |
| G-24 | Low | Sign-in | Emails differing only in letter case could collide. | Fixed |
| G-25 | Low | API | Some requests checked permission after validating input. | Partly fixed |
| G-26 | Low | Approvals | At the last fallback the submitter could approve their own request. | Fixed |
| G-27 | Low | Approvals | Delegation checks compared ids loosely. | Fixed |
| G-28 | Low | Approvals | An approval-chain editor can remove steps from a chain. | Accepted risk: sensitive permission, HR only, audited |
| G-29 | Low | Leave | A medical leave type created without its restriction flag is not masked. | Accepted risk: configuration, HR only, audited |
| G-30 | Low | Notifications | A push subscription address could be re-registered by someone who knows it. | Fixed (internal addresses refused); re-registration accepted risk |
| G-31 | Low | Letters | A document type seeded earlier could keep manager visibility. | Fixed |
| G-32 | Low | Letters | The CEO could not list warning cases they had to decide. | Fixed |
| G-35 | Low | Sign-in | Sign-ins had no absolute lifetime. | Fixed |
| G-36 | Low | Store | Item requests had no readable number. | Fixed |
| G-38 | Low | Complaints | Accusing a parent department containing HR did not force the highest level. | Fixed |
| G-40 | Low (High with G-07) | Complaints | A new department head saw the department's past complaints. | Fixed |
| G-41 | Critical | Accounts | Changing an account's email and requesting a reset could take over the account. | Fixed |
| G-42 | Low-Medium | Letters | A recommender could decide their own warning. | Fixed |
| G-43 | Low-Medium | Custody | The person who counted could review their own count. | Fixed |
| G-44 | High | Accounts | Adding a first email to a used account allowed a takeover. | Fixed |
| G-45 | Medium | Attendance | HR could register its own device and push its own punches. | Fixed |
| G-46 | High | Attendance | A device could be registered to push punches for a colleague. | Fixed (second-person approval) |
| G-47 | High | Platform | Upper-case ids bypassed "not on oneself" checks. | Fixed |
| H-01 | Rule | Accounts | Resets by link; accounts without an email through a second person's approval. | Implemented |
| H-02 | Rule | Roles | Executive seats are moved only by a server command. | Implemented |
| H-03 | Rule | Roles | Organization and device management are sensitive; nobody makes themselves a manager. | Implemented |
| H-04 | Rule | Separation of duties | Nobody acts on their own record. | Implemented |
| H-05 | Rule | Roles | HR and system admin are never combined; a system admin is never a complaint delegate. | Implemented |
| H-06 | Rule | Complaints | A complaint's level is re-checked on forward and escalation (raise only). | Implemented |
| H-07 | Rule | Performance | The consistency report shows completion and a "uniform grades" flag only. | Implemented |
| H-08 | Rule | Performance | An evaluation is reassigned only to the employee's managers or HR. | Implemented |
| H-09 | Rule | Roles | The storekeeper role is granted by HR and the CEO only. | Implemented |
| H-10 | Rule | Performance | Evaluation monitoring belongs to the Deputy CEO. | Implemented |
| H-11 | Rule | Store | HR may hand over items when no storekeeper is active, never to itself. | Implemented |
| H-12 | Rule | Complaints | The "no handler" alert goes to an eligible HR member, otherwise to the Deputy, without content. | Implemented |
| H-13 | Rule | Reports | Restricted leave types appear as "leave" in department reports. | Implemented |
| H-14 (H-14b) | Rule | Complaints | The complaint escalation contact is set by the CEO or Deputy and must hold HR. | Implemented |
| H-16 | Rule | Attendance | Devices are pinned to one address; late or future punches are held for review by another person. | Implemented |
| H-17 | Rule | Leave | Managers see "leave", never a restricted leave type. | Implemented |
| H-18 | Rule | Complaints | The complainant's own head is excluded from confidential complaints. | Implemented |
| H-19 | Rule | Complaints | Complaint references are random, not sequential. | Implemented |
| H-20 | Rule | Roles | Executive roles are never combined with system admin. | Implemented |
| H-21 | Rule | Leave | Approved leave is shortened for future days only. | Implemented |
| H-22 | Rule | Complaints | A dedicated complaints key, required in production. | Implemented |
| H-24 | Rule | Store | HR hands over only when no storekeeper is active. | Implemented |
| H-25 | Rule | Complaints | Delegates stay excluded from complaints about an executive after a role change. | Implemented |
| H-26 | Rule | Organization | Nobody moves an employee into a department they head. | Implemented |
| H-27 | Rule | Complaints | Both the head at filing and the current head are excluded from a confidential complaint. | Implemented |
| H-28 | Rule | Leave | A holiday added on a past date never refunds leave automatically. | Implemented |
| H-29 | Rule | Accounts | Sensitive accounts without an email get one through a server command. | Implemented |
| H-30 | Rule | Complaints | Each complaint records the manager it was routed to. | Implemented |
| H-31 | Rule | Calendar | A company-wide override covering past days needs a second person. | Implemented |
| H-32 | Rule | Calendar | Any override covering past days needs a second person. | Implemented |
| H-33 | Rule | Calendar | An override for today counts as past once the workday has started. | Implemented |
| L-01 | Rule | Accounts | An account's email cannot be removed. | Implemented |
| L-A3 | Low | Files | File links issued before a password change are refused. | Fixed |
| L-ARR1 | Low | API | Unexpected list values in three requests caused server errors. | Fixed |
| L-CL1 | Low | Documents | Archived system documents (letters, certificates) could be deleted. | Fixed |
| L-DOC1 | Low-Medium | Leave | A leave type could store employee uploads under a system document type. | Fixed |
| L-SI1 | Low-Medium | Store import | A queued import did not re-check the uploader's permission. | Fixed |
| L-V28a | Low | API | Some "not found" answers were not translated. | Fixed |
| L-V29a | Medium | Approvals | A chain step held by an executive role still routed requests to the executive. | Fixed |
| L-V29d | Low | Approvals | A pending step stayed with a manager who later became an executive. | Fixed |
| L-V30a | Low | Complaints | An open complaint stayed routed to a department whose manager later became the CEO. | Fixed |
| L-V32a | Low | Platform | The permissions list showed untranslated names. | Fixed |
| M-1 | Low | API | Action flags could reveal that a hidden record exists. | Fixed |
| M-2, M-3, M-4, M-5, M-7, M-10, M-15 | Info | API | API details to document (where flags live, parameter names, export layouts). | Documented |
| M-6 | Rule | Contracts | The decider sees the salary on an open case only, and each view is audited. | Implemented |
| M-9 | Info | Approvals | The scope of the executives' "team" request list. | Resolved |
| M-12 | Low | Exports | A queued export did not re-check the requester when it ran. | Fixed |
| M-13 | Low | Audit log | Export filters were readable by the system admin. | Fixed |
| OBS-1 | Info | Platform | Some API errors were not returned as JSON. | Fixed |
| P-A01 | Low-Medium | Calendar | A schedule override could target oneself and was not audited. | Fixed |
| P-A02 | Low | Leave | Some leave cancellations were not audited. | Fixed |
| P-A03 | Low | Platform | Security headers are not sent by the application. | Accepted risk: added at the HTTPS proxy (checklist) |
| P-A04 | Low | Accounts | Long passwords were silently truncated. | Fixed |
| P-A05, P-A06 | Low | API | Unbounded id lists; a malformed cursor caused a server error. | Fixed |
| P-B01 | Low-Medium | Complaints | A complainant's own head holding HR could see a confidential complaint. | Fixed |
| P-B02 | Low | Complaints | A related-complaint link could point to a hidden complaint. | Fixed |
| P-B03 | Low | Complaints | Sequential complaint numbers revealed the total volume. | Fixed |
| P-B04 | Low | Complaints | Earlier content-free notices remain after a handler loses access. | Accepted risk: notices carry no content |
| P-B06 | Low | Complaints | A complaint attachment link works for 5 minutes for its holder. | Accepted risk: short-lived, bound to the user, logged |
| P-B07 | Medium | Deployment | Mail written to logs would expose reset links. | Fixed (production check) |
| P-B09, P-B10 | Low-Medium | Leave | Medical details visible to managers in steps and filters. | Fixed (with G-16) |
| P-B11 | Low-Medium | Audit log | Warning records were identifiable by the system admin. | Fixed |
| P-B14 | Low | Approvals | A submitter holding HR could approve the HR step. | Fixed |
| P-B15 | Low | Leave | Completed leave could be shortened retroactively. | Fixed |
| P-B16 | Low | Leave | Files could be attached to closed leave. | Fixed; a one-day window accepted |

## 4. Pre-launch checklist

Every item must be done and checked before go-live.

| # | Item |
|---|---|
| 1 | `APP_ENV=production` and `APP_DEBUG=false`; no demo data or demo accounts on the server. |
| 2 | The interactive API documentation is closed in production; a staging server is not public. |
| 3 | Private files are never served directly (`local.serve` off; checked by the production check). |
| 4 | HTTPS everywhere with HSTS; the proxy adds `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY` and `Referrer-Policy: no-referrer`; the refresh cookie and session cookie are `Secure`. |
| 5 | `CORS_ALLOWED_ORIGINS` lists the exact frontend address(es), never `*`; the frontend and the API share one site (e.g. `hr.example.com` and `api.example.com`). |
| 6 | A supervised queue worker and the scheduler run (otherwise mail, push, reminders and escalations stop). |
| 7 | `MAIL_MAILER` is a real mail service, never `log` or `array`. |
| 8 | A fresh `APP_KEY` and a fresh, dedicated complaints key are generated for production and backed up offline, separately from the data backups. |
| 9 | `TRUSTED_PROXIES` lists only the proxy's addresses. |
| 10 | The database user of the application does not own the tables, so the audit and complaint protections cannot be switched off. |
| 11 | Failed-job records are kept briefly; application logs are protected and rotated. |
| 12 | Daily encrypted, off-server backups of the database and the private files; a restore is tested every quarter. |
| 13 | The fingerprint device connection is decided and tested on the real device (including offline buffering) before `HR_DEVICE_PUSH_ENABLED` is switched on; until then it stays off. |
| 14 | `php artisan hr:production-check` passes. |
| 15 | The first system admin changes the initial password; the first CEO is set on the server. |

## 5. Operator responsibilities

The application enforces the rules above; the operator of the server is responsible for the environment:

- **HTTPS / TLS** with a valid certificate, modern protocols only, HSTS and the headers in checklist item 4.
- **Server hardening and updates:** operating-system, PHP, PostgreSQL and web-server security updates applied
  promptly; only the needed ports open; administrative access by key, limited to named people.
- **Backups:** the database, the private files directory **and** the keys (`APP_KEY`, the complaints key, the VAPID
  keys). Store the keys separately from the data backups: whoever holds both can read everything; whoever loses the
  complaints key loses every complaint.
- **Mail:** the system runs without email by default (`MAIL_ENABLED=false`, decision V37): notifications are in-app,
  and password resets go through HR (two-person request) or, for sensitive accounts, the operator's
  `php artisan identity:reset-password` command. To turn email on, set the `MAIL_*` settings and `MAIL_ENABLED=true`;
  use a reliable mail service with SPF, DKIM and DMARC for the sending domain, never the `log` mailer.
- **Fingerprint device network:** the device on an isolated network segment; the server accepts it only from its
  registered address; device registration and address changes are approved by a second person in the app.
- **Secret rotation:**
  - `APP_KEY`: move the old key to `APP_PREVIOUS_KEYS` and keep it there; never remove it;
  - the complaints key: never change it (complaints encrypted with it cannot be read with another key); an
    installation that still encrypts complaints with `APP_KEY` moves them once with `php artisan complaints:reencrypt`;
  - VAPID keys (push): changing them requires every browser to subscribe again;
  - the database and mail passwords: rotate with the provider and update the server configuration.
- **Log retention:** keep application and access logs for the agreed period, protected from other users, and delete
  them afterwards.
- **Initial passwords (decision V36):** there is no forced change at first sign-in, so an account's initial password
  (set by HR, by the go-live import, by a password-reset approval, or `HR_ADMIN_PASSWORD` for the first administrator)
  is known to whoever created the account. Hand it over privately and ask every user to change it right after their
  first sign-in; remove `HR_ADMIN_PASSWORD` from the server environment once the administrator has changed it.
- **Monitoring:** alert on the `/up` health check, queue backlog, failed jobs, disk space, certificate expiry and
  repeated failed sign-ins.

## 6. Independent testing

We recommend an independent penetration test of the production environment before go-live, covering the server
configuration and the application.

## 7. Reporting a vulnerability

Security contact: **to be set by the client**.

Report suspected vulnerabilities privately to the security contact, never in a public issue or forum. Include:

- what is affected (screen, address or feature) and the account type used;
- the steps to reproduce it and what happened;
- the possible impact;
- your contact details for follow-up.

Reports are acknowledged, assessed and fixed in order of severity; please allow time for a fix before disclosing
anything.
