# SECURITY_AUDIT.md: Phase 0 (map) + Phase 1 (exploit specs)

**Target:** `hr-back` @ `992a466` (Laravel 13, PHP 8.5, PostgreSQL 18), audited 2026-11-21. No code changed in Phase 0 or Phase 1. Owner decisions of 2026-11-21 are in §4; the Phase 1 results are in §6; the pre-launch checklist is in §7.
**Auditor stance:** independent. Code is the evidence; comments and docs are only used as *intent*.

## 0. Scope and method

| Item | Detail |
|---|---|
| Intent sources | `docs/archive/PHASE_9_PLAN.md` (V1–V23, authoritative), `SYSTEM_STUDY.md`, `PHASE_4/5/6/7_PLAN.md`, `ROADMAP_DECISIONS.md`, `FRONTEND_GUIDE.md`, the Arabic PDF (text extract), and the owner's business rules from the audit brief. PHASE_9 wins over the PDF. |
| Code sources | `src/Modules/*` (1,087 PHP files), `app/`, `config/`, `bootstrap/app.php`, `routes/*.php`, `database/migrations` (37), `database/seeders` (7), `vendor/laravel/framework` (ServeFile/ReceiveFile only). |
| Method | 1. `php artisan route:list --json` (all routes, incl. vendor). 2. Read every policy, gate, FormRequest `authorize()`, visibility service and resource per module. Five module areas were read in parallel by separate read-only reviewers. I re-read the headline findings against the code myself (see "verified by" in §3). 3. Two throwaway Pest probes on `hr_test_w1` (kept outside the repo, in the session scratchpad) for complaint findings G-01 and G-02. 4. One `tinker` query on `hr_test_w1` (G-27). 5. `composer audit`. |
| Not done | No full test suite, no concurrency run, no production `.env` review, no frontend (not in this repo), no dynamic exploitation (Phase 1). |
| Legend | Scope: **own** / **sub** (managed department subtree, self excluded) / **all** / **H** (handler of that complaint only) / **cnt** (aggregate counts) / **ov** (masked oversight) / **—** (none). Severity estimates are pre-exploit (Phase 1 confirms). Confidence: H / M / L. |

## 1. Inventory

### 1.1 Counts

| Thing | Count | Notes |
|---|---|---|
| Routes (all) | **303** | 286 under `/api/v1`; 8 `/iclock/*`; `GET/PUT storage/{path}`; docs (3) + `_scramble`; `/`, `/up`, `sanctum/csrf-cookie` |
| `/api/v1` routes behind `auth:sanctum` | 275 | 271 also have `account.usable`. The 4 without it are `auth/me`, `auth/me/locale`, `auth/change-password` and `auth/logout-all`. Inactive users are still blocked there: the Sanctum token callback rejects them and disabling revokes all tokens (`Identity/Providers/IdentityServiceProvider.php:44,66-74`). |
| Unauthenticated `/api/v1` routes | 11 | `auth/login`, `refresh`, `logout`, `forgot-password`, `reset-password`, plus 6 `signed` file routes (see 1.6) |
| Throttled routes | 12 | `auth/forgot`/`reset` 6/min; `auth/refresh`/`logout` 30/min; `/iclock/*` 600/min. **`auth/login` has no route throttle**; it is limited inside the action instead (G-14). |
| Controllers | 69 | |
| FormRequests | 181 | |
| Policies / access services | 32 files | plus `LetterAccess`, `RenewalAccess`, `EvaluationAccess`, `ComplaintVisibilityService`, `StepAuthority`, `AccountAuthority`, `RoleGrantGuard` |
| `Gate::policy` / `Gate::define` / `#[UsePolicy]` | 45 | Only one non-module gate: `viewApiDocs` (`app/Providers/AppServiceProvider.php:82`, true outside production) |
| Custom middleware | 2 | `EnsureAccountIsUsable` (alias `account.usable`), `SetLocaleFromHeader` |
| Eloquent models | 82 | 9 in Complaints, all without SoftDeletes |
| Roles | 6 | `employee`, `hr`, `ceo`, `deputy_ceo`, `system_admin`, `storekeeper` (`Identity/Enums/Role.php`). "Department head" is derived from `departments.manager_employee_id`. There is no owner, administration or auditor role (verified). |
| Permissions | 52 | 22 entries in `Permission::SENSITIVE` (with `.*` families); 4 in `SEAT_BOUND` (`Identity/Enums/Permission.php:80-93`) |
| Queued jobs | 2 | `Notifications/Jobs/SendWebPush`, `Notifications/Notifications/EmailNotification` (queued notification) |
| Artisan commands | 19 | 17 scheduled, plus `identity:grant-role` and `identity:revoke-role` (server-only seat moves) |
| Scheduled entries | 20 | `routes/console.php` (list in 1.4) |
| Listeners | 21 | |
| Notification classes | 2 | `InAppNotification` (database), `EmailNotification` (mail). Web Push goes through the `QueueWebPush` listener. |
| Migrations / seeders | 37 / 7 | DB triggers: complaint append-only/no-delete, level rank, approval_events no-truncate, executive seats |
| Admin/debug UIs | **none** | No Filament, Nova, Backpack, Telescope, Debugbar, Horizon, Livewire or Inertia in `composer.lock`. The only Blade view is `resources/views/docs/swagger.blade.php`. |

### 1.2 Default role → permission mapping (`Identity/Enums/Role.php:32-109`)

| Role | Default permissions |
|---|---|
| hr | employees.view_all, employees.manage, employees.view_financial, accounts.manage, organization.manage, contracts.view_all, contracts.manage, documents.view_all, documents.manage, document_types.manage, schedules.view_all, schedules.manage, settings.manage, audit.view, leave_types.manage, leave.view_all, leave_balances.manage, leave.record_any_date, approval_chains.manage, delegations.manage, requests.view_all, fault_reports.manage, attendance.view_all, attendance.manage, attendance.devices, store.manage_catalog, store.adjust_stock, store.view_all, custody.view_all, custody.write_off, inventory.manage, roles.grant_storekeeper, evaluations.view_all, evaluations.respond, performance.manage, **performance.monitor (SEAT_BOUND)**, department_reports.view_all, letters.templates.manage, thank_you.draft, warnings.manage, contracts.renewals.manage, circulars.publish_org, circulars.view_all, memos.view_all, issues.manage |
| ceo | employees.view_all, attendance.view_all, thank_you.draft, thank_you.approve |
| deputy_ceo | employees.view_all, attendance.view_all, warnings.decide, contracts.renewals.decide, performance.monitor |
| system_admin | attendance.devices, roles.manage, settings.manage, audit.view |
| storekeeper | store.manage_catalog, store.receive_stock, store.handover, store.view_all, custody.view_all, custody.manage |
| employee | (none; own-record access is derived in policies) |

**SENSITIVE** (CEO-only to add or remove): employees.view_all, employees.view_financial, employees.manage, accounts.manage, roles.manage, audit.view, evaluations.\*, performance.\*, department_reports.view_all, warnings.\*, thank_you.\*, letters.templates.manage, contracts.\*, documents.view_all, leave.view_all, requests.view_all, memos.view_all, circulars.view_all, approval_chains.manage, attendance.manage, leave.record_any_date, delegations.manage.

**Not sensitive but power-bearing:** `organization.manage` (creates department heads, G-07), `attendance.devices` (punch forging, G-05), `settings.manage` (weekend and grace minutes feed lateness and warnings), `custody.write_off`, `store.*`.

**SEAT_BOUND** (never movable via API): warnings.decide, contracts.renewals.decide, performance.monitor, thank_you.approve.

### 1.3 Middleware stack

`api` group: `SetLocaleFromHeader` appended (`bootstrap/app.php:20`).

Module route files apply `auth:sanctum` and `account.usable` per group.

`EnsureAccountIsUsable` blocks inactive accounts, accounts that must change their password, and so on. Sanctum tokens expire after 15 minutes (`expires_at` plus the token callback).

The refresh cookie (verified):
- HttpOnly, Secure by default, `SameSite=Strict`, `Path=/api/v1/auth`.
- Only its sha256 is stored.
- It rotates on use, with reuse detection that revokes the whole family (30 s grace, under a user-row lock): `Identity/Actions/RefreshSession.php:231-264`.

CORS has no `*`. There is no Sanctum `statefulApi()`: cookie/session API auth is never used.

### 1.4 Scheduled commands (`routes/console.php`)

| Schedule | Command | Security relevance |
|---|---|---|
| every min | heartbeat (cache) | `/up` health |
| daily | `queue:prune-failed --hours=720`, `model:prune RefreshToken`, `sanctum:prune-expired --hours=24` | Token hygiene. Pruning after 30 days of inactivity also drops refresh-reuse evidence (G-35). |
| 15 min | `workflow:process-deadlines` | Reminders and escalation up the tree, then HR. `FOR UPDATE SKIP LOCKED`. |
| monthly / daily / yearly | `leave:accrue-monthly`, `leave:grant-yearly`, `leave:carry-over`, `leave:complete` | |
| hourly | `attendance:finalize-days` | Absence and lateness notices |
| daily | `custody:process-counts` | |
| hourly | `complaints:process-overdue` | Normal and confidential complaints go to the HR director only; VC and ceo_accused get a reminder only (`Complaints/Actions/ProcessOverdueComplaints.php:196,200-203`) |
| 15 min / daily | `performance:month-end-alert`, `open-cycle`, `remind`, `escalate`, `year-end-summary` | |
| daily | `contracts:renewal-alerts`, `circulars:ack-reminders`, `warnings:response-deadlines` | 30-day alert goes to preparers and deciders only; 3-working-day reply window |

Manual (server only): `identity:grant-role`, `identity:revoke-role`, `attendance:recalculate`.

### 1.5 Notifications

Recipients are computed in each module's listener. `Notifications/Notifier.php` sends a **database** notification always, **mail** when the recipient has an email, and **Web Push** via `QueueWebPush`. Inactive recipients are skipped (`EmailNotification::shouldSend`, `SendWebPush` re-check). Push subscriptions are deleted on deactivation (`RemovePushOnDeactivation`).

| Family | Recipients | Push masked? | Payload | Note |
|---|---|---|---|---|
| complaint_\* | `ComplaintVisibilityService::recipients()` (parties dropped) | yes | generic text only, no number, name or level; link carries the complaint UUIDv7 | the id reveals filing time (Info) |
| warning_\* | HR (subject excluded); Deputy, or CEO when the subject is the Deputy; subject; recommender | yes (push) / **no (mail)** | employee name | G-21 |
| performance.evaluation_\* | employee, evaluator, HR | yes / no (mail) | month, name | objection does not exclude the evaluated person holding evaluations.respond (Low) |
| contract_renewal.\* | preparers (HR), deciders, employee | **no** | name, end date, recommendation or decision | G-21 |
| thank-you issued | recipient | no | number | |
| workflow steps / on-behalf / decided | approvers, delegates, requester, submitter | no | requester name, type, note | on-behalf notice to the employee verified (`SendWorkflowNotifications.php:156-186`) |
| leave recorded / cancelled / refunded / attachment missing | employee, manager (type hidden when restricted), HR, approvers | no | type, dates | `leave_attachment_missing` shows the type to approvers (Info) |
| identity (roles, account status, termination) | active CEO + active Deputy | no | user name, roles | G-15 |
| circulars, issues, attendance, store, custody, fault, department reports | as named | no | number, title, dates, counts | |

### 1.6 Files, exports, signed URLs, disks

| Item | Detail |
|---|---|
| Disks | `local` = `storage/app/private`, used for every HR file (`PrivateFiles`, `UploadEmployeeDocument`, `AttachmentStore`, `UploadComplaintAttachment` all set `DISK='local'`). It has **`serve => true`** (`config/filesystems.php:36`), which registers `GET`/`PUT storage/{path}` (G-20). The `public` disk is unused. `s3` is configured but unused. |
| Signed routes (all 5 min, `by` = requester id inside the signature, requester re-checked to be active and allowed at download time) | `attachments.file`, `documents.file`, `complaints.attachments.file` (decrypts; `no-store`; logged as `attachment_downloaded`), `contracts.file.download`, `employees.photo.download`, `letters.pdf`. Each is a bearer link for its 5 minutes. Only document and complaint downloads are logged; letter PDF downloads are not (Info). |
| PDF | mPDF letters (`Letters/Services/MpdfLetterRenderer.php`): every value escaped with `e()`, no remote images or URLs. Archived to `employee-documents/{emp}/uuid.pdf` on `local`. |
| HTML print | `GET handovers/{id}/print` (auth + policy, nosniff). Template escaping not reviewed (Phase 1). |
| CSV/XLSX export | none |
| Complaint encryption | `subject`, `description`, `closing_note` (`Complaints/Models/Complaint.php:157-159`), message body, attachment name: `encrypted` casts. Attachment bytes: `Crypt::encryptString` on disk. |

## 2. Authorization matrix (from code)

Columns: **Emp** = employee (own record), **DH** = department head (derived), **HR**, **CEO**, **Dep** = Deputy CEO, **SA** = system_admin, **SK** = storekeeper. Each cell is the scope. ✅ means it matches the rule; ⚠️ means a gap (see the G-ID). Roles stack: a DH who is also HR gets the union.

### 2.1 People, identity, organization

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Code | vs rule |
|---|---|---|---|---|---|---|---|---|---|
| Employee profile: view | own | sub, non-financial | all + financial | all, non-financial | all, non-financial | — | — | `Employees/Policies/EmployeePolicy.php:21-28`, resources | ✅ |
| Employee: create, update, photo | — | — | all (incl. self, except email) | — | — | — | — | `UpdateEmployeeRequest.php:367-384` | ⚠️ G-10 (self) |
| Sensitive-account email change | — | — | — | V7 actor | V7 actor | — | — | `UpdateEmployee.php:315-341` | ✅ V21; see §4 (e) |
| Terminate ordinary employee | — | — | all, not self | — | — | — | — | `TerminateEmployeeRequest.php:18-25` | ✅ |
| Terminate HR, SA, CEO or Dep | — | — | submit request (202) | approve, not the subject | approve, not the subject (CEO case: Dep) | — | — | `DecideTerminationRequest.php:41-78` | ✅ V19 |
| Contracts: view | own | — | all | — | — | — | — | `ContractPolicy.php:19-27` | ✅ |
| Contracts: create, update, delete | — | — | all, **incl. own** | — | — | — | — | `ContractPolicy.php:29-42` | ⚠️ G-10 |
| Accounts: disable, enable, reset | — | — | ordinary accounts (**plaintext temp password**) | Dep, HR, SA accounts (emailed link) | CEO, HR, SA accounts (link) | — | — | `AccountAuthority.php:21-50`, `IssueTemporaryPassword.php:49-66` | ✅ V7; ⚠️ G-03 |
| Create employee-less account | — | — | — | system_admin only | — | — | — | `CreateUserAccount.php:292` | ✅ V20b |
| Grant ceo/dep/hr/sa role | — | — | — | all, not self; **can remove and re-grant deputy_ceo** | — | — | — | `RoleGrantGuard.php:53-78,147-163` | ⚠️ G-06 |
| Grant storekeeper | — | — | all | all | — | **all** | — | `RoleGrantGuard.php:89` | ⚠️ Info (V5 says HR) |
| Edit role permissions | — | — | — | sensitive + SA role | — | ordinary only, not own role, not grantable roles | — | `SyncRolePermissions.php:132-208` | ✅ V8/V20b/V21 |
| Departments: set manager | — | — | all (`organization.manage`, ordinary) | — | — | — | — | `Organization/Policies/DepartmentPolicy.php:26-34` | ⚠️ G-07 |
| Audit log: read | — | — | all values | — | — | metadata, private values hidden | — | `Shared/Http/Resources/AuditLogResource.php:49-62` | ✅ V11; ⚠️ G-23 |
| Settings | — | — | settings.manage; complaint keys need the hr role | — | — | settings.manage | — | `UpdateSettingsRequest.php:59-121` | ⚠️ G-02 |

### 2.2 Requests and approvals

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Code | vs rule |
|---|---|---|---|---|---|---|---|---|---|
| Submit leave, hourly leave, item, correction, admin need, memo | own | on behalf of sub | `leave.record_any_date`: record approved leave for anyone except self | own | own | own | own | `LeaveSpecRequest.php:25-43`, `*Policy::createFor` | ✅; ⚠️ G-25 (unknown id answers 422, not 403) |
| View request and status | own + submitted by them | sub | all (`*.view_all`) | decider only | decider only | — | item requests: store.view_all | `Models/*::isVisibleTo` | ✅ |
| Decide approval step | — | step 1 (manager) | HR step | last resort | as chain | — | — | `Workflow/Services/StepAuthority.php:25-63`, re-checked under lock `ApprovalEngine.php:337-350` | ✅ no self-approval; ⚠️ G-26 |
| Own request of a manager | goes to their superior | | | | | | | `ApproverResolver.php:81-92` | ✅ |
| Delegation | — | own (logged) | any delegator (delegations.manage, sensitive) | — | — | — | — | `DelegationPolicy.php:22-25`, `CreateDelegation.php:54` | ✅; ⚠️ G-27 |
| Edit approval chain | — | — | all (approval_chains.manage, sensitive) | — | — | — | — | `ApprovalChainPolicy.php` | ✅; ⚠️ G-28 (no structural guard) |
| Leave balances: adjust, entitlements | — | view sub | all, **incl. self** | — | — | — | — | `Leave/Policies/LeaveBalancePolicy.php:35-38` | ⚠️ G-10 |
| Memo → leave / issue | own | sub | convert (issues.manage) | — | — | — | — | `Memos/Actions/SubmitMemo.php:55-64`, `ConvertMemo.php:49-55` | ✅ medical refused by flag; ⚠️ G-29 |

### 2.3 Attendance, store, custody

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Code | vs rule |
|---|---|---|---|---|---|---|---|---|---|
| Attendance: view | own | sub | all | all | all | — | — | `AttendanceViewPolicy.php:57-68` | ✅ |
| Punches: manual add, edit, void, link | — | — | all, **incl. own** | — | — | — | — | `AttendanceViewPolicy.php:70-73` | ⚠️ G-10 |
| Devices: register, edit allow-list | — | — | all | — | — | **all** (not sensitive) | — | `AttendanceDevicePolicy.php:13-31` | ⚠️ G-05 |
| `/iclock` push | device serial + IP allow-list only | | | | | | | `Attendance/Services/DevicePush/DeviceGate.php:20-53` | ⚠️ G-04 |
| Stock receipt | — | — | — | — | — | — | all | `ReceiptRequest.php:13` | ✅ |
| Stock adjust, close request | — | — | all | — | — | — | — | `AdjustmentRequest.php:13`, `ItemRequestPolicy.php:85` | ✅ |
| Handover (deducts stock) | — | — | — | — | — | — | all, **incl. to self, direct with no request** | `HandoverPolicy.php:19-24`, `HandoverService.php:105-122,206,256` | ✅ deduct only at handover, ≥0 CHECK, row locks (`StockLedger.php:35-69`, migration `2026_11_20_200000:251-280`); ⚠️ G-11 |
| Custody: view | own | sub / follower | all | — | — | — | all | `CustodyPolicy.php:44-104` | ✅ |
| Custody: return, transfer | — | — | — | — | — | — | all, **incl. to self** | `TransferCustody.php` | ⚠️ G-11 |
| Custody: write-off, damaged decision | — | — | all, **incl. own custody** | — | — | — | — | `WriteOffCustody.php`, `DecideDamagedReturn.php` | ⚠️ G-10 |

### 2.4 Letters, contracts, performance, communication

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Code | vs rule |
|---|---|---|---|---|---|---|---|---|---|
| Warning: recommend | — | sub | ✅ | — | — | — | — | `WarningIndexRequest.php` | ✅ |
| Warning: record, propose, inform | — | — | all, not the subject | — | — | — | — | `WarningRequest.php`, `LetterAccess.php` | ✅ |
| Warning: decide | — | — | **never** | cases about the Dep only | all others (incl. about the CEO), not the subject | — | — | `LetterAccess.php:94-111`, re-checked `DecideWarning.php:40-44` | ✅ V3/V18/V20; ⚠️ G-32 (CEO can't list) |
| Warning: view, respond | own after "recorded" (respond) | recommender | all | about-Dep cases | all | — | — | `WarningResource`, `ListWarnings.php:27-42` | ✅ |
| Renewal: recommend, inform | — | **—** | all, not the subject | — | — | — | — | `Contracts/Services/RenewalAccess.php` | ✅ |
| Renewal: decide | — | — | never | about the Dep | all others, not the subject | — | — | `RenewalAccess.php`, actions under lock | ✅ |
| Thank-you: draft | — | **—** | all, not self | all, not self | — | — | — | `ThankYouLetterIndexRequest` | ✅ |
| Thank-you: approve | — | — | — | all except letters to the CEO | letters to the CEO only | — | — | `LetterAccess::canApproveThankYou`, `IssueThankYouLetter.php:42` | ✅ V10 |
| Thank-you: see | own issued | summary only, no PDF | all | all | letters to the CEO | — | — | `ThankYouLetterResource.php` | ✅ |
| Evaluation: fill, submit | — | sub (assigned evaluator) | Administration forms; **reassign to anyone** | — | — | — | — | `EvaluationAccess.php:44-55`, `ReassignEvaluator.php:37` | ⚠️ G-12 |
| Evaluation: view | own (after submit), acknowledge, comment | sub incl. drafts | all | — (unless manager) | consistency report only | — | — | `EvaluationAccess.php:107` | ✅; ⚠️ G-13 |
| Department report | — | own department (write); parents (read) | all (read) | — | cycles (monitor) | — | — | `DepartmentReportPolicy.php` | ✅; ⚠️ G-16 |
| Circular: publish | — | own subtree | org-wide | — | — | — | — | `CircularPolicy::publish` | ✅ |
| Documents | own | non-financial, manager-visible types | all | — | — | — | — | `EmployeeDocumentPolicy.php` | ✅ (system types locked); ⚠️ G-31 |

### 2.5 Complaints (`Complaints/Services/ComplaintVisibilityService.php`, `LevelResolver.php`, `ComplaintRouter.php`)

| Actor | normal | confidential | very_confidential | ceo_accused | vs rule |
|---|---|---|---|---|---|
| Complainant | complainant view (shared messages and attachments) | same | same | same | ✅ |
| Accused / party / member of accused department | — (status only if disclosed after close) | — | — | — | ✅ |
| Department head (routing manager, nearest eligible upward; never the CEO or Dep) | H until forward or escalation; keeps seeing closed ones live | — | — | — | ✅; ⚠️ G-40 |
| HR member (hr role + employee record) | H after forward, escalation or bypass | H, except HR inside the accused manager's subtree (`:346-376`) | — | — | ✅; ⚠️ G-09 |
| HR director (setting) | H + escalation target | H | — | — | ⚠️ **G-02** (not re-checked against the hr role) |
| CEO | — | — | H | — | ✅ |
| CEO delegate | — | — | H unless the CEO or Dep is a party (`:399-431`) | — | ⚠️ **G-01**, G-08 |
| Deputy CEO | cnt + ov | cnt + ov | cnt + ov; nothing if a party | H | ✅ V15/V16/V23 (masked, HMAC reference, assigned-handler label, reference-only filter) |
| system_admin (alone) | — | — | — | — | ✅; ⚠️ G-08 when combined with hr or as a delegate |
| Storekeeper / other | — | — | — | — | ✅ |

Other complaint controls verified:
- **Forced level:** server-side only (`FileComplaint.php:55`, `LevelResolver.php:50-98`).
- **No lowering:** DB rank trigger (`2026_11_20_210000_create_complaints_tables.php:205-229`, updated in `2026_11_21_110000_role_model_v2.php:80`).
- **No delete or truncate:** no route, no SoftDeletes, triggers (`:180-249`).
- **Every read logged:** list, show, messages, attachment list and download are all written to `complaint_access_logs`.
- **Never in `audit_logs`:** `AuditLogger` throws on complaint subjects (`Shared/Services/AuditLogger.php:38-41`).
- **Notifications:** content-free.
- **Authorization order:** `authorize()` runs before validation in every complaint FormRequest.

## 3. Gaps

**How each gap was verified ("Verified" column):**
- **P** = probe test run on `hr_test_w1`.
- **R** = code read by a module reviewer.
- **R+** = code read, and the cited lines then re-read by the lead auditor.
- **T** = tinker query.

| ID | Sev. | Title | Evidence (file:line, under `src/Modules/` unless given in full) | Verified | Conf. |
|---|---|---|---|---|---|
| G-41 | **CRITICAL** (owner) | **Email change + reset link = account takeover.** Changing an account's email (PATCH `employees/{id}` syncs the login email) and then requesting a reset link hands the account to whoever controls the new address. Ordinary accounts: HR (employees.manage) can do it to any employee, a complainant included, and **defeats the H-01 fix**. Sensitive accounts: a V7 actor holding `employees.manage` (reachable by role stacking, see Phase 1) can do it, e.g. CEO → Deputy. Today the old address gets no notice, and nothing confirms the new one. **Proposed fix (owner):** an email change must (1) notify the OLD address, (2) require confirmation from the NEW address before it takes effect, (3) block reset links to an address changed in the last 72 h, (4) for ceo / deputy_ceo / hr / system_admin accounts, be possible only through a server command. | `Employees/Http/Requests/UpdateEmployeeRequest.php:25-41`; `Employees/Actions/UpdateEmployee.php:265-294`; `Identity/Actions/SendPasswordResetLink.php` | owner finding; Phase 1 proves the chain | H |
| G-01 | **High** | A CEO complaint delegate sees a very-confidential complaint **against the Deputy CEO** once the Deputy's account is disabled (likewise for the CEO). The "executive is a party" check only considers *active* seat holders, while filing forces the level using `hasRole`, which ignores `is_active`. | `Complaints/Services/ComplaintVisibilityService.php:399-408` (`usersWithRoles` filters `is_active=true` at `:441-443`); `Complaints/Services/LevelResolver.php:58` | P, R+ | H |
| G-02 | **High** | The HR director setting (`complaints_escalation_user_id`) is checked against the hr role only when it is saved. A former HR member stays in the HR pool and remains the escalation target after losing hr, so they can be moved to deputy_ceo, ceo or system_admin while still seeing normal and confidential complaints. Any HR member can also set the director to themselves. | `Complaints/Services/ComplaintSettings.php:20`; `ComplaintVisibilityService.php:311-312`; `Shared/Http/Requests/UpdateSettingsRequest.php:115-121`; no listener on role change (grep) | P (first step), R | H / M for the role-change step |
| G-03 | **High** | HR can silently take over any **ordinary** account. A temporary password is returned in plaintext and nothing notifies the user. That reaches complainants (including complaints against HR, which are VC), department heads (approvals, evaluations) and storekeepers (deliveries). This is a V7 design trade-off. | `Identity/Actions/IssueTemporaryPassword.php:59-66`; `Employees/Http/Controllers/EmployeeController.php:103` (on create) | R+ | H |
| G-04 | **High**: **DEFERRED, connection method to be decided** (the tests stay as documentation of the decided rules; `/iclock` is off by default) | `/iclock` device authentication is the device serial (visible on the device) plus the source IP only: no secret, no signature. Anyone behind an allow-listed IP or range (up to /24) can forge ATTLOG punches for any PIN, dated up to 2 years back, 5,000 lines per request. Forged punches bypass the correction workflow and record no actor. | `Attendance/Services/DevicePush/DeviceGate.php:20-53`; `Attendance/Actions/ReceiveDevicePush.php:30-56`; `Attendance/Services/PunchRecorder.php:33-129` | R+ | H. ASSUMPTION: devices sit behind a shared office NAT IP. |
| G-05 | Med-High | `attendance.devices` is not sensitive and is held by system_admin. Registering a device or editing `allowed_ips` enables G-04 from any IP, which defeats V21's reason for making `attendance.manage` sensitive. | `Identity/Enums/Permission.php:80-87`; `Identity/Enums/Role.php` (system_admin); `Attendance/Policies/AttendanceDevicePolicy.php:13-31` | R+ | H |
| G-06 | **High** (owner re-rate: breaks decision (b)) | The CEO can remove `deputy_ceo` from the Deputy and grant it to someone else through `PUT users/{u}/roles`, so the CEO picks their own overseer. V20 says seats are reassigned on the server only. | `Identity/Services/RoleGrantGuard.php:53-78,147-163` (only checks that the seat is free); `Identity/Actions/SyncUserRoles.php:40-57` | R+ | H |
| G-07 | **High** (owner re-rate, combined with G-40: HR sets itself as manager → reads past complaints) | `organization.manage` (ordinary, not sensitive, no self check) sets `manager_employee_id`. That creates a department head, with subtree profiles, first-stage approvals, evaluations, complaint routing and party status. HR can make itself (or anyone) manager of the root department. A manager change also reroutes complaints with no complaint log entry. | `Organization/Policies/DepartmentPolicy.php:26-34`; `Organization/Services/DepartmentRules.php:120-131` | R | H |
| G-08 | Medium | A system admin can end up seeing complaint content. `hr` + `system_admin` on one account is allowed (only ceo/deputy + hr is blocked), and a CEO delegate may hold system_admin. | `Identity/Services/RoleGrantGuard.php:107-123`; `Complaints/Actions/CreateComplaintDelegation.php:34-47`; `ComplaintVisibilityService.php:426-431` | R | H. ASSUMPTION: the rule covers stacked roles. |
| G-09 | Medium | The forced level is frozen at filing. If the accused later becomes HR, Deputy or CEO, or becomes the complainant's manager, forward and escalation still use the old level. Only a raise re-checks it live. | `Complaints/Actions/FileComplaint.php:54-66`; `Complaints/Actions/ForwardComplaint.php:255`; `Complaints/Actions/ProcessOverdueComplaints.php:196`; `Complaints/Actions/RaiseComplaintLevel.php:173` | R | H (whether it breaks a rule is a question) |
| G-10 | Medium | **HR acts on its own records.** The rule is "nobody acts on their own account", but HR can, for itself: adjust its leave balance and entitlements (`Leave/Policies/LeaveBalancePolicy.php:35-38` ignores `$employee`), shorten its own leave, add, edit or void its own punches (`Attendance/Actions/RecordManualPunch.php:35-50`, `VoidPunch`, `LinkUnmatchedPunches`), create, edit or delete its own contract (`Employees/Policies/ContractPolicy.php:29-42`), edit its own employee record except email (`UpdateEmployeeRequest.php:367-384`), and write off its own custody (`Custody/Actions/WriteOffCustody.php`, `DecideDamagedReturn.php`). Manual punches ignore closed or finalized periods. All of this is audited, none of it blocked. | as listed | R+ (balance), R | H |
| G-11 | Medium | The storekeeper can hand items to themselves with no request (direct handover needs only a free-text reason) and can transfer any custody to themselves. With `receive_stock`, they can create stock and take it. | `Store/Services/HandoverService.php:105-122,293-301`; `Store/Http/Requests/DirectHandoverRequest.php:15`; `Custody/Actions/TransferCustody.php` | R | H |
| G-12 | Medium | HR can reassign an evaluation to **any** active employee, who then gets lasting read access to the scores, comments and HR's response. Rule: visible only to the employee, their managers and HR. | `Performance/Actions/ReassignEvaluator.php:37`; `Performance/Services/EvaluationAccess.php:55,107` | R+ | H |
| G-13 | Medium | The consistency report gives the Deputy per-evaluator grade distributions and `uniform_months`, by name, from 3 forms up, filterable to one month. Combined with `employees.view_all`, individual grades can be deduced. Rule: the Deputy gets aggregate counts only. | `Performance/Actions/ShowConsistencyReport.php` (`evaluators()`, `uniformMonths()`) | R | M-H. ASSUMPTION: "counts" excludes grade histograms. |
| G-14 | Medium | Login is throttled only per (login, IP), 5 per 60 s, inside the action, with no route throttle. This allows password spraying and distributed guessing. Every failure writes an `audit_logs` row, so unauthenticated traffic makes the log grow without bound. | `Identity/Actions/Login.php:44-52,87-94`; route list (`auth/login`: `api` only) | R+ | H |
| G-15 | Med-Low | V9: when the CEO and the Deputy act on each other (disable, role removal), only the acting seat holder is notified. Recipients are computed after commit from *active* holders. | `Identity/Listeners/NotifyProtectedRolesChanged.php:27`; `NotifyAccountStatusChanged.php:31`; `NotifySensitiveIdentityChanges.php:49` | R | H |
| G-16 | Med-Low | Department reports list each employee's leave by type, including restricted (sick, maternity) types, to the department's managers and those of every parent department. Elsewhere managers never see restricted types (E8). | `DepartmentReports/Sections/LeaveSection.php` (`compile()`, `type()`) vs `Leave/Actions/LeaveCalendar.php:50` | R | M. ASSUMPTION: E8 applies to reports. |
| G-17 | Low-Med | "Naming both the CEO and the Deputy is refused" is implicit: it relies on the router finding no handler. With a vacant Deputy seat, the complaint is accepted and waits for a Deputy who is a party, forever. | `Complaints/Services/ComplaintRouter.php:205-211`; no explicit check in `LevelResolver` or `PreviewComplaintLevel` | R | M-H |
| G-18 | Low-Med | The V22 "no eligible handler" alert goes to the HR director precisely when the director is not eligible (for example, inside the accused manager's subtree). The alert is content-free but carries the complaint id. | `Complaints/Notifications/ComplaintNotifier.php:246-269` | R | H. ASSUMPTION: "if eligible" means eligible to handle. |
| G-19 | Low | CEO complaint delegations are "logged" only as their own row. Nothing is written to any log, the table allows UPDATE at DB level (only DELETE and TRUNCATE are blocked), and `reason` is plaintext. | `Complaints/Actions/CreateComplaintDelegation.php`, `RevokeComplaintDelegation.php`; `database/migrations/2026_11_20_210000_create_complaints_tables.php:238` | R | H |
| G-20 | Low | `local` disk `serve => true` exposes `GET` and `PUT storage/{path}` over `storage/app/private`, where every HR file lives, guarded only by an APP_KEY signature. Nothing generates such URLs today; any future `temporaryUrl()` or `temporaryUploadUrl()` would bypass every policy. | `/home/moh/Projects/HR/hr-back/config/filesystems.php:36`; `vendor/.../Filesystem/ServeFile.php:27`, `ReceiveFile.php:28` | R+ | H |
| G-21 | Low | Mail is never masked, so warning emails name the employee. `contract_renewal.*` is not in the push mask list, so the lock screen shows the name plus the recommendation or decision. Recipients are correct. | `Notifications/Notifications/EmailNotification.php` (`toMail`); `Notifications/Listeners/QueueWebPush.php:21` | R | H |
| G-22 | Low-Med | Granting a sensitive role (hr, deputy_ceo, …) does not reset the account's credentials or sessions, which chains with G-03 (an account HR already controls keeps working after promotion). | `Identity/Actions/SyncUserRoles.php:57-71` | R | H |
| G-23 | Low | V11 redaction misses meta `login` (the raw attempted login; it can be a password typed in the wrong field) and meta `file` (the contract's original file name), so both are shown to the system admin. | `Identity/Actions/Login.php:91`; `Employees/Actions/DownloadContractFile.php:36`; `Shared/Http/Resources/AuditLogResource.php` (`PRIVATE_FRAGMENTS`) | R | H |
| G-24 | Low | Login lookup matches `lower(email)` OR `employee_number` and takes `first()` with no ORDER BY. HR can create an employee whose number equals the CEO's email and make the CEO's login resolve to the wrong row (denial of service). | `Identity/Actions/Login.php:81-84` | R | M |
| G-25 | Low | **Authorize-before-validation rule broken.** (1) `LeaveSpecRequest` returns true for an unknown employee id, so the answer is 422 (unknown) vs 403 (forbidden). (2) `ListEmployeesRequest` and `PaginationRequest` have no `authorize()`; the Gate runs after validation. (3) `PUT roles/{abc}/permissions` gives a 500 (bigint binding before `authorize()`; the SQL is shown when APP_DEBUG=true). (4) Route-model binding answers 404 vs 403 on many `{id}` routes (UUIDv7 ids, low value). | `Leave/Http/Requests/LeaveSpecRequest.php:39-42`; `Employees/Http/Requests/ListEmployeesRequest.php`; T (22P02 on `hr_test_w1`) | R, T | H |
| G-26 | Low | When a step falls to last resort, the earlier-approver exclusion is dropped. A manager who also holds hr can then approve the HR step of a request they submitted on someone's behalf (when there is no other HR user and no CEO). | `Workflow/Services/ApproverResolver.php:110-119,188-191,219-222` | R | M |
| G-27 | Low | `delegations.manage` lets HR make itself any manager's delegate (the delegate may be anyone active, including a subordinate or peer of the requester) and take the first-stage decision. It is logged and sensitive. | `Workflow/Policies/DelegationPolicy.php:22-25`; `Workflow/Http/Requests/StoreDelegationRequest.php:68-71` | R | H |
| G-28 | Low/Info | Approval chains have no structural guard. A holder of `approval_chains.manage` can drop the manager or HR step, route straight to the CEO or Deputy, or deactivate a chain, which blocks every submission of that type. Changes are audited, and submitted requests keep their snapshot. | `Workflow/Http/Requests/SyncApprovalChainStepsRequest.php:119-148` | R | H |
| G-29 | Low | A leave memo is refused only via the `attachment_restricted` flag or the attachment rule. A sick-type leave type created without the flag slips through a memo, and its text is then visible to managers. | `Memos/Actions/SubmitMemo.php:55-64`; seeded flags `database/seeders/LeaveSetupSeeder.php:26,37` | R | M |
| G-30 | Low | A push subscription upsert keyed on the endpoint moves it to whoever posts that endpoint. The endpoint may be any https URL (limited server-side request forgery; the body is encrypted). | `Notifications/Actions/SavePushSubscription.php`; `PushSubscriptionRequest` (`url:https`) | R | M |
| G-31 | Low | `HrContentSeeder` adopts an existing type with the same Arabic name and locks it with its old `visible_to_manager` flag. If that flag was true, managers could see archived warnings and thank-you letters. | `database/seeders/HrContentSeeder.php:49-53` | R | M |
| G-32 | Low | The CEO cannot list the warning cases about the Deputy that they must decide; they can only open one from the notification. Renewals do this correctly. | `Letters/Actions/Warnings/ListWarnings.php:27` | R | H |
| G-33 | Low | Forgot-password sends its mail synchronously (not queued), so timing or a mail failure (500) can reveal whether an account exists. `change-password` is not throttled, so `current_password` becomes a guessing oracle for anyone holding a token. | `Identity/Actions/SendPasswordResetLink.php`; routes | R | M. ASSUMPTION: the mailer is synchronous. |
| G-34 | Low | API docs (`/docs/api`, `/docs/api.json`, `/docs/swagger`) are open to anyone, unauthenticated, in every non-production environment (staging included). `.env.example` sets `APP_ENV=local` and `APP_DEBUG=true`, and in `local` `DatabaseSeeder` seeds demo accounts with the password `password1`. | `app/Providers/AppServiceProvider.php:82`; `database/seeders/DatabaseSeeder.php:24`, `DemoDataSeeder.php:15` | R+ | H (depends on deployment) |
| G-35 | Low | No absolute session lifetime: a refresh family that keeps refreshing never expires. Pruning after 30 days drops reuse evidence. | `Identity/Actions/RefreshSession.php:255`; `routes/console.php` | R | H |
| G-36 | Low/Info | Item requests have no human-readable request number, and the handover print does not show the request. Rule: "records … request number". Item, quantity, recipient, date and handed-over-by are recorded. | item_requests migration; `Store/Services/HandoverPrintView.php` | R | H |
| G-37 | Info | With no storekeeper, approved item requests stall: HR has no `store.handover` or `receive_stock`, cannot grant itself the role, and the "ready" notice goes to storekeepers only. | `Identity/Enums/Role.php`; `Notifications/Listeners/SendStoreNotifications.php:47-58` | R | H |
| G-38 | Low | Accusing a parent department that contains HR, when the parent itself is not flagged `is_admin_hr`, does not force very_confidential. HR members become parties, so the complaint usually waits rather than leaks. | `Complaints/Services/LevelResolver.php:80,116-128` | R | M |
| G-39 | Info | Members of the "CEO's office" named individually are not forced to ceo_accused; only the CEO, or a department the CEO manages, is. | `LevelResolver.php:50,88-97` | R | H. ASSUMPTION: the "office" is the department the CEO manages. |
| G-40 | Low (High in combination with G-07) | A newly assigned department manager immediately sees past normal complaints of that department, closed ones included (routing uses the current manager). | `ComplaintVisibilityService.php:167-191` | R | H |

| G-44 | **High** (owner finding) | **Adding a FIRST email to a used no-email account bypasses G-41.** HR adds an address it controls, confirms it itself, then sends a reset link, taking over the account (for example a complainant without an email). **Owner rule:** adding a first email to an account that has ever logged in goes through the same two-person approval as a no-email reset (the CEO or the Deputy, never a party to an open complaint of that employee, never the subject); the normal G-41 confirmation follows. An account that never logged in gets a first email normally. | `Employees/Actions/UpdateEmployee.php` (email sync), `Identity` email-change flow | owner finding; spec in §6.4 | H |
| G-46 | **High** (owner rule) | **Rogue device.** An HR member registers a device, or changes an existing device's allowed IP, to an address they control and pushes forged punches for a **colleague** (G-45 covers only self-punching). **Rule:** a new device, or any allowed-IP change, stays inactive until a **second person** approves it (the CEO, the Deputy or another HR member; never the person who made the change). Until then every punch from it is **quarantined**. The CEO and the Deputy are notified of every registration and allowed-IP change. | `Attendance` device endpoints | owner; spec in §6.6 | H |
| G-47 | **High** (owner rule, systemic) | **Canonical UUIDs.** Self and party checks compared the raw request string with stored ids, while validation and PostgreSQL accept an upper-case UUID (G-07, G-10, G-11, P-A01 bypasses). **Rule:** normalize every UUID to lower case at the boundary (route binding and request validation), once; self and party checks compare loaded models or normalized keys. | see the grep list in §6.6 | auditor + owner; sweep spec | H |
| G-42 | Low-Med (owner promotion) | A Deputy CEO who manages a department can **decide a warning they recommended themselves**. Only the subject is barred from deciding. Recommender and decider should differ (two-person rule); with the Deputy as recommender, the CEO decides (or the case waits). | `Letters/Policies/LetterAccess.php:94-111`; `Letters/Actions/Warnings/DecideWarning.php:40-44` | R | H |
| G-43 | Low-Med (owner promotion) | `ReviewInventoryCount` does not check that the reviewer differs from the counter or follower, so one person can count and approve their own inventory count. | `Custody/Actions/ReviewInventoryCount.php` | R | H |

**Awaiting frontend input (hr-front, from the frontend teammate):** the `npm audit` result, the list of `v-html` / `innerHTML` / `dangerouslySetInnerHTML` uses, and where the auth token is stored (memory vs `localStorage`; the refresh token is an HttpOnly cookie on the API side). Not assessed until received.

**Info items (no gap ID):**
- `performance.monitor` is SEAT_BOUND yet also in HR's defaults (`Role.php:71`), so nobody, the CEO included, can remove it from HR. No extra exposure, since HR already sees all evaluations.
- system_admin `settings.manage` covers weekend days and attendance grace minutes, which feed lateness, absences and warnings.
- The `ListAuditLogs.php:24` `not like 'complaint%'` filter is a no-op (morph classes are fully qualified class names). The real guard is `AuditLogger`.
- Handlers see actors' IP addresses in a complaint's access log.
- The complaint UUIDv7 in notifications reveals the filing time.
- `ComplaintReference::resolve` scans every complaint on each call (DoS and performance risk).
- The complaint level preview is an oracle for whether someone is HR, CEO, Deputy or a manager.
- `accused-options` lists every active employee and department to anyone with an employee record.
- Creating a complaint attachment link and reading the oversight list are not logged.
- Letter PDF downloads are not audited.
- CEO and Deputy can open any employee's request history (filtered to corrections) via `attendance.view_all` (`Requests/Http/Requests/RequestHistoryRequest.php:48`).
- The approval-decisions list can include requesters outside the viewer's subtree (`ListApprovalDecisionsRequest.php:244-250`, masking not traced).
- An employee's own draft evaluation passes acknowledge authorization, then fails with 422 (reveals that a draft exists).
- The warning-decided text always says "Deputy CEO", even when the CEO decided.
- Sanctum `guard => ['web']` is unused (suggest `[]`).

**Verified as matching the rules (highlights):**
- **Approvals:** no self-approval; a manager's own request goes up the tree; V12 (no rerouting for a manager on leave).
- **On-behalf submissions:** the real submitter is recorded and the employee is notified.
- **Stock:** deducted only at handover, with DB `CHECK ≥ 0` and row locks.
- **Warnings:** pipeline order, the HR-never / subject-never / seat cross-check, vacant seat → pending.
- **Renewals:** same pattern; the 30-day alert never reaches managers; V13.
- **Thank-you letters (V10):** as specified.
- **Complaints:** the level matrix, the party exclusion everywhere, the no-delete triggers, encryption, the separate access log, and V15/V16/V23 masking.
- **Executive seats (V20, V20b):** DB-enforced. `executive_seats` has PK `seat`, UNIQUE `user_uuid`, UNIQUE `employee_id`, with a trigger on `model_has_roles` (`database/migrations/2026_11_21_130000_create_executive_seats.php`, `2026_11_21_130100_executive_seats_per_person.php`).
- **Accounts and permissions:** V7, V8, V19, V21 and the last-system-admin guard.
- **Refresh tokens:** rotation and reuse detection.
- **Signed URLs:** re-check the requester at download.
- **Supply chain:** no debug or admin packages installed.

## 4. Needs human decision

**Status:** decisions taken by the owner on 2026-11-21 are marked **DECIDED**, with the owner's wording quoted. Items (a) to (f) are the known open items, kept verbatim. ASSUMPTION markers stay where the decision still leaves a reading to confirm.

| ID | Item | Code today | Decision |
|---|---|---|---|
| (a) | A complaint naming both the CEO and the Deputy CEO is refused (business decision). | Implicit: the router finds no handler. With a vacant Deputy seat the complaint is **accepted** and waits forever (G-17). | **DECIDED:** "Confirmed: refuse explicitly; a vacant seat must not change that (fix G-17)." |
| (b) | The Deputy CEO deciding warnings, renewals and approving terminations ABOUT THE CEO is a conflict of interest (alternative: handled outside the system by the owner or a board). | Built as the default (`LetterAccess.php:94-111`, `RenewalAccess`, `DecideTerminationRequest.php`). | **DECIDED:** "Keep as default (owner to confirm later), but fix G-06 now." |
| (c) | The Deputy CEO's oversight residual limits: a stable anonymous reference reveals the number of distinct complaints and access timestamps are inherent to a log (accepted since the Deputy sees monthly counts; the real control is excluding complaints where they are a party), and a named non-handler access (e.g. a CEO delegate) can still hint at the channel. | As described (`ComplaintReference.php`, `ComplaintAccessLogResource.php:238-271`). | **DECIDED:** "Accepted residual. Fix G-01 (party exclusion must use hasRole, active or not)." |
| (d) | "Manager of an accused department" was read as any manager in the accused subtree (V23 rule for executives). | `LevelResolver.php:62,78-98`. | **DECIDED:** "Keep this reading." |
| (e) | Nobody can change the email of a sensitive account through the API (by design today; alternative: the CEO / Deputy change each other's). | The code lets a V7 actor who also holds `employees.manage` change it (`UpdateEmployeeRequest.php:25-41`, `UpdateEmployee.php:284`). No default role holds both, but role stacking reaches it (see G-41). | **DECIDED:** "Nobody changes a sensitive account's email through the API: server command only (see G-41)." |
| (f) | There is no remember-me in this API, so "revoke remember-me" is satisfied by revoking tokens, refresh tokens and sessions: verify and record as a manual verification. | **Manual verification passed.** The `users` table has no `remember_token` column. `AuthTokens::revokeAll` revokes refresh tokens, Sanctum tokens and `sessions` rows (`Identity/Services/AuthTokens.php:79-91`). It is called from `SetAccountActive.php:83,103` (disable and terminate), `IssueTemporaryPassword.php:62`, `ResetPassword.php:33`, `ChangePassword.php:31`, `Logout.php:38` and `EnsureAccountIsUsable.php:33`. | **DECIDED:** "Accepted." |
| H-01 | HR issues plaintext temporary passwords for ordinary accounts (G-03). | Plaintext, no notice to the user. | **DECIDED:** "Reset link for everyone, with G-41 safeguards. Plaintext temporary password only for a new account that has never logged in, shown once, forced change, and the user notified. Accounts with no email: a reset needs approval by the CEO or Deputy." |
| H-02 | The CEO moves the Deputy seat through the API (G-06). | Possible. | **DECIDED:** "Server command only." |
| H-03 | `organization.manage` and `attendance.devices` sensitivity (G-05, G-07). | Both ordinary. | **DECIDED:** "Yes, both sensitive, plus self checks (nobody makes themselves a manager)." |
| H-04 | HR acting on its own records (G-10); storekeeper self-handover (G-11). | Audited, not blocked. | **DECIDED:** "Block. An HR member's own records are changed by another HR member; if there is none, by the CEO or Deputy. Storekeeper: no handover or custody transfer to self." |
| H-05 | hr + system_admin on one account; a system admin as CEO delegate (G-08). | Allowed. | **DECIDED:** "No to both." |
| H-06 | Re-evaluate the forced complaint level when the accused's role or position changes (G-09). | Frozen at filing. | **DECIDED:** "Re-evaluate on forward and escalation, raise only, never lower." |
| H-07 | Detail of the Deputy's consistency report (G-13). | Histograms by evaluator name. | **DECIDED:** "The PDF requires naming evaluators who give the same grade to everyone. Per evaluator: completion rate + a 'uniform grades' flag only. No grade histograms." |
| H-08 | Who can be assigned as an evaluator on reassignment (G-12). | Any active employee. | **DECIDED:** "Limited to the employee's managers (up the tree) or HR, never the employee." |
| H-09 | Who grants storekeeper. | HR, CEO, system admin (`RoleGrantGuard.php:89`). | **DECIDED:** "HR and the CEO. Remove the system admin." |
| H-10 | HR's seat-bound `performance.monitor`. | In HR's defaults, cannot be removed. | **DECIDED:** "Remove performance.monitor from HR's defaults (V4 gives it to the Deputy)." |
| H-11 | No storekeeper fallback (G-37). | Requests stall. | **DECIDED:** "With no active storekeeper, HR can hand over (logged, never to self)." |
| H-12 | The V22 alert goes to an ineligible director (G-18). | Yes. | **DECIDED:** "Send it to an eligible HR member; if none, a content-free alert to the Deputy." |
| H-13 | Restricted leave types in department reports (G-16). | Shown. | **DECIDED:** "No. Show restricted types as plain 'leave' in department reports." |
| H-14 | Who sets the HR director (G-02). | Any HR member, including themselves. | **DECIDED:** "Only the CEO or Deputy sets the HR director; it must hold hr. Clear it automatically when hr is removed (fixes G-02)." |
| H-15 | Is the "CEO's office" only the department the CEO manages (G-39)? | Yes. | **DECIDED:** "Yes, keep. Add a department flag if the CEO's office grows beyond one department." |

**Residual limits (accepted or to be considered):**

| ID | Limit | Note |
|---|---|---|
| R-01 | The V16 / V23 oversight residuals in (c). | Accepted. |
| R-02 | **Complaint encryption uses APP_KEY.** Laravel's `encrypted` casts and `Crypt::encryptString` for files both use the application key. Anyone with server access and the key (a system admin with shell access, a backup holding `.env`) can decrypt every complaint. Losing the key loses every complaint. | **Consider:** a separate encryption key for complaints, kept outside the app server's `.env` (a KMS or secret store; a custom encrypter bound for the Complaints casts and files), with its own backup and rotation procedure. ASSUMPTION: the owner wants this before go-live. |

## 5. Dependency audit

| Check | Result |
|---|---|
| `composer audit` (2026-11-21) | **No security vulnerability advisories found.** (`--abandoned=report`: none reported.) |
| Direct packages | laravel/framework ^13.17, sanctum ^4, spatie/laravel-permission ^8.5, dedoc/scramble ^0.13.55, minishlink/web-push ^11, mpdf/mpdf ^8.3, tinker ^3 (dev: pest 5, larastan 3, pint, pail, pao, collision, mockery, faker) |
| `npm audit` | Not applicable to `hr-back`: **no `package.json` or `package-lock.json`**. `hr-front`: **awaiting frontend input** (npm audit, raw-HTML sinks, token storage). |
| Debug/admin packages | None (Telescope, Debugbar, Filament, Nova, Backpack, Horizon: absent from `composer.lock`). |

## 6. Phase 1 results (2026-11-21, report only)

**Method:**
- Every **P**roved finding has an exploit test that asserts the **safe** behaviour, so it **fails today** and becomes the fix spec for Phase 2. The tests were first written outside the repo under `$X = /tmp/claude-1000/-home-moh-Projects/e9f59253-7700-4084-8bf2-2bbcfe588945/scratchpad/exploit-tests/` and run serially on `hr_test_w1` (each asserts the DB name):
  ```
  DB_DATABASE=hr_test_w1 php artisan test $X/<file>
  ```
  They use only the project's own factories and helpers (`CoreWorld`, `PerfWorld`, `w2User`, `lv*`, `st*`).
- **I**nferred findings come from reading the code. Each has an exact "safe behaviour" statement so a test can be written for it.
- **Totals:** 33 tests in 7 files: 32 fail as designed, and 1 passes as a regression guard (G-01b).
- **In the repo (2026-11-21):** the tests moved to `tests/Security/` (same names). The 32 failing ones are tagged
  `security-spec`: excluded from the normal gate, run with `composer test:security`. G-01b runs in the normal gate.
- **Owner rules for Phase 2:**
  - the exploit tests belong to the auditor; workers must not change their assertions or setup (a worker who thinks a
    test is wrong reports it; the auditor decides);
  - the auditor reviews the `tests/Security/` diff before each test leaves the `security-spec` group;
  - at the end of Phase 2 the group is empty, or every remaining test is listed here with a reason.

**Phase 1 at a glance** (details in 6.1):

| Severity | Proved by a failing test | Inferred from code |
|---|---|---|
| Critical | G-41 A, G-41 B | – |
| High | G-01, G-02, G-03, G-04, G-06, G-07 + G-40 | – |
| Medium / Med-High | G-05, G-08, G-09, G-10, G-11, G-12, G-13, G-14 | P-B07 (deployment), G-15 |
| Low-Med / Low | P-B01, G-17, G-20, G-25, H-09 | G-16, G-18, G-22, G-42, G-43, P-B09, P-B11, P-A01, P-A02, P-B02–P-B06, P-B14–P-B16, P-A04–P-A06, P-C01 |
| Info | H-10 | P-A03, P-A07, P-A08, P-A10, P-B05, P-B12, P-B13, P-B17 |

Exploit tests: `tests/Security/` (33 tests: 32 fail today as designed, G-01b passes as a guard). They run with
`composer test:security` and are excluded from the normal gate (group `security-spec`) until Phase 2 fixes them; each
fixed test then leaves the group and joins the normal gate.

### 6.1 Findings, in the requested order

| ID | Sev | Exploit (actor → request → observed) | P/I | Test (`$X/…`) → current failure | Proposed fix (aligned with §4) |
|---|---|---|---|---|---|
| G-41 A | **Critical** | **Step 1:** HR `PATCH /employees/{complainant}` `{email: attacker box}`; the login email switches at once. **Step 2:** `POST /auth/forgot-password` → `reset-password` → `POST /auth/login` → **200, logged in as the complainant**. Their complaint against HR is now readable. | **P** | `Identity/G41EmailChangeTakeoverTest.php`. **A:** "Expecting 200 not to be 200". **A2:** the email switched immediately (expected the old one). | Owner fix (1)–(4): notify the OLD address; the change is pending until the NEW address confirms; no reset link to an address changed in the last 72 h; sensitive accounts by server command only. |
| G-41 B | **Critical** (needs CEO setup) | **Step 1:** the CEO adds `employees.manage` to the `system_admin` role (allowed). **Step 2:** the CEO grants `system_admin` to the Deputy; the `deputy_ceo` + `system_admin` combination is not blocked. **Step 3:** the Deputy `PATCH /employees/{ceo}` `{email}` → 200, then reset → **logged in as the CEO**. B2 spec: any actor holding `employees.manage` changes a sensitive account's email → 200. Note: storekeeper stacking is blocked ("storekeeper cannot be combined with CEO…"). No default role holds `employees.manage` + V7, so this path needs a role change first. | **P** | Same file. **B:** "Expecting 'deputy-owned@evil.test' not to be …". **B2:** expected 403, received 200. | Decision (e): the API never changes a sensitive account's email (403 in `UpdateEmployeeRequest::authorize`, whatever the permissions). Also block executive + system_admin stacking (extends H-05). |
| G-01 | High | **Setup:** a complaint against the Deputy (VC, CEO channel); the CEO's delegate; the Deputy's account is disabled. **Request:** the delegate `GET /complaints/{id}`. **Observed:** **200**. | **P** | `Complaints/ComplaintExploitsTest.php` G-01: expected 404, received 200. G-01b (CEO disabled, ceo_accused) **passes**, kept as a guard. | Party check with `hasRole` regardless of `is_active` (`ComplaintVisibilityService.php:399-408`). |
| G-02 | High | **Setup:** the HR director loses hr, and the CEO grants them `system_admin`. **Request:** `GET /complaints/{id}` on an HR-channel complaint. **Observed:** **200**. A system admin reads complaint content. | **P** | Same file, G-02: expected 404, received 200. Also `Performance/PerformanceAndConfigExploitsTest.php`. H-14: HR sets itself as director → 200, expected 403. H-14b: the setting is not cleared when hr is removed. | H-14: only the CEO or Deputy sets the director, it must hold hr, it is cleared on hr removal, and the hr role is required in `inHrPool`. |
| G-03 | High | **Setup:** a complainant files a VC complaint against HR. **Request:** HR `POST /users/{them}/temporary-password` → plaintext password → login → change-password → `GET /complaints/{id}`. **Observed:** **the description is returned**. | **P** | `Identity/IdentityExploitsTest.php`. G-03: "Failed asserting that 'XBc7vR…' is null". Chain: "HR read the complaint against HR". | H-01: an emailed link for any account that has logged in. Plaintext only for a never-used account, shown once, with the user notified. A no-email reset needs CEO or Deputy approval. Plus the G-41 safeguards. |
| G-04 | High | **Request:** a laptop behind the office NAT (`203.0.113.57`, inside an allow-listed /24) `POST /iclock/cdata?SN=<printed serial>&table=ATTLOG` with `101\t2026-09-21 07:55`. **Observed:** stored as a device punch, back-dated 60 days, no actor. | **P** | `Attendance/DevicePushExploitsTest.php`. G-04a and G-04b: "Failed asserting that 1 is identical to 0". | **Proposed (needs owner OK):** an allow-list of one /32 per device (refuse ranges). Device punches older than the correction window or the last finalized day are quarantined for HR review, not stored as final. Alert on a new source IP. Recommend a site VPN or reverse proxy that pins the device. |
| G-05 | Med-High | **Request:** the system admin `POST /attendance/devices` `{serial, allowed_ips:[home IP]}`. **Observed:** **201**. Then G-04 works from anywhere. | **P** | Same file, G-05: expected 403, received 201. | H-03: `attendance.devices` sensitive and removed from system_admin's defaults. |
| G-06 | **High** | **Request:** the CEO `PUT /users/{deputy}/roles {roles:[employee]}`. **Observed:** **200**. Then the CEO grants `deputy_ceo` to someone else (vacant seat) → **200**. | **P** | `Identity/IdentityExploitsTest.php`. G-06 and G-06c: "array contains 200". | H-02: seat roles (ceo, deputy_ceo) are refused by the API (403/422) and moved only by `identity:grant-role` / `revoke-role`. |
| G-07 + G-40 | **High** | **Request:** HR (admin) `PATCH /departments/{IT} {manager_employee_id: self}`. **Observed:** **200**. Then `GET /complaints/{earlier IT complaint}` → **200**. | **P** | `Complaints/ComplaintExploitsTest.php`. G-07: "array contains 200". G-07+G-40: expected 404, received 200. | H-03: `organization.manage` sensitive, nobody appoints themselves manager. A new manager sees only complaints routed after the appointment; any reroute is logged in `complaint_access_logs`. |
| G-08 | Medium | **(a)** The CEO `PUT /users/{hr}/roles [employee,hr,system_admin]` → **200**. **(b)** `POST /complaint-delegations` to a system admin → **201**. | **P** | `Complaints/ComplaintExploitsTest.php`. G-08a: 200 vs 422. G-08b: 201 vs 422. | H-05: refuse both combinations, and refuse executive + system_admin too (G-41 B). |
| G-09 | Medium | **Setup:** a normal complaint against a colleague who later gets hr. **Request:** the manager forwards it to HR. **Observed:** the level stays **normal**, so the other HR members read a complaint against an HR colleague. | **P** | Same file, G-09: level Normal, expected VeryConfidential. | H-06: re-run `LevelResolver` on forward and escalation; raise only. |
| G-10 | Medium | **(a)** HR `POST /employees/{self}/leave-balances/adjustments {+30}` → **201**. **(b)** HR `POST /attendance/punches {employee_id: self}` → **201**. Same pattern for contracts, the employee record, custody write-off and shorten (I). | **P** (a, b) / I | `Workflow/SeparationOfDutiesExploitsTest.php`. G-10a and G-10b: 201, expected 403. | H-04: refuse when the target employee is the actor's own; another HR member acts, or the CEO or Deputy when no other HR member exists. |
| G-11 | Medium | **Request:** the storekeeper `POST /handovers {recipient: self, reason, lines:[paper×5]}`. **Observed:** **201** and stock deducted. | **P** | Same file, G-11: "array contains 201". | H-04: never to self (handover and custody transfer). |
| G-12 | Medium | **Request:** HR `POST /evaluations/{alice}/reassign {evaluator: carol (OPS)}`. **Observed:** **200**, and Carol keeps read access. | **P** | Same file, G-12: "array contains 200". | H-08: only the employee's managers up the tree, or HR; never the employee. |
| G-13 | Medium | **Request:** the Deputy `GET /performance/consistency?month=11`. **Observed:** a per-evaluator `grade_distribution` (15 × "3"), so individual grades can be deduced. | **P** | `Performance/PerformanceAndConfigExploitsTest.php` G-13: "not to have key 'grade_distribution'". | H-07: per evaluator, the completion rate and a uniform-grades flag only. |
| G-14 | Medium | **Request:** 40 logins from one IP, each for a different account (spraying). **Observed:** never 429. | **P** | `Identity/IdentityExploitsTest.php` G-14: 422, expected 429. | Add an IP-wide limiter (proposed: 30 failures per minute per IP) and an account-wide limiter. Throttled and unknown-login audit rows aggregated or sampled. |
| P-B01 | Low-Med | **Setup:** hrStaff (HRD, head = `$hr`, who holds the hr role) files a **confidential** complaint against an OPS worker. **Request:** `$hr` `GET /complaints/{id}`. **Observed:** **200**. | **P** | `Complaints/PB01ConfidentialSeenByOwnHeadWithHrTest.php`: 200, expected 404. | Drop the complainant's own department head and the managers above them from the HR pool for confidential complaints. |
| G-17 | Low-Med | **Setup:** the Deputy is disabled (vacant seat); a complaint names both the CEO and the Deputy. **Observed:** accepted. | **P** | `Complaints/ComplaintExploitsTest.php` G-17: "ValidationException not thrown". | Decision (a): an explicit refusal whatever the seat state. |
| G-20 | Low (pre-launch) | `GET` and `PUT storage/{path}` are registered over `storage/app/private`. | **P** | `Performance/PerformanceAndConfigExploitsTest.php` G-20: "Expecting true not to be true". | `serve => false` (one line). |
| G-25 | Low | **Request:** any employee `PUT /roles/abc/permissions`. **Observed:** **500**. | **P** | `Identity/IdentityExploitsTest.php` G-25: "array contains 500". | `whereNumber('role')` on the route, or resolve inside `authorize()`; return 404. |
| H-09 | Low | **Request:** the system admin `PUT /users/{x}/roles [employee, storekeeper]`. **Observed:** **200**. | **P** | Same file, H-09: "array contains 200". | Only HR and the CEO. |
| H-10 | Info | HR's defaults contain the seat-bound `performance.monitor`. | **P** | `Performance/PerformanceAndConfigExploitsTest.php` H-10. | Remove it from `Role::Hr`. |
| G-15 | Med-Low | **Request:** the CEO disables the Deputy. **Observed:** the V9 notice reaches only the CEO, because recipients are computed after commit from active holders. | I | **Safe:** the subject of a sensitive change (and the other seat holder, even if just disabled) receives the email notice. | Compute recipients before the change, and include the subject by email. |
| G-16 / P-B10 | Low-Med | **Request:** a manager `GET /leave-requests?leave_type_id=<sick>`, `GET /leave-balances` or opens the department report. **Observed:** each subordinate's restricted leave type, by name. | I | **Safe:** viewers who are neither the employee nor `leave.view_all` see restricted types as plain "leave", and a restricted-type filter from a manager is ignored. | H-13, extended to the list, show, team-balance and history endpoints (P-B10 refutes "only the report"). |
| G-18 | Low-Med | The V22 alert goes to an ineligible director. | I | **Safe (H-12):** the alert goes to an eligible HR member, or if there is none, a content-free alert to the Deputy; never to someone ineligible. | As decided. |
| G-22 | Low-Med | **Setup:** an account HR controls (G-03) is granted hr or deputy_ceo. **Observed:** its sessions survive. | I | **Safe:** granting a sensitive role revokes tokens and sessions and sends a reset link. | `revokeAll` on sensitive grants. |
| G-42 | Low-Med | **Setup:** a Deputy who manages a department recommends a warning. **Observed:** they can later decide it. | I | **Safe:** `decide` is 403 when the decider is the recommender; with the Deputy as recommender, the CEO decides (or the case waits). | Add a recommender ≠ decider check in `LetterAccess::canDecideWarning`. |
| G-43 | Low-Med | **Setup:** a follower counts inventory. **Observed:** the same user can review the count. | I | **Safe:** `review` is 403 when the reviewer counted or follows that count. | Add the check in `ReviewInventoryCount`. |
| P-B07 | Med (deployment) | `.env.example:75` sets `MAIL_MAILER=log`. A server or log reader triggers forgot-password for the CEO, reads the link in `laravel.log` and takes over the account. | I | **Safe:** production refuses to boot with `log`/`array` mail. | Pre-launch check (§7). |
| P-B09 | Low-Med | **Request:** a department head `GET /leave-requests/{sick leave}`. **Observed:** `approval.steps[].note` shows HR's medical note (E5 hides only the reason). | I | **Safe:** step and timeline notes follow the E5 rule, and `meta` is whitelisted. | Mask in `ApprovalStepResource` and `ApprovalEventResource`. |
| P-B11 | Low-Med | **Request:** the system admin `GET /audit-logs` filtered to EmployeeDocument rows. **Observed:** a `document_type_id` that resolves to "Warning", so "X was warned on D". Termination rows show `status` and `terminated_at`. | I | **Safe:** these values are hidden for the system admin. | Add them to the V11 private set. |
| P-A01 | Low-Med | **Request:** HR `PUT /schedule-overrides/{id}` adding `employee_ids:[self]` to a lenient override. **Observed:** lateness erased with no audit row; targets are bulk-deleted and re-created, and `ScheduleOverrideTarget` is not Auditable (`Calendar/Actions/SaveScheduleOverride.php:40-49`, verified). | I | **Safe:** every target change writes an audit row, and self-targeting is refused (H-04). | Audit the targets diff and block self. |
| P-A02 | Low | **Request:** cancelling an HR-recorded leave that has no approval instance. **Observed:** days refunded, nothing audited (`Leave/Actions/CancelLeaveRequest.php:49-51`, verified). | I | **Safe:** an audit row (actor, reason, days). | Record `LeaveCancelled`. |
| P-B02 | Low | A handler sees `related_complaint_id`, even when it points to a hidden VC complaint (`ComplaintResource.php:57`). | I | **Safe:** null unless the viewer can see the related complaint. | `canSee` check. |
| P-B03 | Low | The gapless `CMP-YYYY-NNNN` number reveals the organisation's total complaint volume to any filer (the CEO and Deputy included). | I | **Safe:** a per-complainant or random reference. | As stated. |
| P-B04 | Low | Stale complaint notifications survive a delegation revoke, hr removal or manager change; queued mail checks only `is_active`. | I | **Safe:** purge on those events; `shouldSend` re-checks `canSee`. | As stated. |
| P-B06 | Low | The signed complaint-attachment URL is a 5-minute bearer link. | I | **Safe:** requires `auth:sanctum` and `user()->id === by`. | As stated. |
| P-B14 | Low | With a chain that has no manager step (G-28), a manager holding hr submits on behalf and approves the HR step. | I | **Safe:** `submitted_by_user_id` is always excluded from the steps. | `ApproverResolver.php:219-222`. |
| P-B15 / P-B16 | Low/Info | HR shortens a completed leave retroactively (refunds taken days), or attaches files to a closed leave. | I | **Safe:** future days only or a second approver; no attachments after completion. | As stated. |
| P-A04 | Low | bcrypt truncates at 72 bytes; new passwords have no max (an Arabic passphrase effectively counts only about 36 characters). | I | **Safe:** reject passwords over 72 bytes, or use argon2id. | As stated. |
| P-A05 / P-A06 | Low | Id arrays have no size cap (privileged DoS). A malformed request-history `cursor` → 500. | I | **Safe:** `max:` on arrays; a bad cursor → 422. | As stated. |
| P-C01 | Low | `POST /complaints` and `POST /complaints/{id}/messages` have no throttle (route list); flooding notifies handlers. | I | **Safe:** a throttle such as 10/hour per user on filing. | Route throttle. |
| G-19, G-21, G-23, G-24, G-26–G-33, G-35–G-39 | as in §3 | Unchanged by Phase 1; the safe behaviour is stated in §3. | I | — | — |

### 6.2 Checklist coverage (Phase 1 brief)

| Area | Result |
|---|---|
| IDOR (ids, lists, search, autocomplete, counters, downloads, exports) | Every list applies the viewer scope **before** the filters (`department_id`, `employee_id`, `search` can't widen it). Notification counts are own-only. Downloads re-check the signer. No exports. Leaks found: P-B09, P-B10, P-B13 (the CEO and Deputy list every fingerprint correction, Info), P-B12 (the system admin sees the director id, Info). `accused-options` lists all employees (§3 Info). |
| Complaint side channels | Titles, bodies and push are content-free in ar and en; there are no `Log::` calls in complaint code; no complaint rows in `audit_logs`; 404 for invisible complaints everywhere. Leaks found: P-B02, P-B03, P-B04, P-B05 (the Deputy's live recount reveals single events, Info), the queued mail payload (P-A07: names in `jobs`/`failed_jobs` for warnings and renewals, not complaints). |
| System-admin reach | API: users, roles, permissions, audit logs (P-B11), settings (P-B12), devices (G-05), reference data. **Server and DB:** plaintext complaint metadata (parties, levels, handlers, access logs with IPs, delegation reason; P-B08). With shell access, APP_KEY decrypts everything (R-02). If the app role owns the tables, `ALTER TABLE … DISABLE TRIGGER` defeats the append-only audit and complaint triggers (P-A08). |
| Approval integrity | No self-approval, no out-of-order decision, replay → 422 under the lock, no edit after approval, `submitted_by` and `decided_by` set by the server, delegations audited. Gaps: G-26, P-B14, P-B15, P-B16, P-B17 (Info). |
| Mass assignment | None found. Actors always come from `$request->user()`. `AuditLog` has `$guarded=[]` but is written only by `AuditLogger`. |
| Validation | Unscoped `exists` only where re-checked, except delegate (G-08), evaluator (G-12) and escalation user (G-02). `per_page` capped at 100. Arrays uncapped (P-A05). |
| Files | `mimes` checked against content, 2–10 MB limits, UUIDv7 names, private disk, `attachment` disposition plus nosniff, 5-minute signed URLs. No path is built from input. G-20 is open. |
| Injection | No raw SQL with input, no user-controlled sort or column, LIKE escaped, no `unserialize`/`eval`/shell, CSV import only (`str_getcsv`). |
| XSS at output | The handover print and mPDF escape every field (`HandoverPrintView.php:60-62`, `MpdfLetterRenderer` with `e()`). No security headers (P-A03). Swagger loads from a CDN without SRI (P-A10, non-production only). |
| Authentication | Login throttle per (login, IP) only (G-14). Reset 6/min plus the broker throttle. **Filing a complaint is not throttled** (P-C01). Refresh cookie: HttpOnly, Secure (default), SameSite=Strict, path-scoped, rotation and reuse detection. Access token 15 min. **CSRF:** not relevant, since bearer tokens are used and there is no session auth on `api` (no `statefulApi`); the refresh endpoint relies on SameSite=Strict. bcrypt 72-byte limit (P-A04). |
| Fingerprint device | G-04, G-05, P-A09 (`TRUSTED_PROXIES` misconfiguration widens the allow-list). |
| Inventory races | Row locks in id order, `CHECK ≥ 0`, deducted only at handover (verified by reading the code; concurrency not run). |
| Audit log integrity and leaks | Append-only triggers (P-A08 caveat). Unaudited changes: P-A01 and P-A02. Values the system admin can read: G-23, P-B11. |
| Configuration | APP_DEBUG defaults to false (`.env.example` true), CORS has an explicit origin list, no debug tools, no security headers (P-A03), `MAIL_MAILER=log` (P-B07). |
| Frontend | **Awaiting frontend input:** `npm audit` for hr-front, the list of `v-html`/`innerHTML`/`dangerouslySetInnerHTML` uses, and where the auth token is stored. |

### 6.3 New items needing a human decision (from Phase 1)

All of these were decided by the owner on 2026-11-21 (Phase 2 approval). **Owner condition:** before workers fix an Inferred finding rated Low-Med or higher, the auditor writes its exploit test (tagged `security-spec`), so every fix has a failing test first.

| ID | Question | Decision |
|---|---|---|
| H-16 | How to fix G-04. | **DECIDED:** "Yes, both (/32 per device + quarantine in code, VPN or reverse proxy in deployment). The deployment part depends on the server location, still to confirm." |
| H-17 | P-B10: should the first-stage approver (manager) see a sick leave's type? | **DECIDED:** "The lead's recommendation. The manager (first-stage approver) sees 'leave', never the restricted type; HR and the employee see it. Apply the same rule to the leave_attachment_missing notification and to approval step notes (P-B09)." |
| H-18 | P-B01: is a complainant's own department head holding hr excluded from confidential complaints? | **DECIDED:** "Yes, as recommended." |
| H-19 | P-B03: complaint numbering. | **DECIDED:** "Yes, as recommended": a random, non-sequential reference. |
| H-20 | Block executive (ceo, deputy_ceo) + system_admin on one account (G-41 B)? | **DECIDED:** "Yes, as recommended." |
| H-21 | P-B15: may HR shorten a leave retroactively? | **DECIDED:** "Yes, as recommended": future days only; the past needs a second person. |
| H-22 | R-02: dedicated complaint encryption key? | **DECIDED:** "Yes. A dedicated complaint key outside .env and outside the app directory (a file or env var injected at deploy; a KMS is optional). Required in production, with a documented offline backup and rotation procedure." Config names fixed by the spec tests: see §6.4. |
| H-01+ | Reset of accounts **without** an email. | **DECIDED** (owner addition): HR submits a `password_reset_requests` row, the CEO or the Deputy approves it, and the one-time password is shown once to the **APPROVER**. The owner notes that the G-03 hole moves to the approver. Mitigations (spec-tested, §6.4): (1) an approver who is a party to any open complaint of that employee (accused, including as manager of an accused department) cannot approve; the other seat may. (2) The first login after the reset shows a security notice: who requested it, who approved it, and the recent logins. (3) Every new account requires an email, so this path stays rare. |
| G-14+ | An account-wide lockout in addition to the IP-wide limit. | **DECIDED:** the owner **agreed not to add an account-wide lockout** (G-14). Its denial-of-service risk outweighs the gain; the IP-wide limit stays the fix. |
| H-16+ | Review of quarantined device punches. | **DECIDED:** "(1) HR releases or voids quarantined punches but NEVER their own (403 / skipped); with no other HR member, the CEO or Deputy may; every release/void is audited. (2) Outages are common: the device buffers punches and pushes them late. HR can release a quarantined BATCH from one device in bulk (one action, audited as one batch event listing the ids), still excluding their own punches (they stay quarantined and are reported as skipped); the quarantine list shows the device's offline period next to the batch. Released punches are applied (attendance recalculated). Non-HR → 403." Spec: §6.4. |
| H-01 d2 | A no-email reset where BOTH seat holders are parties. | **DECIDED:** refused with "contact management directly" (a rare case): 422 at the request or at the approval. |
| H-01 d3 | Handling of the one-time password. | **DECIDED:** "never stored (hash only) and never appears in logs, queued job payloads, failed_jobs, notifications or audit values; shown ONCE in the approve response with `Cache-Control: no-store`; the audit records only who requested, who approved, when, and for whom." |
| G-44 | A first email added to a used account. | **DECIDED:** the two-person approval described in G-44 (§3). |
| H-21+ | Shortening a leave into the past. | **DECIDED:** "stays IMPOSSIBLE (no second-person flow); a real mistake is fixed with a manual balance adjustment (audited, never on one's own balance)." |
| H-22+ | How strict the complaint key check is. | **DECIDED:** "`php artisan hr:production-check` fails the deploy (missing key / key == APP_KEY / debug on / mail log\|array / local disk served), and complaint features refuse to work without a valid key; the whole app does NOT refuse to boot." |
| L-01 | Lead decision. | Clearing an account's email via PATCH is refused (422 `identity.account_email_required`): every account needs an email. |
| H-23 | Devices registered by HR (G-45). | **DECIDED:** an HR member's own punches through a device they registered or re-pointed are quarantined for another HR member. |
| H-24 | HR handover while a storekeeper is active. | **DECIDED:** HR hands over only when there is NO active storekeeper, never to itself. The guard stands. |
| H-25 | Revoked Deputy and CEO delegates. | **DECIDED:** CEO delegates stay excluded from complaints against the Deputy even after the Deputy's role is REMOVED (the complaint is against that person). |
| H-26 | Moving an employee under oneself. | **DECIDED:** blocked; another HR member may. Note (slave3): *creating* a new hire straight into one's own department is not blocked; the auditor considers that acceptable (Info: no existing employee's data is reached). |
| H-27 | Head excluded from a confidential complaint. | **DECIDED:** both the head at filing and the current head after a transfer. |
| H-28 | Holiday added on a past date. | **DECIDED:** it never auto-refunds leave already taken. Attendance is recalculated; a refund is a manual balance adjustment by another HR member. |
| H-29 | Sensitive accounts without an email. | **DECIDED:** the approval path is refused; they get an email through the server command. |
| H-30 | Legacy complaints with no frozen manager. | **DECIDED:** no backfill; legacy complaints are treated as HR channel. Plus a database rule, the **lead's interpretation** of the owner's "NOT NULL from now on" (the owner may override): `CHECK (channel <> 'department_manager' OR routing_manager_employee_id IS NOT NULL)`. A literal NOT NULL is impossible for complaints filed straight to HR, the CEO or the Deputy. |
| G-46 | Rogue device. | **DECIDED:** see G-46 in §3. |
| G-47 | Canonical UUIDs. | **DECIDED:** see G-47 in §3. |
| ICLK | The `/iclock` connection. | **DECIDED:** disabled by default until the connection method is chosen before go-live: `config('hr.attendance.device_push_enabled')` from env `HR_DEVICE_PUSH_ENABLED`, default `false`, read per request. When off, every `/iclock` route answers 404. G-04 is DEFERRED. |
| H-31 | Company-wide schedule overrides. | **DECIDED:** "a company-wide schedule override (applies_to_everyone=true) for FUTURE dates is allowed for one HR member, audited (not self-targeting). A company-wide override covering PAST dates (it would erase lateness / absences already recorded, the HR member's own included) needs a SECOND person (another HR member, or the CEO/Deputy)." Spec: `Workflow/H31PastCompanyOverrideTest.php`. |
| H-32 | Past overrides for departments or named employees. | **DECIDED:** "ANY schedule override that covers a past date (company-wide, departments or specific employees) waits for a second person (another HR member, the CEO or the Deputy; never the requester), exactly like H-31; future-only overrides apply at once." Spec: `Workflow/H32PastOverrideAnyTargetTest.php` (same contract as H-31). |
| G-40+ | The asserted-user change in the G-40 re-parent case (§6.6). | **DECIDED:** the owner accepted it as documented. |

### 6.4 Phase 2 spec tests (written before the fixes)

**What these are:** they cover every Inferred finding rated Low-Med or higher, plus the newly DECIDED behaviours. They follow the Phase 1 conventions: the finding ID is in the test name, a scenario comment is in the file header, and every failing test is tagged `security-spec`.

**How they were checked:**
- Each was run serially on `hr_test_w1` against a clean export of commit `d2b4500` (`git archive`, in the scratchpad), so the failure is the original behaviour and not a worker's change in progress.
- They were then run on the live working tree.
- The untagged **guard** tests pass on both, so a fix can't overshoot (for example, hiding the leave type from HR too).

**Totals:** 40 new tests in 11 files (35 in the first batch plus 5 for H-01).
- 35 are tagged, and all 35 fail on `d2b4500`.
- 5 are guards, and all 5 pass.
- In the live tree, 6 tagged tests already pass because workers have fixed them (pending auditor review): H-20 ×2, H-16 (a), H-01 (1) ×2 and H-01 (3).

| File (`tests/Security/…`) | Test (ID) | Failure on `d2b4500` |
|---|---|---|
| `Leave/H17RestrictedLeaveTypeHiddenFromManagersTest.php` | H-17/P-B10 manager leave list | the restricted type id is in the response |
| | H-17/P-B10 restricted-type filter | `?leave_type_id=<sick>` isolates the sick leaves |
| | H-17/P-B10 leave detail | the type id is in the response |
| | H-17/P-B10 team + employee balances | the type id is in the response |
| | G-16/H-13 department report (LeaveSection) | the type id is in the response |
| | H-17 `leave_attachment_missing` to the manager | the body names "إجازة مرضية" |
| | P-B09/H-17 step notes | the manager reads HR's note "knee surgery" |
| | *guards:* calendar masks the type; employee and HR still see it | pass |
| `Leave/H21ShortenIntoThePastTest.php` | H-21 HR shortens a leave into the past | 200 (expected 403/422) |
| | *guard:* shortening the future part still works | pass |
| `Complaints/H22DedicatedComplaintKeyTest.php` | H-22 description and subject | APP_KEY decrypts them |
| | H-22 message bodies | APP_KEY decrypts them |
| | H-22 attachment file and name | APP_KEY decrypts them |
| | H-22 production check: no key, or key = APP_KEY | command `hr:production-check` missing |
| | P-B07 production check refuses `log` / `array` mail (2 data rows) | command missing |
| | production-check baseline: a correct config passes | command missing |
| `Complaints/Phase2ComplaintSpecTest.php` | G-18/H-12 unhandled alert | sent to the ineligible director, not the Deputy |
| | H-19 complaint number | `CMP-2026-0001` (sequential) |
| `Identity/Phase2IdentitySpecTest.php` | G-15 ×2 (CEO ⇄ Deputy disable) | no email to the disabled subject |
| | G-22 sensitive grant | the pre-existing token survives |
| | H-20 ×2 (Deputy + system_admin; system_admin + seat) | 200 (expected 422); **already passing in the live tree** |
| `Identity/PB11AuditLogRevealsWarningsToSysadminTest.php` | P-B11 A warning document type | the type id is visible to the system admin |
| | P-B11 B termination request | `status: "pending"` is visible |
| `Letters/G42RecommenderDecidesWarningTest.php` | G-42 the Deputy decides their own recommendation | 200 (expected 403) |
| `Custody/G43CounterReviewsOwnCountTest.php` | G-43 the counter reviews their own count | 200 (expected 403) |
| `Workflow/PA01ScheduleOverrideTargetsTest.php` | P-A01 target change audited | no audit row names the added employee |
| | P-A01/H-04 self-target | 200 (expected 403/422) |
| `Attendance/H16DevicePinningAndQuarantineTest.php` | H-16 (a) range allow-list refused | 201 (expected 422); **already passing in the live tree** |
| | H-16 (b) back-dated push quarantined | the punch is applied |
| | *guard:* a fresh punch from the device's own /32 applies | pass |

**H-01 no-email reset** (`Identity/H01NoEmailResetApprovalTest.php`):

| Test (ID) | Failure on `d2b4500` | Live working tree |
|---|---|---|
| H-01 (1) CEO approval refused when the CEO is accused (the Deputy approves) | 200, expected 202 (no request flow) | **passes** (slave4's work, pending review) |
| H-01 (1) Deputy approval refused when they manage the accused department | same | **passes** (pending review) |
| H-01 (2) security notice after the first login | same | fails: `data.security_notice` is null |
| H-01 (3) `POST /employees` without an email → 422 | 201 | **passes** (pending review) |
| *guard:* `POST /users` without an email → 422 | passes | passes |

**H-01 contract:**
- `POST /users/{id}/temporary-password` on a no-email account answers 202 with `{data: {id, status: "pending"}}` and no password.
- `POST /password-reset-requests/{id}/approve` answers 200 with `{data: {temporary_password}}`, or 403.
- `GET /auth/me` (and the login response) returns `data.security_notice`:
  ```
  {
    reset_requested_by: {id, name},
    reset_approved_by: {id, name},
    reset_at,
    recent_logins: [{at, ip_address}]   // newest first, last 10
  }
  ```
  It is present until the password is changed, and null otherwise.

**H-16 quarantine review** (`Attendance/H16QuarantineReviewTest.php`, 6 tagged tests). G-04b was re-aligned with the quarantine columns (`quarantined_at`, `quarantine_reason`).

| Test | Failure on `d2b4500` | Live working tree |
|---|---|---|
| (1) own punch: release and void → 403 | 404, no route | **passes** (pending review) |
| (1) no other HR member → the CEO may release | 404 | **passes** (pending review) |
| (1) single release and void audited | 404 | **passes** (pending review) |
| (2) batch release: own punch skipped, one audit row lists the ids, day recalculated | 404 | fails: 404, no batch route |
| (2) `meta.offline_period` on the device list | 404 | fails: missing |
| (1)(2) non-HR (employee, system admin) → 403 on list, release, void and batch | 404 | fails: the batch route returns 404 |

**H-16 batch contract** (sent to slave2):
- `POST /attendance/quarantined-punches/release-batch {device_id, reason}` returns `{data: {released, skipped}}`.
- `GET /attendance/quarantined-punches?device_id=…` returns `meta.offline_period: {from, to}`.

**Reset safeguards and G-44** (`Identity/H01ResetSafeguardsTest.php`, 5 tagged tests + 1 guard).

| Test | Failure on `d2b4500` |
|---|---|
| Decision 2: both seat holders are parties → 422 "contact management directly" | the request answers 200 (no approval flow) |
| G-44: HR adds a first email to a used account → 202 `kind: first_email`, email unset, nothing mailed to the new address | 200, applied at once |
| G-44: a party approver gets 403; an eligible approval mails a confirmation to the new address, which is not live yet | 404, no request is created |
| Decision 3: the approve response carries `Cache-Control: no-store` | 404, no endpoint |
| Decision 3: the plaintext is absent from `audit_logs`, `notifications`, `jobs`, `failed_jobs`, `password_reset_requests`, `users.password` and the log events | 404, no endpoint |
| *guard:* an account that never logged in gets a first email without a request | skipped on `d2b4500` (no table); passes on the live tree |

**Independence (owner rule):** the specs are written from this document, not from workers' diffs. See the per-test statement in the hand-off of 2026-11-21. The H-16 quarantine-review tests and the G-44 tests were re-derived after the rule was set: they use only `d2b4500` columns, HTTP status codes, the contracts written in this section, and notification mail routes.

**H-22 contract (config names fixed by the tests; the lead wires `config/hr.php` and `.env.production.example`):**
- `config('hr.complaints.key')` comes from env `HR_COMPLAINTS_KEY`. Format: `base64:` + 32 random bytes (the same format as APP_KEY); cipher `config('app.cipher')`.
- `config('hr.complaints.key_file')` comes from env `HR_COMPLAINTS_KEY_FILE`. It is an absolute path, outside `base_path()`, to a file holding that string, and is used when the key is empty.
- The key is resolved **lazily**, at first encrypt or decrypt.
- `php artisan hr:production-check` exits non-zero and names each failed check by its env name. The checks the tests rely on:
  - `HR_COMPLAINTS_KEY` is missing or equals APP_KEY.
  - `MAIL_MAILER` is `log` or `array`.
- The baseline that must pass: `app.debug=false`, `mail.default=smtp`, a complaints key set, `filesystems.disks.local.serve=false`.
- Per H-22+, the check fails the deploy, and complaint features refuse to work without a valid key; the app itself still boots. Tests cover the command (all five checks) and the refusal of complaint filing without a key.

**Inferred findings below Low-Med** (no test required yet): they keep their "safe behaviour" statement in §6.1.

**P-B07** is testable in code through `hr:production-check` (above), and remains a deployment check in §7 as well.

### 6.5 Phase 2 re-verification (auditor review of the worker fixes, 2026-11-21)

**Method:**
1. Ran every spec on `hr_test_w1`.
2. Reviewed each fix with `git diff d2b4500` on the working tree. Four read-only reviewers took one worker each; the auditor ran every probe.
3. Tried to bypass each fix. A bypass that works becomes a new **failing** test tagged `security-spec`, with its scenario in the file header.
4. Removed the tag from an **accepted** finding's tests only after diffing `tests/Security` against the auditor's own snapshot. The only changes were the auditor's; no worker edits were found.
5. A **rejected** finding keeps its original tests tagged, even where they now pass, until its bypass tests pass too.

**Recurring pattern:** most bypasses come from one bug. Self-checks compare the actor's `employee_id` with the **raw request id** using `===` or strict `in_array`. The `uuid` rule, `Rule::exists` and PostgreSQL all accept an **upper-case** UUID, so `strtoupper(own id)` passes validation, misses the self-check, and still lands on the actor's own record. Seen in: G-07, G-10, G-11 and P-A01.
**Fix for all of them:** compare canonical ids (`strtolower`, or the resolved model's `->id`).

| Finding (worker) | Verdict | Evidence / bypass test (`tests/Security/…`) |
|---|---|---|
| G-01 (slave1) | **ACCEPTED** | Party check covers inactive seat holders. Open question: a Deputy whose role was *revoked* (not disabled) is no longer treated as an executive (H-25). |
| G-02 / H-14 (slave1) | **ACCEPTED** | Only the CEO or Deputy sets the director; the director must hold hr; cleared on every role-removal path; `inHrPool` requires hr. |
| G-07 org + G-40 (slave3, slave1) | **REJECTED** | `Organization/G07BypassUppercaseUuidTest.php` ×3: an upper-case own id on PATCH, POST or parent move. `Complaints/G40BypassLegacyUnfrozenComplaintTest.php` ×2: complaints with no frozen manager (no backfill) are still decided by the live walk. Owner call: `Organization/G07BypassMoveEmployeeUnderSelfTest.php` (moving an employee under oneself, H-26). |
| G-08b (slave1) | **ACCEPTED** | `eligibleCeoDelegate` is checked at creation and on every read. A probe granting system_admin after the delegation was refused (probe passed, removed). |
| G-09 (slave1) | **REJECTED** | `Complaints/G09BypassInactiveCoAccusedTest.php` ×2: a terminated co-accused disables the re-check. `Complaints/G09BypassRerouteNoReevalTest.php`: a reroute on manager change skips `liveLevel()`. |
| G-12 (slave1) | **REJECTED** | `Complaints/G12BypassStaleEvaluatorAccessTest.php`: an evaluator who later loses hr keeps reading the evaluation (the "lasting access" part of G-12). |
| G-13 (slave1) | **ACCEPTED** | Completion plus a `uniform_grades` flag only, everywhere. |
| G-17 (slave1) | **REJECTED** | `Complaints/G17BypassDeputyNotTaggedDeputyTest.php` ×2: a Deputy inside Admin & HR, or an Admin & HR department run by the Deputy, gets a reason other than `deputy_ceo`. |
| P-B01 / H-18 (slave1) | **ACCEPTED** (core) | Owner call, kept tagged: `Complaints/PB01BypassComplainantTransferredTest.php`. After a transfer, the former head (holding hr) can see the complaint (H-27: head at filing time, or the current one?). |
| G-18 / H-12 (slave1) | **ACCEPTED** | Alert goes to an eligible HR member, else the Deputy; no content; opaque reference. |
| H-19 (slave1) | **ACCEPTED** | 8 random characters from a 32-symbol alphabet. Residual: the UUIDv7 id (filing time) is still exposed. |
| H-22 (slave1) + P-B07 (slave3) | **REJECTED** | `Complaints/H22BypassAppKeyAliasTest.php` ×2: APP_KEY without `=` padding, or a previous APP_KEY, is accepted as the complaint key (string comparison, not bytes). `Complaints/H22BypassProductionCheckTest.php` ×3: `MAIL_MAILER=failover` (falls back to log); key alias; a second served disk over `storage/app/private`. Encryption itself holds: no APP_KEY fallback. |
| G-14 (slave3) | **REJECTED** | `Identity/G14BypassIpv6RotationTest.php`: rotating addresses inside one /64 is never throttled. `Identity/G14BypassChangePasswordOracleTest.php`: `change-password` is an unthrottled password oracle. |
| G-25 (slave3) | **ACCEPTED** (part 3) | Role id resolved after `authorize()`. Parts (1) (`LeaveSpecRequest` 422 vs 403) and (2) (`ListEmployeesRequest` without `authorize()`) remain Low and have no spec. |
| H-17 / P-B09 / G-16 (slave3) | **REJECTED** | `Leave/H17BypassRequestHistoryTest.php`: the manager reads the sick type and HR's note in an employee's request history. `Leave/H17BypassQuoteBalanceTest.php`: a manager's quote reveals a subordinate's sick balance. |
| H-21 (slave3) | **ACCEPTED** (shorten) | Owner call, kept tagged: `Leave/H21BypassPastHolidayRefundTest.php` (a holiday added on a past date refunds days already taken, E4 vs H-21, H-28). |
| G-41 (slave4) | **REJECTED** | `Identity/G41BypassPendingThenPromoteTest.php`: a change requested while the account was ordinary is confirmed after the account was granted hr. |
| G-03 / H-01, decisions 2 and 3, G-44 (slave4) | **ACCEPTED** | Contract met. Owner notes (H-29): the approver receives the password and can log in first, which clears the security notice; legacy *sensitive* accounts without an email get a readable password through the approval. |
| G-06, G-08a / H-20, G-15, G-42, L-01 (slave4) | **ACCEPTED** | Seat roles refused by the API; combinations checked; subject emailed; recommender never decides; email cannot be cleared. |
| H-09 (slave4) | **REJECTED** | `Identity/H09BypassSysadminEditsStorekeeperRoleTest.php`: the system admin can give `roles.grant_storekeeper` to the storekeeper role. This is a regression of the V21 lock. |
| G-22 (slave4) | **REJECTED** | `Identity/G22BypassKnownPasswordSurvivesGrantTest.php`: a password HR already knows still logs in after a sensitive grant. The grant revokes sessions but doesn't rotate the credential. |
| P-B11 (slave4) | **REJECTED** | `Identity/PB11BypassWarningSubjectRowsTest.php` ×2: warning audit rows (employee id, status, number) and the termination request's `employee_id` are visible to the system admin. |
| G-20, H-10, G-05 (lead) | **ACCEPTED** | `serve=false`; defaults changed plus a migration; `attendance.devices` is sensitive. **New gap G-45** (bypass of G-05/G-10): `Attendance/G45HrRegistersOwnDeviceTest.php`. HR registers its own /32 "device" and pushes fresh punches for itself (assigned to slave2). |
| G-04 / H-16 incl. quarantine review and batch (slave2) | **ACCEPTED** | Single-address allow-list on create, update and push (`Attendance/H16BypassAllowListFormsTest.php`, a guard that passes). Back-dated and future punches quarantined. Review: own punch refused, executive fallback, audited, one batch audit row, offline period. |
| G-10 (slave2) | **REJECTED** | `Workflow/G10BypassUppercaseManualPunchTest.php`; `Workflow/G10BypassUppercaseLinkUnmatchedTest.php`; `Workflow/G10BypassFileImportOwnPinTest.php` (an import of own PIN is applied, back-dated, not quarantined); `Workflow/G10BypassOwnEmployeeRecordFingerprintTest.php` (adopting a PIN with unmatched punches); `Leave/G10BypassShortenOwnLeaveTest.php`. Plus the H-04 remainder specs. |
| G-11 (slave2) | **REJECTED** | `Workflow/G11BypassUppercaseSelfHandoverTest.php` ×2: employee recipient, and own department with self as receiver. |
| G-43 (slave2) | **REJECTED** | `Custody/G43BypassFollowerReviewsCountTest.php`: the follower fills the lines, the manager submits, the follower reviews. |
| P-A01 (slave2) | **REJECTED** (self-target) | Audit fixed. `Workflow/PA01BypassSelfTargetVariantsTest.php` ×2: an upper-case own id, or one's own department. |

**New specs written before the fixes** (all tagged):
- `Workflow/H04OwnRecordsTest.php`: H-04 remainder covering own contract, own job/department/hire date, own custody write-off, and the CEO fallback (6 tagged + 1 guard).
- `Store/H11HrHandoverWithoutStorekeeperTest.php`: H-11 (1 tagged + 2 guards). One guard is an ASSUMPTION: while an active storekeeper exists, HR cannot hand over.
- `Complaints/H22DedicatedComplaintKeyTest.php` gained the H-22+ checks: `APP_DEBUG` on, local disk served, and complaint filing refused without a key.
- `Identity/Phase2IdentitySpecTest.php` gained L-01.

**Status after the review:**
- `security-spec` group: **84** tests. 45 fail (open bypasses and the new specs). 39 pass but stay tagged because their finding was rejected.
- Untagged `tests/Security`: **57** tests, all pass.
- 46 tags removed in total: 34 for the accepted findings outside slave2's area, 12 for G-04/H-16 (including the allow-list guard).

**New items needing an owner decision:**

| ID | Question |
|---|---|
| H-23 | G-45: the rule for devices registered by HR. Recommendation: punches for the registering HR member are quarantined, or device registration needs a second person. |
| H-24 | H-11: while an active storekeeper exists, may HR hand over? The guard assumes no. |
| H-25 | G-01: a complaint against a Deputy whose role was *revoked*: should CEO delegates keep being excluded (the complaint was forced to the CEO channel because of them)? |
| H-26 | G-07: moving an employee into a department one heads (`PATCH /employees {department_id}`): blocked under "nobody makes themselves a manager"? |
| H-27 | P-B01: is the head excluded the head **at filing time** or the current one (transfer case)? |
| H-28 | H-21 vs E4: may a holiday added on a past date refund leave already taken? |
| H-29 | H-01: the approver receives the one-time password and can log in first (the notice then disappears). For legacy sensitive accounts without an email, should the approval path be refused? |
| H-30 | G-40: backfill the frozen routing manager for complaints filed before the migration? This only matters if real data exists. |

### 6.6 Phase 2, round 2 (re-verification and new owner rules)

**Round-2 verdicts** (the workers reported their rejected findings fixed). The auditor reviewed each fix and re-ran every bypass spec on `hr_test_w1`.

| Finding | Verdict | Evidence |
|---|---|---|
| G-09 ×3 (slave1) | **ACCEPTED** | `liveLevel()` resolves each party separately: inactive or unresolvable parties fall back to their forced level, and the re-check also runs on reroute. Residual: a complaint already in the HR channel is not re-checked when no forward, escalation or reroute happens (consistent with H-06). |
| G-12 (slave1) | **ACCEPTED** | Read access is re-checked live. |
| G-17 ×2 (slave1) | **ACCEPTED** | The decision rests on the parties' role holders. |
| H-22 ×2 (slave1) + P-B07 ×3 (slave3) | **ACCEPTED** | Keys are compared as decoded bytes against APP_KEY and `previous_keys`. The production check follows failover and round-robin chains and refuses any served disk. |
| G-40 legacy ×2 (slave1) | **ACCEPTED** | **Setup change (owner ruling):** under H-30 the IT manager is no longer a handler of a legacy complaint, so the "closed" case now closes it as an HR-pool member. The assertion is unchanged. |
| H-27 (slave1) | **ACCEPTED** | Head at filing (PB01 transfer probe) and current head (guard). |
| G-41 pending-then-promote, G-22, H-09, P-B11 ×2 (slave4) | **ACCEPTED** | A sensitive grant rotates the password, clears any pending email and cancels pending first-email requests (`SensitiveGrant`). The system admin can't edit grantable roles. Warning, thank-you and termination subject keys are redacted. Info residual: a renewal case's `employee_id` and `new_contract_id` stay visible to the system admin. |
| G-07 ×3 + parent-cycle, G-14 ×2, H-17 ×2, H-26, H-28 (slave3) | **ACCEPTED** | Bypass specs pass. Login is keyed per IPv4 address or IPv6 /64; `change-password` is throttled. |
| G-10 ×5, G-11 ×2, G-43, H-04 remainder, H-11/H-24, G-45 (slave2) | **ACCEPTED** | All bypass specs pass. Extra probe `Workflow/Round2Slave2BypassTest.php` G-11 (c) passes (a handover to a department the storekeeper manages, through the default receiver, is refused). Info: HR may still import attendance files with colleagues' PINs (by design; audited batch). |
| P-A01 ×2 (slave2) | **REJECTED** | The upper-case id and own-department cases pass, but `Workflow/Round2Slave2BypassTest.php` P-A01 (c) fails: targeting a **parent** department covers one's own department (targets include each department's subtree), 200. Open owner question H-31: does `applies_to_everyone=true` by an HR member also count as self-targeting? |

**Spec setup re-alignments** (assertions unchanged):
- **G-02:** after the G-22 fix, the sensitive grant sets `must_change_password`. The test now completes that step, so the request reaches the visibility check instead of stopping at `account.usable`.
- **Device specs:** they enable `hr.attendance.device_push_enabled` (off by default).

**New specs (tagged; all fail on the working tree):**

| File (`tests/Security/…`) | Test | Failure now |
|---|---|---|
| `Complaints/H25To30ComplaintDecisionsTest.php` | H-25: a revoked Deputy's complaint is hidden from CEO delegates | the delegate is a handler |
| | H-30: CHECK on `department_manager` ⇒ routing manager set; a violating insert is refused | no such CHECK |
| | *guards (pass):* H-27 current head excluded; no unfrozen department-manager rows remain | – |
| `Identity/H29SensitiveNoEmailResetRefusedTest.php` | H-29: sensitive account without an email → 422, no request | 202 (a regression of the approval flow; `d2b4500` answered 422) |
| `Attendance/G46RogueDeviceApprovalTest.php` | G-46 ×3: quarantine until a second approval; an IP change → pending, the changer can't approve; CEO and Deputy notified; approval audited | punches applied; no approve route (404); no notifications |
| `Attendance/IclockDisabledByDefaultTest.php` | default false (config file, env unset); off → all 8 `/iclock` routes 404 | `null`; 200 |
| | *guard (passes):* on → works as before | – |
| `Platform/G47CanonicalUuidSweepTest.php` | 17 self and party checks: the actor's own id in UPPER case must give the same refusal as lower case (delegations, CEO complaint delegations, complaints, warnings, thank-you letters, evaluations, terminations, roles, temporary passwords, employee record, department manager on update and create, manual punch, unmatched link, schedule override, handover, custody transfer) | `delegation to oneself`: lower case 422, UPPER case **500** (`Rule::notIn([$delegator->id])` against the raw id). On `d2b4500` the thank-you letter case also differed (403 vs 422). |

**G-46 contract:**
- `POST /attendance/devices/{device}/approve` returns 200, or 403 when the approver is the person who registered the device or made the last IP change.
- `data.approval_status` is `pending` or `approved`; any `allowed_ips` change sets it back to `pending`.
- While pending, pushes answer OK and every punch is quarantined.
- Note for the lead: `AttendanceDevice::factory()` must keep producing **approved** devices.

**H-30 note for the lead:** `ComplaintFactory` creates `department_manager` complaints without a routing manager, so once the CHECK lands the factory needs one.

**G-47: id comparisons on request input** (grep of `src/`, working tree; comparisons between two stored values are canonical and not listed):

| Place | Comparison | Status |
|---|---|---|
| `Workflow/Http/Requests/StoreDelegationRequest.php` (rules) | `Rule::notIn([$delegator->id])` against the raw `delegate_employee_id` | **open** (sweep: 500) |
| `Letters/Http/Requests/ThankYouLetterIndexRequest.php:35` | `$employeeId !== $user->employee_id` (raw) | fixed on the live tree (sweep passes) |
| `Shared/Services/OwnRecordGuard.php:36` `isOwn()` | `===` on a string id (callers pass raw input: `StoreManualPunchRequest.php:30`, `LinkUnmatchedPunchesRequest.php:28`) | per-site fixes; should go away with boundary normalization |
| `Organization/Services/DepartmentRules.php:75,97` | `sameId()` / `Str::lower` per site | per-site fix |
| `Store/Services/HandoverService.php:141,222` | `OwnRecordGuard::same()` per site | per-site fix |
| `Calendar/Http/Requests/SaveOverrideRequest.php:31` | `in_array` on the input `employee_ids` | per-site fix |
| `Custody/Actions/TransferCustody.php:46` | raw `=== $toId` (same-holder check) | availability only |
| `Complaints/Actions/DiscloseComplaint.php:61` | `in_array($employeeId, $allowed, true)` raw | refuses an upper-case id (availability only) |
| `Leave/Models/LeaveType.php:128` | `$viewer->employee_id === $employeeId` (parameter) | check what the callers pass |

**Counts after round 2:**
- `security-spec` group: **35** tests. 9 fail (the new specs above). 26 pass and wait for slave2's report.
- Untagged `tests/Security`: **118** tests, all pass.
- Tags removed this round: 57 (31 slave1/slave4 + 26 slave3).
- No worker edit found in `tests/Security`; every change since the last snapshot is the auditor's.


**Round 2b** (after slave2's report and the H-30 CHECK landing):
- **G-40 legacy probe re-aligned** (my test; the forced change is noted here). The H-30 CHECK now refuses a department-manager complaint without a frozen manager, so the setup that nulled the manager also sets `channel = hr`, which is how H-30 treats legacy rows.
  - The "closed" case's assertion is unchanged.
  - In the "re-parent" case, the department now moves under GM (manager without hr) and the assertion targets that manager. Under H-30 an HR member legitimately handles an HR-channel complaint, so the old target ($hr) no longer expressed the rule, which is that the new ancestor manager never gets it.
- **Passing but not yet reported fixed** (tags stay until the worker reports and the auditor reviews): `/iclock` flag ×2, the H-30 CHECK, and the G-47 sweep.
- **Still failing:** G-46 ×3, H-25, H-29 and P-A01 (c).
- **Counts:**
  - `security-spec`: **13** tests (6 fail, 7 pass and wait for review).
  - Untagged `tests/Security`: all pass.
  - 21 more tags removed in this round.


**Round 3** (lead fixes; reviewed and bypass-probed):

| Finding | Verdict | Evidence |
|---|---|---|
| G-47 (lead) | **ACCEPTED** | `CanonicalizeUuids` sits in the api group, before `SubstituteBindings`, and covers route parameters, query, form and JSON (recursively). The sweep (17 checks) passes. Bypass attempts: braces, no hyphens and `urn:uuid:` forms are refused by the `uuid` rule itself (same regex as `Str::isUuid`); no id field is validated by `exists` without `uuid`. Residual Info: ids used as array **keys** are not canonicalized (none are used for self-checks today). |
| `/iclock` flag (lead) | **ACCEPTED** | `EnsureDevicePushEnabled` is on the device-push group, read per request; the default is false. |
| H-30 CHECK (lead) | **ACCEPTED** | The constraint is `channel <> 'department_manager' OR routing_manager_employee_id IS NOT NULL OR status = 'closed'`. That differs from the spec text: closed legacy rows keep their history. Probe `Complaints/H30ClosedLegacyRowsTest.php` (now an untagged guard) shows a manager appointed later still cannot read a closed legacy department-manager row, so the deviation is accepted. `ComplaintFactory` sets a routing manager. |

**New spec:** `Workflow/H31PastCompanyOverrideTest.php`, 3 tagged plus 1 guard. Today a past company-wide override is created at once (201) instead of pending (202), the edit into the past answers 200, and there is no approve route (404). The guard (a future-only override is applied at once) passes.

**Counts after round 3:**
- `security-spec`: **12** tests.
  - Failing: 4 (G-46 quarantine-until-approval, H-31 ×3).
  - Passing but still tagged: 8. These are G-46 ×2, H-25, H-29 and P-A01 ×4 including (c); workers are finishing them and haven't reported them yet, so they are not reviewed.
- Untagged `tests/Security`: all pass.


**Round 3b:**

| Finding | Verdict | Evidence |
|---|---|---|
| H-25 (slave1) | **ACCEPTED** | The party check also uses the reason recorded at filing (`forced_reason` ceo or deputy_ceo), so it survives removal of the role. Probe `Identity/Round3H25H29BypassTest.php` H-25 (b), a department run by a former Deputy, passes. |
| H-29 (slave4) | **REJECTED** | Bypass `Identity/Round3H25H29BypassTest.php` H-29 (b): HR requests a no-email reset for an **ordinary** account (pending), the CEO then grants that account hr, and the Deputy's approval still answers **200 with a readable password** for what is now an HR account. `SensitiveGrant` cancels only pending first-email requests, not pending password-reset requests. **Safe behaviour:** the approval is refused (403/404/409/422) and no password is returned. A sensitive grant should cancel every pending request, or the approval should re-check H-29. |

**Spec setup fix (G-46, my error, reported by slave2):** test 1 pushed a 12:00 punch while the clock stood at 08:00, so H-16 quarantined it as `future`. The setup now travels to 12:05 before that push; the assertion is unchanged.

**G-46 (slave2): REJECTED.** The device-side rule works: all 3 G-46 specs pass after the setup fix (pending on create and on IP change, `device_pending` quarantine, approval refused to the registrant and to the last IP changer, CEO and Deputy notified).
- **Bypass:** `Attendance/G46BypassRegistrantReleasesQuarantineTest.php`. The registrant HR1 releases the forged colleague punches **himself** through the quarantine review: single release 200, release-batch 200. The review blocks only one's own punches.
- **Safe behaviour:** a punch quarantined because its device is pending is released only by approving the device (a second person), or never by the device's registrant or last IP changer.

**H-29 (slave4), re-check: ACCEPTED.** Both specs pass. `SensitiveGrant::secure()` cancels every pending reset request, of either kind, and the approval re-checks H-29: an account that has become sensitive gets 422 and no password is generated. The approval-time re-check covers any role path. The paths that grant roles are `SyncUserRoles`, `GrantRoleCommand` and `CreateUserAccount` (a new account, so nothing is pending); `CreateEmployeeAccount` gives only `employee`. Tags removed.

**Final re-verification (slave2's last items):**

| Finding | Verdict | Evidence |
|---|---|---|
| P-A01 ×4 incl. (c) | **ACCEPTED** | Targeting a department whose subtree contains one's own gives 403; ids are canonical. Tags removed. |
| H-31 ×3 | **ACCEPTED** | A past company-wide override gives 202 pending, and pending overrides are ignored by `WorkCalendar`. Approval by another HR member, the CEO or the Deputy; the requester gets 403. Extra probe `Workflow/FinalRoundBypassTest.php` H-31 (c), switching a past departmental override to company-wide, gives 202: passes. Tags removed. |
| G-46 registrant release | **ACCEPTED** | Punches quarantined while their device is pending can't be released through the review (422), and the registrant or last IP changer can't release any punch of that device. Tag removed. |
| G-46 | **REJECTED** | New bypass `Workflow/FinalRoundBypassTest.php` G-46 (c). A pending device delivers a **60-day-old** buffered punch, and approving the device **applies it**, skipping the H-16 back-dated review. **Safe behaviour:** a device approval releases only punches inside the accepted time window; back-dated or future ones stay quarantined for an explicit HR review. |

**Spec fix (H-19, flaky; reported by the lead).** The old check compared only the digits of two numbers, so two random references whose single digits were adjacent (7 and 8) failed it in about 2% of runs. The rewrite files 12 complaints and asserts three things: no `CMP-YYYY-<counter>` format, all 12 numbers unique, and filing order differs from sorted order (a chance failure is about 1 in 12!). The intent is unchanged. It passes 3 runs out of 3 on the working tree and still fails on `d2b4500` (`CMP-2026-0001`).

## 7. Pre-launch checklist

**MANDATORY (owner):** every item below must be done and checked before go-live.

| # | Item | Source | Status today |
|---|---|---|---|
| 1 | `APP_ENV=production`, `APP_DEBUG=false` (`.env.example` ships `local`/`true`). In `local`, `DatabaseSeeder` seeds **demo accounts with password `password1`**: never seed with `local`, and verify no demo users exist in production. | G-34 | Manual |
| 2 | API docs (`/docs/api`, `/docs/api.json`, `/docs/swagger`) are closed in production (`viewApiDocs`). Staging must not be public, or must gate them. | G-34 | Manual |
| 3 | `config/filesystems.php`: `local.serve => false` (a one-line fix; do it now). | G-20 | **Open** (test fails) |
| 4 | Refresh cookie Secure in production (`HR_REFRESH_COOKIE_SECURE` true); `SESSION_SECURE_COOKIE=true`; HTTPS with HSTS at the proxy. | §1.3, P-A03 | Manual |
| 5 | `CORS_ALLOWED_ORIGINS` set to the exact frontend origin(s); never `*`. | §1.3 | Manual |
| 6 | A queue worker runs (`queue:work`, supervised) and the scheduler cron is active (`/up` heartbeat). Otherwise mail, push, escalations and deadlines silently stop. | §1.4 | Manual |
| 7 | `MAIL_MAILER` is a real transport, never `log` or `array` (reset links would land in `laravel.log`). | P-B07 | Manual |
| 8 | **APP_KEY backed up** offline, separately from DB backups. Losing it loses every complaint, file and encrypted field; leaking it plus a DB dump decrypts them (R-02). | R-02 | Manual |
| 9 | `TRUSTED_PROXIES` = the proxy CIDR only; devices allow-listed by their real public IP (/32). | P-A09, G-04 | Manual |
| 10 | Postgres: the runtime role is not the table owner (INSERT/SELECT only on `audit_logs` and the complaint tables), so the triggers can't be disabled. | P-A08 | Manual |
| 11 | `failed_jobs` retention is short, and `storage/logs` are protected and rotated. | P-A07 | Manual |
| 13 | Device connection decided and tested on the real iFace950 Plus, including offline buffering; `HR_DEVICE_PUSH_ENABLED` switched on only then. | G-04 (DEFERRED), ICLK | **Open** |
| 12 | Frontend: `npm audit`, raw-HTML sinks, token storage. | §3 | **Awaiting frontend input** |
| 13 | **Same site for the frontend and the API** (added by the lead, owner decision 2026-11-21): in production `hr-front` and the API must share one registrable site (e.g. `hr.company.com` + `api.company.com`), otherwise the `SameSite=Strict` refresh cookie is never sent and sessions can't be refreshed. Localhost is fine. | F7 (`docs/PHASE_10_PLAN.md`) | Manual |
| 14 | **Device connection decided and tested on the real iFace950 Plus before go-live** (owner, 2026-11-22: hosting is external; there is no VPN on the router, no relay box and no static IP; the connection method is decided at the end). | G-04, H-16 | **Open** |
| 15 | **Daily database backups** (plus `storage/app/private`), off-server and encrypted; quarterly restore drill. | `docs/DEPLOYMENT.md` | Manual |
| 16 | **Offline backups of APP_KEY and of the dedicated complaint key** (H-22), kept separately from the data backups. | R-02, H-22 | Manual |
| 17 | **HTTPS everywhere** (HSTS), except `/iclock` on plain HTTP only if the device can't do HTTPS (its protection is part of the device connection decided in #14). | §7 | Manual |
| 18 | Owner decision 2026-11-21: **no account-wide login lockout** across IPs (it would let anyone lock out the CEO); spraying is throttled per IP (G-14). | G-14 | Decided |
| 19 | **Never use the test complaint key** from `phpunit.xml` (it is public in the repository history): `hr:production-check` refuses it (lead, owner request 2026-11-21). Generate a fresh key for production. | H-22 | `hr:production-check` |


## 8. Final state (Phase 2 close)

### 8.1 Tests still tagged `security-spec` (owner rule: each listed with a reason)

**None. The group is empty.**
- The last items were accepted after the final check: G-46 (c), with the approval re-checking each pending punch against the H-16 window as of its push; and H-32.
- The final bypass probe `Workflow/FinalRoundBypassTest.php` H-32 (d) passes. It covers the requester changing the schedule of an already approved past override: the change goes back to pending, and the new schedule is not applied.
- `tests/Security`: **170 tests in 63 files, all pass** (serial, `hr_test_w1`).
- No worker edit was found in `tests/Security` at any review; every change there is the auditor's.

Info residual: an override that starts **today** is applied at once, although it can cover lateness already recorded this morning (ruled: see §8.3 #8).

### 8.2 Final summary (Status: **fixed**, **deferred**, **needs decision**, **open**. A Low item marked open was not part of the Phase 2 scope, which covered findings rated Low-Med and above. **Owner ruling:** every open Low item is fixed before go-live, test first, or is listed explicitly as an accepted risk)

> **Commits (lead, 2026-11-21):** the fixes were committed per category: `2918c40` platform (central UUID canonicalization, own-record guard, production check, migrations, config), `99c1ea0` complaints, `8c68cc1` accounts and identity, `da0e93f` attendance devices, `fe6e282` separation of duties and privacy. The full gate (Pint, PHPStan level 8, 2504 tests incl. all 170 `tests/Security` tests) ran on the final state that was pushed; the intermediate category commits were not gated one by one.


| ID | Sev | Status | Verified by (`tests/Security/…`) | Commit |
|---|---|---|---|---|
| G-01 | High | fixed | Complaints/ComplaintExploitsTest (G-01, G-01b); H25To30 (H-25); Round3H25H29Bypass (H-25 b) | 99c1ea0 |
| G-02 | High | fixed | ComplaintExploitsTest (G-02); PerformanceAndConfigExploitsTest (H-14, H-14b) | 99c1ea0, 2918c40 |
| G-03 | High | fixed | IdentityExploitsTest (G-03 ×2); H01NoEmailResetApproval; H01ResetSafeguards; H29SensitiveNoEmailResetRefused; Round3H25H29Bypass (H-29 b) | 8c68cc1 |
| G-04 | High | **deferred** (owner: to the end, not blocking; `/iclock` off by default) | DevicePushExploitsTest; H16DevicePinningAndQuarantine; H16QuarantineReview; H16BypassAllowListForms; IclockDisabledByDefault | — |
| G-05 | Med-High | fixed | DevicePushExploitsTest (G-05) | 8c68cc1, da0e93f, 2918c40 |
| G-06 | High | fixed | IdentityExploitsTest (G-06, G-06c) | 8c68cc1 |
| G-07 | High | fixed | ComplaintExploitsTest (G-07 ×2); Organization/G07BypassUppercaseUuid; G07BypassMoveEmployeeUnderSelf | fe6e282 |
| G-08 | Medium | fixed | ComplaintExploitsTest (G-08a/b); Phase2IdentitySpec (H-20 ×2) | 8c68cc1 |
| G-09 | Medium | fixed | ComplaintExploitsTest (G-09); G09BypassInactiveCoAccused; G09BypassRerouteNoReeval | 99c1ea0 |
| G-10 | Medium | fixed | SeparationOfDuties (G-10a/b); G10Bypass* ×5; H04OwnRecords | fe6e282 |
| G-11 | Medium | fixed | SeparationOfDuties (G-11); G11BypassUppercaseSelfHandover; Round2Slave2Bypass (G-11 c) | fe6e282 |
| G-12 | Medium | fixed | SeparationOfDuties (G-12); G12BypassStaleEvaluatorAccess | fe6e282, 99c1ea0 |
| G-13 | Medium | fixed | PerformanceAndConfigExploitsTest (G-13) | fe6e282 |
| G-14 | Medium | fixed (no account lockout, by decision) | IdentityExploitsTest (G-14); G14BypassIpv6Rotation; G14BypassChangePasswordOracle | 8c68cc1 |
| G-15 | Med-Low | fixed | Phase2IdentitySpec (G-15 ×2) | 8c68cc1 |
| G-16 / P-B10 / P-B09 | Med-Low | fixed | Leave/H17RestrictedLeaveTypeHiddenFromManagers; H17BypassRequestHistory; H17BypassQuoteBalance | fe6e282 |
| G-17 | Low-Med | fixed | ComplaintExploitsTest (G-17); G17BypassDeputyNotTaggedDeputy | 99c1ea0 |
| G-18 | Low-Med | fixed | Phase2ComplaintSpec (G-18) | 99c1ea0 |
| G-19 | Low | open (no spec) | – | — |
| G-20 | Low | fixed | PerformanceAndConfigExploitsTest (G-20) | 2918c40 |
| G-21 | Low | open (no spec; email and renewal push in clear) | – | — |
| G-22 | Low-Med | fixed | Phase2IdentitySpec (G-22); G22BypassKnownPasswordSurvivesGrant | 8c68cc1 |
| G-23 | Low | open (no spec; `login` / `file` meta keys) | – | — |
| G-24 | Low | open (no spec) | – | — |
| G-25 | Low | part 3 fixed; parts 1–2 open | IdentityExploitsTest (G-25) | — |
| G-26, G-27, G-28, G-29, G-30, G-31, G-32, G-35, G-36, G-38 | Low / Info | open (no spec) | – | — |
| G-33 | Low | partly fixed (change-password throttled); forgot-password timing open | G14BypassChangePasswordOracle | — |
| G-34 | Low | pre-launch checklist (§7) | – | — |
| G-37 | Info | fixed by H-11 | Store/H11HrHandoverWithoutStorekeeper | fe6e282 |
| G-39 | Info | decided as is (H-15) | – | — |
| G-40 | Low → High with G-07 | fixed (H-30) | ComplaintExploitsTest (G-07+G-40); G40BypassLegacyUnfrozenComplaint; H25To30 (H-30); H30ClosedLegacyRows | 99c1ea0 |
| G-41 | Critical | fixed | G41EmailChangeTakeover ×4; G41BypassPendingThenPromote; H01ResetSafeguards (G-44, decisions 2 and 3); Phase2IdentitySpec (L-01) | 8c68cc1 |
| G-42 | Low-Med | fixed | Letters/G42RecommenderDecidesWarning | 8c68cc1 |
| G-43 | Low-Med | fixed | Custody/G43CounterReviewsOwnCount; G43BypassFollowerReviewsCount | fe6e282 |
| G-44 | High | fixed | H01ResetSafeguards (G-44 ×2) | 8c68cc1 |
| G-45 | Medium | fixed | Attendance/G45HrRegistersOwnDevice | da0e93f |
| G-46 | High | fixed | G46RogueDeviceApproval ×3; G46BypassRegistrantReleasesQuarantine; FinalRoundBypass (G-46 c) | da0e93f, fe6e282 |
| G-47 | High | fixed (central `CanonicalizeUuids`) | Platform/G47CanonicalUuidSweep | 2918c40 |
| H-04 remainder, H-11 | decided | fixed | Workflow/H04OwnRecords; Store/H11HrHandoverWithoutStorekeeper | fe6e282 |
| H-21 / P-B15, H-28 | decided | fixed | Leave/H21ShortenIntoThePast; H21BypassPastHolidayRefund | fe6e282 |
| H-22 / R-02, P-B07 | decided | fixed | Complaints/H22DedicatedComplaintKey; H22BypassAppKeyAlias; H22BypassProductionCheck | 99c1ea0 |
| H-31 | decided | fixed | Workflow/H31PastCompanyOverride; FinalRoundBypass (H-31 c) | fe6e282 |
| H-32 | decided | fixed | Workflow/H32PastOverrideAnyTarget; FinalRoundBypass (H-32 d) | fe6e282 |
| ICLK | decided | fixed | Attendance/IclockDisabledByDefault | da0e93f |
| P-B01 / H-18, H-27 | Low-Med | fixed | PB01ConfidentialSeenByOwnHeadWithHr; PB01BypassComplainantTransferred; H25To30 (H-27 guard) | 99c1ea0 |
| P-B03 / H-19 | Low | fixed | Phase2ComplaintSpec (H-19) | 99c1ea0 |
| P-B11 | Low-Med | fixed (Info residual: renewal audit rows) | PB11AuditLogRevealsWarningsToSysadmin; PB11BypassWarningSubjectRows | 8c68cc1 |
| P-A01 | Low-Med | fixed | Workflow/PA01ScheduleOverrideTargets; PA01BypassSelfTargetVariants; Round2Slave2Bypass (P-A01 c) | fe6e282 |
| H-09 | Low | fixed | IdentityExploitsTest (H-09); H09BypassSysadminEditsStorekeeperRole | 8c68cc1 |
| H-10 | Info | fixed | PerformanceAndConfigExploitsTest (H-10) | 8c68cc1, 2918c40 |
| P-B02, P-B04, P-B06, P-B14, P-B16, P-A02, P-A03, P-A04, P-A05, P-A06, P-C01 | Low | open (no spec) | – | — |
| P-B05, P-B08, P-B12, P-B13, P-B17, P-A07, P-A08, P-A09, P-A10 | Info | open (P-A08, P-A09: checklist §7) | – | — |

### 8.3 Needs human decision (open)

| # | Item |
|---|---|
| 1 | (b) The Deputy CEO deciding warnings, renewals and terminations about the CEO. **Owner ruling: keep the current default (the Deputy CEO decides about the CEO); the owner confirms later. NOT blocking.** |
| 2 | G-04: the device connection method (decided at the end; no VPN on the router, no relay box, no static IP), tested on the real iFace950 Plus including offline buffering, before `HR_DEVICE_PUSH_ENABLED` is switched on. **Owner ruling: deferred to the end; `/iclock` stays off until then. NOT blocking.** |
| 3 | H-30: the lead's interpretation, a conditional CHECK that also exempts closed legacy rows. **DECIDED (owner, 2026-11-22): keep the exception** (every open and future manager-channel complaint records its manager; closed legacy complaints stay as they are, never rewritten). |
| 4 | ~~H-32~~ **RESOLVED** (owner, DECIDED §6.3): any override covering a past date waits for a second person. Spec `Workflow/H32PastOverrideAnyTargetTest.php` (3 tagged + 1 guard). Today it fails: 201 or 200 instead of 202. |
| 5 | H-01: the approver of a no-email reset receives the one-time password and could log in first, which clears the security notice. The mitigation is weak, but the contract is met. |
| 6 | The remaining **Low** items (§8.2 "open"). **Owner ruling: they WILL be fixed before go-live in the next round**, test first as before. The auditor writes their specs after this round. Any Low item not worth fixing gets an explicit "accepted risk" line with the reason (the auditor proposes, the owner decides). |
| 7 | Info residuals: renewal-case `employee_id` / `new_contract_id` visible to the system admin in the audit log; array-key UUIDs not canonicalized; a new hire can be created straight into one's own department. |
| 8 | **H-33, today overrides: DECIDED (next round, with the Low items; not blocking now).** Owner: an override starting TODAY counts as past once the workday has started for ANY of its targets (by their schedule's start time today). Created before the start of work: applies at once. Created after: needs a second person, like H-32. The spec is written first in the Low-items round. |

### 8.4 Breaking / needs review (API and behaviour changes the frontend must know)

| Area | Change |
|---|---|
| Auth | `login` answers 429 after 30 failures per minute per IP (IPv6 per /64); `change-password` is throttled. New `POST auth/confirm-email {token}`. `GET auth/me` and the login response carry `data.security_notice` (`reset_requested_by`, `reset_approved_by`, `reset_at`, `recent_logins[]`) after an approved no-email reset. Reset links are blocked for 72 h after an email change. |
| Accounts | `POST users/{id}/temporary-password`: a used account gets an emailed link (no plaintext); a no-email ordinary account gets **202** with a pending request; a sensitive no-email account gets 422. New `GET password-reset-requests`, `POST password-reset-requests/{id}/approve` (one-time password, `Cache-Control: no-store`), `…/reject`, `…/cancel`. A sensitive role grant rotates the password and signs the account out (the holder must use the reset link). |
| Employees | An email change is **pending** until the new address confirms (the old address is notified). Sensitive accounts' email: 403 (server command `identity:change-email`). A first email on a used account answers **202** `kind: first_email`. Clearing an email: 422 `identity.account_email_required`. `POST employees` requires an email. HR's own records (contract, job, department, hire date, fingerprint, custody, leave, punches): 403. Moving an employee into one's own reach: 403/422. |
| Roles and organization | Seat roles (ceo, deputy_ceo) are refused by the API (422). System admin can't be combined with hr, ceo or deputy_ceo. Storekeeper is granted by HR or the CEO only. `organization.manage` and `attendance.devices` are sensitive. Nobody appoints themselves manager. |
| Settings | `complaints_escalation_user_id`: CEO or Deputy only; it must hold hr and is cleared when hr is removed. |
| Leave | For managers, restricted types (sick, maternity) appear as plain leave (`leave_type` masked) in the list, detail, balances, history, quote, request history, department report and notifications, and a restricted type filter is ignored. Shortening a leave into the past: 422. A past holiday no longer auto-refunds. |
| Complaints | Number format: random reference (e.g. `CMP-XXXX-XXXX`). A Deputy CEO inside HR shows `forced_reason: deputy_ceo` (not `administration_hr_staff`). The level may rise on forward, escalation or reroute. Manager changes reroute open complaints to HR. Complaint features need `HR_COMPLAINTS_KEY` (or `_FILE`). |
| Evaluations | The consistency report has no `grade_distribution` (`uniform_grades` flag instead). Reassignment is limited to managers up the tree or HR. |
| Attendance | `/iclock` answers 404 unless `HR_DEVICE_PUSH_ENABLED=true`. Device allow-lists take single addresses only. Devices carry `approval_status` and need `POST attendance/devices/{id}/approve` by a second person. New quarantine endpoints: `GET attendance/quarantined-punches` (`meta.offline_period`), `POST …/{punch}/release`, `…/void`, `POST …/release-batch`. Punches carry `is_quarantined` and `quarantine_reason` (`backdated`, `future`, `device_pending`). An import of one's own PIN is marked invalid (`own_punch`). |
| Schedule overrides | **Any** override covering a past date (company-wide, departments or named employees; also an edit that moves one into the past or changes its targets / schedule) answers **202** pending and has no effect until `POST schedule-overrides/{id}/approve` by a second person (403 for the requester); `approval_status`. Future-only overrides apply at once. Self or own-subtree targets: 403/422. |
| Store and letters | HR hands over only when no storekeeper is active (never to itself). A warning's recommender can't decide it. |
| Platform | All UUIDs are lower-cased at the boundary (no response change). New deploy check `php artisan hr:production-check`; new env `HR_COMPLAINTS_KEY` / `HR_COMPLAINTS_KEY_FILE` and `HR_DEVICE_PUSH_ENABLED`. |

## 9. Phase 10 audit round (2026-11-22): matrices review and specs first

**Scope:** `docs/PHASE_10_PLAN.md` §2–§7 (including §6b, the contract, and §6c) and the decisions in `PHASE_11_PLAN.md` §0, with Q2–Q6 DECIDED by the owner (§9 of the plan).
- The features don't exist yet, so every `security-spec` test below fails today. A test was accepted only when it fails because the feature is missing (404 route, missing key or column), never because of a setup error.
- Each test was run serially on `hr_test_w1`.
- Four read-only helpers wrote draft spec files from the plan alone; the auditor reviewed, adjusted and ran every file.

### 9.1 Permission-matrix review: gaps and points to confirm (before the specs)

| # | Item | Gap / point | Proposal |
|---|---|---|---|
| M-1 | F3 | A flag can disclose **hidden state of another record**. For example, `terminate` false on an employee because a termination request is pending, or a recommend-warning flag false because a warning is open: a department head would learn that the case exists. | Rule: a flag may depend only on data the viewer can already see; otherwise it is computed as if the hidden record did not exist (the endpoint's later 422 is acceptable). |
| M-2 | F3 | Five families have no show route (approval steps, termination requests, password-reset requests, quarantined punches, schedule overrides). | Pin in §6b: their `abilities` sit on the list row (steps: on the inbox row). The spec assumes this. |
| M-3 | F3 | Body-dependent flags (complaint `raise` / `assign` / `disclose`, evaluation `reassign`, user `roles`, custody `transfer`): §6b does not say which valid body defines the flag. | Define per key (spec: "the natural next step"; false when no valid target exists). Owner/lead decision. |
| M-4 | F3 | Idempotent no-ops answer 200 (activate an active user, re-acknowledge), so by the contract the flag is `true`. | Confirm, or answer 422 for no-ops so the flag is false. |
| M-5 | F3 | Some actors can act on records they cannot see (the CEO approving a device or schedule override while the list is 403). | Allowed, but the frontend never sees a flag for them. Listed by the harness on STDERR; no rule change. |
| M-6 | F6 | The Deputy CEO decides renewals and the CEO approves terminations without seeing the salary. | Confirm intended (the plan says so). Renewal-case, termination-request and contract payloads embedded in them must drop `salary` (covered by the absence specs). |
| M-7 | F6 | §6b does not name the sort/filter parameters. | The spec assumes `sort=salary` / `sort=-salary` and `salary_min` / `salary_max`; pin in §6b. |
| M-8 | F6 | Letter templates (`{{salary}}`) and archived letter PDFs could carry a salary to viewers of the employee file. | Rule: no salary placeholder in templates (or rendered only for HR). The spec for exports and notifications covers the other channels. |
| M-9 | F2 | The CEO heads the root department, so `scope=team` gives the CEO every request in the company (masked). P-B13: CEO and Deputy read every fingerprint correction through `attendance.view_all`; the feed would inherit that through `isVisibleTo`. | Confirm that CEO "team" = whole company; decide whether `attendance.view_all` should still open others' correction requests (recommendation: no; decisions only). |
| M-10 | F2 | §6b does not list the row `type` values. | Pin the enum (`leave_request`, `item_request`, `administrative_need`, `fingerprint_correction`, `memo`, …). The spec compares ids only. |
| M-11 | F4 | The matrix has no row for a plain employee. | The spec assumes 403. |
| M-12 | Exports | Permissions are re-checked at download, but not at **run time**: a permission removed between POST and the job run would still produce the file. | Rule: the job re-checks the requester (active, still allowed) before building. |
| M-13 | Exports | The audit meta stores `filters`, which may hold free text (a `search` name) or employee ids. The system admin reads audit meta. | The V11 private set must cover export filters for non-HR readers. |
| M-14 | Exports / A3 | "Another user with the link → 403" can only mean a link whose `by` names someone else, because signed links are opened without a token (as every other file route). | The auditor's reading, used in both specs. |
| M-15 | Exports | The list key → list endpoint mapping (attendance, balances, contracts, custody, evaluations, circulars) and the file layout (header row, translated headers, flattening of nested rows) are not fixed. | Pin in §6b. The specs mark them ASSUMPTION and compare ids and name-like cells only. |
| M-16 | G-19 | Logging CEO complaint delegations to `audit_logs` conflicts with "complaint data never in audit_logs", and the system admin would learn who the CEO's delegate is. | Owner decision: log them in `audit_logs` with the delegate hidden from the system admin (V11), or in the complaint module's own log. The spec checks `audit_logs` and stays open until decided. |
| M-17 | H-33 | No rule when none of the override's targets works today (weekend or holiday). | The spec avoids the case; owner to rule. |
| M-18 | G-26 / P-B14 | If excluding the submitter leaves nobody to decide, the outcome is not defined. | The spec accepts either refusing the submission or the submitter's 403. |
| M-19 | Q5d | 2 running exports per user: the 3rd **waits queued** (auditor's choice, not 429). | Specified. |

### 9.2 Specs written (all tagged `security-spec`; failing today for the stated reason)

| Item | File(s) (`tests/Security/…`) | Tagged tests (cases) | Fails today because |
|---|---|---|---|
| F3 flag ⇔ endpoint | `Platform/F3AbilitiesContractTest.php` + support `F3AbilitiesHarness.php` | 6 tests: 21 families, 46 record states, about 2,050 actor × action probes | no `abilities` object on any resource |
| F3 complaint disclosure | `Platform/F3ComplaintFlagDisclosureTest.php` | 3 (+1 guard: invisible complaints 404 for 8 non-viewers) | no `abilities` object |
| F6 salary (incl. Q2, Q3) | `Employees/F6SalaryTest.php` | 8 (+2 guards: CEO/Deputy can't edit while another HR member is active; renewal notices never carry a salary) | no `salary` column or keys; sort/filter ignored (200); no audit value |
| F2 feed, F4 range, F5 all contracts | `Workflow/F2F4F5FeedAttendanceContractsTest.php` | 8 | `requests/feed` and `GET contracts` 404; `attendance/department` accepts more than 93 days |
| Exports (incl. Q4–Q6) | `Exports/*` (8 files + `ExportsSupport.php`) | 224 cases (list parity 18 cases × 7 viewers, scope, complaints, formula injection, download, queue and audit, catalog, notifications, limits) | `/api/v1/exports*` 404; `exports` table missing |
| A2 count lines | `Custody/A2InventoryCountLinesValidationTest.php` | 0 (8 **guards**: already enforced by `CountActionRequest` + `SaveInventoryCountLines`) | – (A2's remaining work is the OpenAPI body, A1) |
| A3 print link | `Store/A3HandoverPrintLinkTest.php` | 4 (+1 guard: the Bearer route keeps its policy) | `print-link` 404 |
| Low items + H-33 + §8.3 #7 | 19 files: `Complaints/` G19, G38, PB02, PC01; `Identity/` G23, G24, G35, Info83 (renewal ids), PA04; `Leave/` PA02 (+P-B16 guard); `Letters/` G31, G32; `Platform/` G21, G30, Info83 (array-key UUIDs), PA05/PA06; `Workflow/` G26/P-B14, G27, H33 | 33 tagged (+21 guards) | each failure checked: see the per-file header ("Fails today …") |

**Totals:** `tests/Security` now has **204 untagged tests, all passing**, plus the tagged group above. The tagged group has 92 tagged `it()` blocks; with dataset rows it is about 290 cases.

**F3 harness caveat:** its body and setup self-checks only run once a resource carries `abilities`. A setup or body error that surfaces then is the auditor's to fix in the harness, not the workers'.

### 9.3 Low items: accepted risks (**owner: ACCEPTED 2026-11-22** for G-28, G-29, P-B16 residual, P-B04, P-B06, G-30 endpoint move, P-A03 (verified at the proxy, checklist §7 #4); **G-36 and the new-hire residual: FIXED INSTEAD**, see §9.4)

| Item | Residual risk | Reason | Compensating control |
|---|---|---|---|
| G-28 | A holder of `approval_chains.manage` can drop the manager or HR step, route a chain straight to the CEO or Deputy, or deactivate a chain. | Chain design is configuration the owner gave to HR; a structural rule would be a business decision. Self-approval through a chain without a manager step is closed by G-26 / P-B14. | Sensitive permission, HR only; every change audited; submitted requests keep their snapshot; a deactivated chain fails submissions with a clear 422. |
| G-29 | A sick-type leave type created without `attachment_restricted` can be requested through a memo, whose text approvers read. | Whether a type is medical is configuration; the flag is the single source of truth (it also drives the E5 and E8 masking). | Seeded medical types carry the flag; memos refuse types whose attachment rule applies; `leave_types.manage` is HR only and audited; the admin guide says "set Restricted for any medical type". |
| P-B16 (residual) | An approved leave whose last day has passed stays approved until the daily completion run, so HR can attach a file for up to about a day. | The finding is fixed (completed, cancelled and rejected leave refuse attachments: guards). The window is one scheduler cycle and HR only. | Attachments record the uploader; restricted types stay restricted. |
| P-B04 | After a delegation is revoked, hr is removed or a manager changes, the former handler keeps the in-app notices already sent, and a queued email still goes out. Each says only "a complaint needs your attention", with the id. | Purging on three events plus a live re-check in the mail costs more than the leak, which is no content, level, number or names. | Content-free notices; opening the link gives 404 (live re-check); disabled accounts get no mail; reads go to `complaint_access_logs`. |
| P-B06 | A signed complaint-attachment URL works as a bearer link for 5 minutes. | Requiring a token breaks plain browser downloads; the window is short and the link is bound to `by`. | 5-minute life; live re-check of `by`'s access and active state; logged per download; `no-store`, `nosniff`. |
| G-30 (endpoint move) | Someone who knows another user's push endpoint URL can re-register it and stop that user's pushes. | The latest subscriber wins on a shared browser; the endpoint is unguessable and payloads are encrypted for the browser. | In-app and email unaffected; unsubscribe only removes one's own row. The internal-host half has a spec (`Platform/G30…`). |
| G-36 | Item requests have no human-readable number, and the handover print does not show the request. | Record keeping, not security: handovers have a gapless number plus `item_request_id`. | Traceability through the handover number; move to the functional backlog if wanted. |
| P-A03 | The API sends no security headers. | A JSON API with bearer tokens; the headers belong at the TLS proxy. Downloads and the print page already send `nosniff`. | Extend checklist §7 #4: the proxy adds HSTS, `nosniff`, `X-Frame-Options: DENY` (or CSP `frame-ancestors 'none'`) and `Referrer-Policy: no-referrer`. |
| §8.3 #7: new hire into one's own department | An HR member who heads a department can hire straight into it. | No existing employee's data is reached; moving existing staff under oneself is blocked (H-26). | The creation is audited; later moves go through the H-26 / G-07 checks. |

### 9.4 Specs after the owner's decisions on the review (PHASE_10_PLAN §6b: pins + "Owner decisions on the auditor's review")

| Decision | Spec (`tests/Security/…`) | Tagged | Today |
|---|---|---|---|
| M-1: flags only from visible data; generic 422 for hidden records | `Platform/M1HiddenRecordTest.php` | 1 (flags identical for two subordinates, one with a hidden warning case) + 1 guard (a refusal caused by a hidden sick leave never names it: already generic) | (1) fails on the old code (no `abilities`); it **passes on the working tree, where F3 is being built**: kept tagged until reviewed |
| M-6: the decider sees the salary on the open case only, audited; salary figures refused in notes | `Employees/F6M6DeciderSalaryTest.php` | 3 (the Deputy sees `current_salary` on the case while it awaits them, and the view is audited; notes with the figure in 7 formats (digits, `,` `.` space and `٬` separators, Arabic-Indic digits, decimals) → 422 on `notes` / `note`; a pending V19 termination shows the salary on the decider's list row) + 2 guards (absent before and after, and for non-deciders; ordinary notes accepted) | fail: no key; notes accepted (200) |
| M-9: CEO / Deputy feed without company-wide corrections | `Workflow/F2F4F5…` (`F2 M-9`) | 1 | feed 404 |
| G-19: complaint access log, append-only table, encrypted reason | `Complaints/G19DelegationLoggedTest.php` (**rewritten**) | 3 + 1 guard | no access-log row; UPDATE and DELETE allowed; reason in clear |
| H-33 edge: all targets off → applies at once | `Workflow/H33…` (edge guard) | 0 + 1 guard | passes |
| G-26 edge: escalate up, never the submitter, submission not refused | `Workflow/G26PB14…` (**G-26 adjusted**) | (unchanged count) | fails: the submitter decides |
| New hire into one's own department = H-26 rule | `Organization/NewHireIntoOwnDepartmentTest.php` | 1 + 1 guard | 201 for the heading HR member |
| G-36: `IR-YYYY-NNNN` in the API and on the handover print | `Store/G36ItemRequestNumberTest.php` | 2 | no `number`; print without it |

**Pins taken into the specs:**
- **Flags:** flags are on list rows for the five families without a show route, and never depend on the body (the harness's valid bodies only prove that `true` is reachable). A no-op that answers 200 has its flag `true`.
- **Salary sort/filter:** `sort=salary|-salary` and `salary_min` / `salary_max` → 422 for non-viewers.
- **Feed and F4:** feed types are the request-history names; F4 for a plain employee → 403.
- **Exports:** the job re-checks permission at run time (`error_code: forbidden`, no file); audit filters are `[hidden]` for the system admin; the M-14 reading stands; the list key → endpoint map is as in M-15.

**Still ambiguous (for the lead):**
- **M-6:** termination requests have no show route, so "on the case only" is spec'd as the decider's **list row** for that pending request. The salary figure detector is the employee's actual current salary in the 7 formats above; other ways of writing it ("1.5M", spelled out) are not detected.
- **M-1:** the only refusal of a hidden record found in today's code (leave overlap) is already generic. Further hidden-record refusals that come with F3 (warnings, terminations) are covered by the flag-equality test only.

### 9.5 Ready-made reports (§6d, owner APPROVED)

**File:** `Exports/ReportsTest.php`, 8 tagged tests (all reports × 7 account types). Each fails on the committed tree because the exports routes are missing (404).

| Test | What it checks |
|---|---|
| Who may run each report | Allowed viewers get 202, everyone else 403, for 8 reports × 7 viewers. |
| Attendance and lateness rows | Names in the file equal the names the `attendance/monthly` list returns, for the head and for HR; the lateness report lists only late employees. |
| Leave balances | For a head: no restricted type and no outside names. |
| Contracts ending | No salary header or value, even for HR. |
| Headcount | The sum of the counts equals the head's `employees` list (N, or 2N with a totals row); no outside department. |
| Requests | The sum of the counts equals the head's feed rows; the CEO and Deputy count only their own (0 here). |
| Evaluation completion | Deputy only, no grade or distribution columns. |
| All reports | No restricted type, leave reason or salary reaches a non-HR viewer. |

**Note:** while it was being written, the working-tree migration `2026_11_22_110000_complaint_delegations_append_only` broke `migrate:fresh` for every test with "trigger complaint_delegations_no_truncate already exists". The spec was confirmed against an export of the committed `HEAD`, so this is a worker issue to fix.

### 9.6 `proposed_salary` on renewal recommendations (owner decision, 2026-11-22)

**File:** `Employees/F6M6DeciderSalaryTest.php`, which gains 3 tagged tests (6 cases).

| Test | What it checks |
|---|---|
| Who sees it | HR sets `proposed_salary` on `recommend`; HR and the waiting decider see it on the case; it is absent from the renewals list for everyone, including HR and the Deputy, for the CEO and the manager on the case, and for the decider after the decision. |
| Audit log | `[hidden]` for the system admin; visible to HR. |
| Validation | Negative, non-numeric, 3-decimal and too-large amounts → 422. |

**Today:** fails because the key is not stored, there is no audit value, and invalid amounts are accepted (200).

**M-6 audit, tightened:** the decider's view must write an audit row with action `salary_viewed` that does not contain the salary value.

### 9.7 Re-verification: slave4 (F6, M-6, `proposed_salary`, new hire), 2026-11-22

| Item | Verdict | Evidence |
|---|---|---|
| F6 salary (`Employees/F6SalaryTest`, 10 tests) | **ACCEPTED** | All pass. Bypass attempts: `search` matches names and the employee number only, never the salary; `sort` accepts only `salary` / `-salary`, and salary sort and filter answer 422 without `employees.view_financial`. |
| M-6 and `proposed_salary` (`Employees/F6M6DeciderSalaryTest`, 17 tests) | **ACCEPTED** | All pass. `CaseSalary::current()` reads only the contract in force today. Each reveal writes `salary_viewed` with no value. New probes `Employees/F6Round1BypassTest.php`, both untagged guards that pass: (a) no notification or queued job carries the proposed or current salary; (b) slave4's extension to `termination_reason` (and the approve / reject note) is pinned. |
| New hire into one's own department (`Organization/NewHireIntoOwnDepartmentTest`) | **ACCEPTED** | Passes, including the subtree case. Upper-case ids are canonicalized centrally (G-47). |

**Info for the owner (the M-6 detector question):** the detector catches the 7 specified formats plus the Arabic decimal separator `٫`, but not a figure split by a zero-width space, a hyphen (`1-500-000`) or words ("1500 thousand"). That is deliberate evasion by HR, outside the 7 decided formats; the owner may extend the detector.

**Tags removed:** all tests in the three files.

### 9.8 M-1 and the H-01 party approver (raised by slave4 during F3)

**Problem:** a seat holder who is a **party** to an open complaint of the account's employee may not approve that employee's no-email reset (H-01). Today the approve flag is false and the endpoint answers 403. For an ordinary account, being a party is the only reason a seat holder can't approve, so the refusal itself tells the accused that this employee has an open complaint against them.

**Today:** the request is already absent from the party's list.

**Auditor's proposal (needs owner confirmation):** treat the request as invisible to the party seat holder, like any record they may not see:
- no list row;
- no notice;
- `approve` and `reject` answer **404**;
- the other seat decides.

**Spec:** `Identity/M1PartyApproverTest.php`, 1 tagged test. It fails today because approve answers 403. The earlier H-01 (1) test now accepts 403 or 404 for this step.

**F3 contract consequence:** a 404 record has no flags, so the flag ⇔ endpoint rule holds. Elsewhere, M-1 ("a flag computed as if the hidden record didn't exist, then a generic 422") would break the rule "flag true ⇔ 2xx". Where possible, hidden-record cases should be handled as invisibility (404), not as a true flag followed by a 422.

**M-5 note:** the CEO can't `GET` an ordinary user account but can `PUT users/{id}/roles` on it. The lead has asked the owner whether the CEO should be able to view accounts.

### 9.9 CEO and Deputy read-only account view (owner decision on M-5)

**Spec:** `Identity/CeoDeputyAccountViewTest.php`, 2 tagged tests plus 2 guards.

| Test | What it checks |
|---|---|
| (1) Exactly the accounts they may act on | The **CEO** sees every other account: Deputy, HR, system admin and ordinary accounts, because the CEO grants roles on them. The **Deputy** sees only the CEO, HR and system-admin accounts. Everything else answers **404**, including their own account. |
| (2) Only four fields | `data` keys ⊆ {`id`, `login` / `email`, `roles`, `is_active`, `last_login_at`, `abilities`}: no employee record, name, sessions or tokens. |
| Guard: list rows | If they can list, their rows follow the same set and fields. Listing is optional, and today both get 403. |
| Guard: HR and system admin | Their existing user views are unchanged. |

**Today:** fails because they get 403 instead of 200 (or 404).

**Assumption:** "may act on" uses V6 / V7 / H-09 / H-20 as built. For the CEO, an ordinary account counts because the CEO can grant it hr, system_admin or storekeeper.

### 9.10 Owner decisions applied to the specs (2026-11-22, later)

| Decision | Spec change |
|---|---|
| **Party approver = invisible (APPROVED).** General rule: wherever a refusal would reveal a hidden record, the record is invisible (404); a generic 422 only where invisibility isn't possible. | `Identity/M1PartyApproverTest` stands as written. **Decision 2 (both seats parties → 422 "contact management directly") is SUPERSEDED.** `Identity/H01ResetSafeguardsTest` now expects 202 pending, 404 for both party seats, and the HR requester's row showing `pending` with no reason. A new edge test covers the other seat being vacant. Both are tagged. The G-44 party-approver test now expects 404 (re-tagged). The H-01 (1) tests accept 403 or 404 at that step and defer to the M-1 spec. |
| CEO / Deputy account view | Reading confirmed; no change (§9.9). |
| Exports (slave1's conflicts) | (a) `ExportListParityTest`: the system admin gets **403** on all 13 list keys, aligned with the catalog test. (b) `ExportQueueAndAuditTest`: "no row value" is checked on `export.*` audit rows only. (c) `ExportScopeAndComplaintsTest`: **the auditor's call: a filter the list doesn't have → 422** (exports refuse unknown filter keys, so nothing is silently dropped). The in-scope check now uses `status=approved`. |
| Reports (approved columns) | `ReportsTest`: attendance names must come from the viewer's own `GET employees`; the employee number is present. |
| G-32 (list = show) | `Letters/G32…`: a new test requires the CEO's warning list to equal the set the CEO may open, in any status. It already passes on the working tree (slave4). |

### 9.11 Re-verification round 2 (slave2 and slave4 items, 2026-11-22)

**New spec (owner decision):** `Workflow/ExecPendingApprovalsViewTest.php`, 1 tagged test plus 2 guards. The CEO and the Deputy list only the pending devices and past overrides that they may approve, with the decision's fields, and can approve them. Everything else stays 403/404/405 (guard); their own requests never appear in that queue (guard). **Today:** fails because the device list answers 403.

| Item | Verdict | Evidence / bypass test (`tests/Security/…`) |
|---|---|---|
| F4 (slave2) | **ACCEPTED** (scope) | The range is capped at 93 days, mixed or partial forms are refused, `employee_id` only narrows, and `department_id` can't reach another tree (probes pass). **Owner/lead question:** the head's **own row** appears in the range view (`Workflow/F4AttendanceRangeBypassProbeTest` "own row": fails, kept tagged). The plan says "never its own row in team views, as today", but today's single-date view also includes it. |
| A3 (slave2) | **ACCEPTED** | The signature covers path and query; `by` and the active state are re-checked; `no-store` and `nosniff`. **New Low finding (L-A3):** a signed link minted before an admin password reset (`must_change_password`) still opens for its 5 minutes, which `account.usable` would refuse. Probe `Store/A3PrintFileBypassProbeTest` (tagged). It likely applies to every signed file route. |
| G-36 (slave2) | **ACCEPTED** | The number is assigned in the submit transaction with a locked counter; a client-sent number is ignored; on-behalf submissions use the same counter (probes pass). |
| G-27 (slave2) | **ACCEPTED** | `isOwn` compares canonically; there is no update route. |
| H-33 (slave2) | **REJECTED** | `Workflow/H33OverrideMasksStartProbeTest` ×4 (all fail): "started" is computed from a schedule that already includes the override being edited or an earlier one, so (1) a PATCH of today's late-start override and (2) a second override for today both apply at once; (3) removing a started target applies at once; (4) deleting today's started override takes effect at once. The last one also concerns H-32 and needs an owner decision: should deleting a past or today override need a second person? |
| P-A02 / P-B16 (slave2) | **ACCEPTED** for the HTTP cancel | System paths leave no trace: termination cancelling future HR-recorded leave, and a holiday refund (`Leave/PA02OtherCancelPathsProbeTest` ×2, tagged). **Owner/lead choice** (Info: system-driven; the termination is audited elsewhere). |
| G-26 / P-B14 (slave2) | **ACCEPTED** | The submitter is always excluded, delegates too; the step escalates to the Deputy after HR and the CEO (probes pass). **Info, needs a decision:** with no other HR member, no CEO and no Deputy, the HR step is stranded on a role only the submitter holds (`Workflow/G26SubmitterBypassProbeTest` "stranded", tagged). Nobody approves their own request, but the request never completes. |
| G-31 (slave4) | **REJECTED** (Low) | `Letters/G31PreFixAdoptedTypeProbeTest`: a database seeded before the fix keeps `warning` and `contract_letter` visible to managers. Re-seeding skips coded types, and the flags are locked. **Fix:** a data migration, or the seeder re-asserting the flags. No production data exists yet. |
| G-35 (slave4) | **ACCEPTED** | Only password paths start a family; legacy rows without a start are refused past 90 days (probe passes). |
| G-23, G-32, P-A04, CEO/Deputy account view (slave4) | **ACCEPTED** | Specs and probes pass; the reset path refuses passwords over 72 bytes (probe). |
| G-24 (slave4) | **REJECTED** | `Identity/G24EmailCaseCollisionProbeTest` ×2: email uniqueness is case-sensitive, so `CEO@…` (POST /employees) or a case variant of HR's email (POST /users) creates two accounts that answer the same login. |
| Info §8.3 #7, renewal ids (slave4) | **ACCEPTED** | Residual: the system admin can still link a case to its employee through the contract rows' `ends_on` (Contract audit rows show `employee_id` and dates in clear). Recorded as an accepted Info residual; the system admin already sees contract rows. |
| M-1 party approver (slave4) | **REJECTED** (Low) | `Identity/M1StaleNoticeAfterFilingProbeTest`: a seat holder who becomes a party **after** the request keeps the earlier in-app notice (`subject_id` = the request id), while the request vanishes from their list, which reveals that a complaint exists. **Safe behaviour:** the notice is withdrawn when the holder becomes a party (or carries no request id). |
| Decision 2 (slave4) | **ACCEPTED** | Pending with no reason; the HR row looks the same as any pending request. |

**Tags:** removed from 34 tests of the accepted items. Kept on the originals of the rejected ones (H-33, G-31, G-24, M-1) and on every failing probe.

### 9.12 Round-2 follow-ups (owner and lead decisions, 2026-11-22)

| Decision | Spec change / verdict |
|---|---|
| **G-38:** the ROOT department (`parent_id` null) is exempt; G-38 applies to every other department whose subtree contains HR | `Complaints/G38…`: the HR department now sits under a non-root parent (ADM ⊂ CO). New guard: accusing the root stays normal. Passes. |
| **Deleting** an override that covers a past date, or today after a target's workday started, needs a second person; deleting a future-only override stays immediate | `Workflow/H32…`: 2 new tagged tests (202 pending; the override keeps applying until another person approves; the requester's approve → 403) and 1 guard (a future-only delete is immediate). **Fails today:** 204. |
| **M-9:** a CEO or Deputy who heads a department keeps that subtree in `team` | `Workflow/F2F4F5…` "F2 M-9 … heading a department": passes. |
| **F4:** the head's own row is **included** | The probe is inverted into a guard; passes. |
| **L-A3:** every signed file route re-checks `account.usable` and refuses a link issued before the last password change or reset | `Store/A3PrintFileBypassProbeTest` "must_change_password" stays as the spec (tagged). |
| **P-A02 system paths:** termination-cancelled future leave and holiday refunds are audited | `Leave/PA02OtherCancelPathsProbeTest` ×2 stay as the spec (tagged). |
| **G-26 stranded step** (the HR submitter is the only one left; no other HR member, no CEO, no Deputy) | **ACCEPTED residual**, consistent with V20 vacancies: the step stays pending and never goes to the submitter. The probe was removed. |
| **M-1 notice:** reset-request notices to seat holders never carry the request id | `Identity/M1StaleNoticeAfterFilingProbeTest` stays as the spec (tagged). |
| **G-24** (migration: unique `lower(email)`) | **Still REJECTED:** a case-variant email now answers **500** (a database unique violation) instead of 422. Validation must refuse it (422 on `email`). `Identity/G24EmailCaseCollisionProbeTest` ×2 stay tagged. |
| **G-31** (migration 160100 re-asserts the flags) | **ACCEPTED:** the probe runs the migration as a deploy would and passes. |
| **G-19 (c)** (slave1's note) | Refused writes are wrapped in savepoints (`DB::transaction`); the spec now passes. |

**Already fixed (guards only):** P-B16 (main finding) and A2.

**A1, the OpenAPI lint test:** not a security control. The auditor leaves it to the lead, as a normal feature test outside `tests/Security`.

### 9.13 Full F3 round and re-verification of slave1's items (2026-11-22)

**F3, all families:** the harness (`Platform/F3AbilitiesContractTest` + `F3AbilitiesHarness.php`, about 2,046 probes: requests, store, letters, renewals/evaluations/communication, identity, complaints) reports 0 contract failures and 0 self-check failures. `F3ComplaintFlagDisclosureTest` passes. **F3 is ACCEPTED** and both files are untagged, except one leak:

- **L1 (new, tagged spec `Identity/M1PeerResetRequestFlagTest`):** another HR member's pending reset request, which HR member B cannot see, still changes B's `abilities.temporary_password`, and the 422 message names it (`lang/*/identity.php:48`). **Owner/lead choice:** (a) pending reset requests become visible to every `accounts.manage` holder, or (b) the flag is computed without the hidden request and the 422 message is generic.
- Info: the CEO and the Deputy can approve devices and overrides while the list answers 403. This is covered by the tagged `Workflow/ExecPendingApprovalsViewTest`. Some `*Abilities` resources run N+1 queries (performance only).
- One run of the harness failed for a moment with a 500 (`EnsureSignedRequesterUsable::LINK_MINUTE` undefined), because a worker was editing the L-A3 middleware at the time. On rerun it passes.

**slave1's items: verdicts**

| Item | Verdict |
|---|---|
| Exports framework + every export spec (catalog/sysadmin, download, formula injection, limits, list parity ×147, notifications, queue/audit, scope/complaints) | **ACCEPTED**, untagged. The in-scope test compares both names. The refusal case uses `not_a_list_filter`. |
| 8 reports (`ReportsTest`) | **ACCEPTED**, untagged. Bypass `ReportBypassOutsideScopeTest` (department_id / employee_id outside the subtree; keys a report does not take → 422) passes, untagged. |
| G-38 (root exempt; a root that is itself `is_admin_hr` still forces very_confidential) | **ACCEPTED**, untagged. |
| P-B02 | **ACCEPTED**, untagged. |
| P-C01 (10 filings/h, 30 messages-or-attachments/h → 429) | **ACCEPTED**, untagged. Bypass `PC01BypassSharedBudgetTest` (shared 30/h budget, IP change, handler's own budget) passes, untagged. |
| G-19 (access-log rows, append-only incl. the replaced `no_new_owner` INSERT trigger, encrypted reason) | **ACCEPTED**, untagged. The reason does not decrypt with APP_KEY (guard untagged). |

**New findings from the bypass review (tagged, failing):**

| Test | Finding | Safe form |
|---|---|---|
| `Exports/ExportBypassScopeNarrowedAtDownloadTest` (A) | The download re-check only asks whether page 1 of the list answers 200. When the head's subtree shrank and the stored `department_id` is now outside it, the list answers 200 with 0 rows, but the file with the old rows is still served. (Scenario B, with no filter, already refuses or drops the rows. That guard is untagged.) | 403 when the stored filters no longer give the requester those rows. |
| `Exports/ExportBypassRateLimitRaceTest` | Q5(c) race: `tooManyAttempts()` runs before the slow probe, and `hit()` runs only after the insert. In the deterministic simulation, 8 requests that overlap the probe are all accepted. The per-user guard across lists passes and is untagged. | Reserve the slot atomically (hit or lock) before the probe. |
| `Exports/ExportBypassAuditAndLinkTest` (audit) | `export.requested` has `row_count = null`, and the count never reaches `audit_logs` (plan §6 item 1). | An `export.*` audit row carries `row_count == exports.row_count`. |
| `Exports/ExportBypassAuditAndLinkTest` (L-A3) | An export link minted before the requester's password change still opens the file. This is part of the open L-A3 fix (lead round-2 decision 5). | 403 |
| `Complaints/G19BypassRevocationRowsTest` ×3 | A raw INSERT can write a revocation row with another revoker, with a delegator, delegate or dates that differ from the grant, or one that revokes a revocation. This is **hardening; the lead decides** whether the database must enforce it (the app path is correct). | A database trigger or constraint refuses it. |

The probe `ExportBypassInjectionVariantsTest` (leading whitespace, NBSP, LF, full-width `＝`/`＋`, `@`; PDF with HTML/mPDF tags and bidi) passes and is untagged. Values with leading whitespace may come out trimmed or `'`-prefixed. That is safe.

**Info / decisions for the owner or lead:** several roots are all exempt under G-38 (is a second root expected?). An export stays `running` after a worker crash, which blocks the user (self-DoS; a timeout sweep is suggested). The catalog has no rate limit. The contracts-ending report forwards extra non-salary columns. `uniform_ratings` naming. `report_requests` with scope=team means the CEO and the Deputy do not see their own requests.

**slave4's round-2 fixes: verdicts** (diff reviewed; bypass probes in `Identity/Slave4RoundTwoBypassTest` ×4 pass, untagged)

| Item | Verdict |
|---|---|
| G-24 (trim+lower mutators, `EmailNotTaken` across users and employees incl. deleted, lower-casing in forgot/reset, unique lower(email)) | **ACCEPTED** (was REJECTED in §9.12). Case-variant emails now get 422. Bypasses tried: padded upper-case email on PATCH /employees (G-41 pending path), and a soft-deleted employee's email on POST → 422. Stored value is trimmed and lower-cased. Forgot-password in another case reaches the account. `EmailChange::confirm` re-checks with lower(). `G24*` untagged. |
| G-31 | **ACCEPTED** (§9.12), untagged. |
| M-1 notice (seat-holder reset notices carry no subject or id; the requester's own keep it) | **ACCEPTED**, `M1StaleNoticeAfterFilingProbeTest` untagged. |
| L1 (`temporary_password` ignores other members' pending requests; the requester gets `reset_request_pending`, anyone else the generic `action_not_possible_now`) | **ACCEPTED**, option (b). `M1PeerResetRequestFlagTest` untagged. |
| L-A3 half 2 (`password_changed_at` stamped by the User saving hook on every dirty `password`; middleware refuses links issued = expires − LINK_MINUTES at or before it) | Tests pass: `Store/A3PrintFileBypassProbeTest` 3/3, the export-link L-A3 test, and the forgot/reset bypass with an after-reset guard. Reviewed: every password write goes through Eloquent (change, reset, temporary, approved reset, account creation), every signed route carries the check, and every link builder uses `LINK_MINUTES`. **The L-A3 tests stay tagged until slave3 reports** (the middleware was still being edited during this round). |

**Tagged tests that pass but are not re-verified yet (other workers' items; they stay tagged until reviewed):** `Identity/M1PartyApproverTest`, `Platform/M1HiddenRecordTest`, `Platform/G21…` ×2, `Platform/G30…`, `Platform/Info83…`, `Platform/PA05PA06…` ×3, `Workflow/F2F4F5…` ×10 (M-9: slave3), `Workflow/H33TodayOverrideAfterWorkStartTest` ×4, and L-A3 (`Store/A3PrintFileBypassProbeTest`, the export-link test).

**Tagged and failing (open):** H-32 delete ×2, H-33 probes ×4, P-A02 ×2, ExecPendingApprovalsView ×1, the export download re-check, the Q5c race, the audit row_count, and G-19 DB hardening ×3.

### 9.14 Answers to §9.13's questions, and re-verification of slave1's fixes and slave3's items (2026-11-22)

| Item | Verdict |
|---|---|
| G-19 database hardening (lead: migration 2026_11_22_180000, BEFORE INSERT trigger) | **ACCEPTED.** `G19BypassRevocationRowsTest` ×3 passes, untagged. |
| G-38 several roots (owner: exempt ONLY when exactly one top-level department exists) | **New spec (tagged, failing):** `G38…` "with SEVERAL top-level departments, the root that contains HR forces very confidential" (today: confidential). The world now hangs every other root under CO. Single-root guard: accusing the company is not forced very confidential (the ordinary "complainant's own department" rule may still make it confidential). Guard: a second root without HR stays normal. |
| Stuck `running` exports (lead: `exports:expire` → failed/`timeout` after 30 min) | Spec `Exports/ExportStuckRunningTimeoutTest` (31 min → failed/timeout; 10 min stays running) and a bypass (a late job still building when the sweep runs cannot flip the export back to done; its file is not kept): both **pass, ACCEPTED**, untagged. |
| Catalog rate limit | Accepted as is (read-only, normal API throttle). |
| `report_contracts_ending` trimmed | **ACCEPTED.** New test: every header is an approved concept (employee identity columns, department, employment type, end date, renewal status). Passes. Info: the `renewal_status` header is not translated. |
| `report_requests` for a CEO or Deputy who heads a department (M-9) | New test: the CEO who heads GM counts that subtree, equal to the team feed. Passes. |
| slave1: export download re-check by stored ids | **ACCEPTED.** `ExportBypassScopeNarrowedAtDownloadTest` passes. New bypass `ExportBypassFieldVisibilityAtDownloadTest` (the same rows, but HR-only fields lost after HR is revoked) passes: the file is refused or carries no HR-only field. |
| slave1: rate-limit slot reserved atomically | **ACCEPTED.** `ExportBypassRateLimitRaceTest` passes. |
| slave1: `export.completed` audit row with row_count | **ACCEPTED.** The spec's message argument was fixed (Pest's `toContain` is variadic) and it passes. |
| slave3: L-A3 complete (HMAC password stamp `pw` signed into every link, `hash_equals`, missing stamp refused; the strictly-before `password_changed_at` check; `LINK_MINUTES`) | **ACCEPTED.** Reviewed: all 8 signed routes carry the middleware, and all 7 link builders (8 routes) sign the stamp. `Store/A3PrintFileBypassProbeTest`, the export link test and the forgot/reset probe pass. Untagged. |
| slave3: M-9 (CEO and Deputy skip only the view_all branch) | **ACCEPTED.** `Workflow/F2F4F5…` passes 11/11 and the F4 probes 7/7. Untagged. |
| slave3: F2 feed, F5 contracts, G-21, G-30 internal host, P-A05/P-A06, Info83 | **ACCEPTED**, untagged. G-30 residual (info, lead decides): the check is syntactic, so a public DNS name that resolves to an internal address (for example `127.0.0.1.nip.io`) passes. The push body is encrypted and POST-only, so the impact is low. |

**Later the same day:**
- `Identity/M1PartyApproverTest` (slave4: `PasswordResetApproval::hiddenFromParty` in maySee, mayDecide, the list and notifications; reviewed) and `Platform/M1HiddenRecordTest` (part of the accepted F3 round): both pass. **ACCEPTED**, untagged.
- G-30 residual: the lead chose a fix, an allowlist of push-service hosts (`hr.push.allowed_endpoint_hosts`; an exact host, or `*.suffix` matched on a label boundary). Spec `Platform/G30PushEndpointAllowlistTest`: a nip.io name, an attacker host, prefix, look-alike and userinfo tricks → 422; FCM, Mozilla and Apple accepted. It passes (slave3 had already built it). **ACCEPTED**, untagged.
- `H33TodayOverrideAfterWorkStartTest` ×4: slave2, still in rework.
- G-38 with several roots (slave1: the exemption applies only to a root when it is the only top-level department, by a count of `parent_id IS NULL`): the spec and guards pass (`tests/Security/Complaints` 62/62). **ACCEPTED**, untagged. Note: every root row counts, inactive ones included (departments have no soft deletes), which is the safer direction.

**Still tagged:**
- Failing: H-32 delete ×2, H-33 probes ×4, P-A02 ×2, ExecPendingApprovalsView ×1.
- Passing, not yet re-verified (slave2 still in rework): `Workflow/H33TodayOverrideAfterWorkStartTest` ×4.

### 9.15 Re-verification of slave2's round 3 (H-32/H-33 rework, P-A02 system paths, executive approval view), 2026-11-22

| Item | Verdict |
|---|---|
| H-33 rework (`OverrideWorkdayStart` judges "started" on the BASE schedule; targets = new ∪ removed; editing today's override counts) | **ACCEPTED.** `H33OverrideMasksStartProbeTest` 4/4 and `H33TodayOverrideAfterWorkStartTest` 7/7 pass, untagged. |
| H-32 delete (past, or today after start → 202 `deletion_pending`, keeps applying, another person approves; PATCH/DELETE while pending → 422) | **ACCEPTED.** `H32PastOverrideAnyTargetTest` 7/7 passes, untagged. Bypass probe (PATCH or a second DELETE while pending → 422; the requester cannot approve; the override keeps applying) passes. |
| P-A02 system paths (termination and holiday refunds audited) | **ACCEPTED.** `PA02OtherCancelPathsProbeTest` 2/2 passes, untagged. |
| Executive approval queue (CEO/Deputy: pending and approvable only; never their own; create/edit 403) | **ACCEPTED.** `ExecPendingApprovalsViewTest` 3/3 passes, untagged. |

**New finding (tagged, `Workflow/H32DeletePendingBypassTest` ×2): an edit removes past coverage at once.** `SaveScheduleOverride` writes the new values onto the row and marks the WHOLE override `pending` (line 115-116). An applied past override therefore stops applying the moment one HR member PATCHes it, for example by moving `starts_on` to the future or by swapping the department target. That is the effect the H-32 delete rule now forbids ("keeps applying until a second person approves"), reached through PATCH instead of DELETE. The 202 answer is correct, but the past dates lose their override with no second person. If the edit is then rejected, the old values are already gone.
**Safe form:** the applied version keeps applying until the edit is approved. Store the proposed changes separately (as `deletion_pending` does), and apply them only on approval. **Owner/lead:** confirm that edits follow the delete rule.

**Fixed later the same day (slave2, migration 2026_11_22_200000):** an edit of an APPLIED override that touches worked hours is stored in `pending_changes`. The row and its targets keep applying, the answer is 202 `changes_pending`, and another approver copies the change in. **ACCEPTED**, untagged; `H32DeletePendingBypassTest` passes 5/5. New guards: the change applies only on another person's approval, a DELETE while changes are pending gets 422, and a proposal replaced by a second HR member cannot be approved by that member. No spec pins the absence of `meta.offline_period` on quarantined punches (the A1 additive change is fine).

**Group-1 security-spec count: 0.**

**New spec (owner decision, lead contract): reject and withdraw for the three pending kinds of override.** `Workflow/OverrideRejectWithdrawTest`, 17 tests, tagged and failing today (the endpoints and abilities do not exist yet).
- POST `schedule-overrides/{id}/reject {note}`: an approver per mayApprove (another HR member, or the CEO through the queue); the note is required (422 without it).
- POST `schedule-overrides/{id}/withdraw`: the requester of that pending part only.
- Effects:
  - a pending create is DELETED, with an audit row as the trace (404 afterwards);
  - a pending edit has only its proposal cleared; the applied version keeps applying;
  - a pending deletion is cancelled; the override stays.
- Bypasses: the requester cannot reject their own (403); an approver or the CEO cannot withdraw someone else's (403); nothing pending → 422 for both.
- `abilities.reject` / `abilities.withdraw` follow the same rules. The item leaves the CEO's queue.
- Both actions are audited, and the system admin never reads the note text.

**Built (slave2, `DiscardPendingScheduleOverride`):** 17/17 pass. **ACCEPTED**, untagged. Code reviewed:
- a row lock;
- reject uses `mayApprove`, withdraw only the requester (and active);
- a pending create is deleted, with an audit `Deleted` row (meta: operation, kind, note, requester);
- for an edit or a deletion, only the pending fields are cleared (audit `Updated`).

**New finding, Low (tagged, `OverrideRejectWithdrawTest` "ordering"):** the action answers 422 `override_not_pending` BEFORE the rights check. Someone with no right in any state therefore learns which override has a pending part: 422 means nothing is pending, 403 means something is. Example: a plain employee who sees the applied override's id in their own schedule can tell whether HR has asked to delete or edit it. Today the answers are [422, 422, 403, 403] where [403, 403, 403, 403] is expected.
**Safe form:** a viewer who could act in no state (no `schedules.manage`, not the CEO or Deputy, not a requester of the row) gets 403 first. The 422 stays for those who can see pending state anyway. `approve` already answers 403 first.

**Fixed (slave2):** `mayEverAct()` runs under the row lock before the pending check. It passes for an active user with `schedules.manage`, the CEO or Deputy, or one of the row's requesters. Everyone else gets 403 in every state; outsiders now get [403, 403, 403, 403]. **ACCEPTED**, untagged (18/18). Accepted residual: a former requester who lost the HR role can still tell pending from not pending on the row they created.

**Phase 10 end state: the `security-spec` group is EMPTY (0 tagged tests in `tests/Security`).**

## 10. Phase 11 group 2 (2026-11-22): dashboard, custody clearance, employment type

The specs were written from `docs/PHASE_11_PLAN.md` §0, §2, §3 and §4, the owner's decisions (Q-C1, Q-CL2, Q-CL3, Q-D1, Q-E1) and the lead's pins D1–D6, C1–C9 and E1. No worker code was read for them. Before writing, the matrix review raised the gaps answered by those pins (widget keys and kinds, link and total rules, union of roles, cache invalidation scope, the C1 fallback, the Q-CL2 type list, the custody actor rule, certificate history, rehire, filter lists).

| File | Tests | What it pins | Today |
|---|---|---|---|
| `Dashboard/DashboardCountersTest` | 8 (tagged) | the widget keys per account type (union for several); every `count` == `meta.total` of its page-paginated `link` as the viewer (never the feed or a request history); headcount groups add up and the attendance rate is a percentage; no restricted leave type or reason for a head, the CEO or the Deputy (widgets and linked lists); no salary for anyone; the CEO's complaint counter == its list and ignores complaints naming the CEO; the Deputy's monthly counts link to `complaints/stats/monthly` (numbers only); the system admin gets 200 and no widget; the heading CEO's team widgets stay in its subtree (M-9) | fails: 404 |
| `Dashboard/DashboardCacheTest` | 6 (tagged) | per-user cache (two heads, same second); immediate clearing on a role change, a direct permission change, a permission edit on a ROLE (every holder), a manager change (old and new head) and a re-parent into a head's subtree | fails: 404 |
| `Clearance/ClearanceSpecTest` | 12 (tagged) | opened at termination with a pending custody item; Q-CL2 (pending leave and item requests cancelled → done items; fault reports stay open, no item); HR only (others 403 or 404); protected termination → only after the CEO's approval; C1 (the CEO acts only when no other active HR member exists); certificate 422 while anything is pending, custody items only through the custody flows, archived as `clearance_certificate`; the concurrent-reopen invariant (never "complete" with a pending item); C3 (write-off by the holder → 403, by another HR member → `written_off`); Q-CL3 (a late custody record or a manual item → `reopened`; the new certificate's `supersedes_id`; the old document stays); no complaint data in items or notifications, the subject never notified, no custody detail; audit of add and resolve, the note hidden from the system admin; abilities | fails: the endpoints and table are missing; Q-CL2 item requests are not cancelled |
| `Employees/EmploymentTypeFilterScopeTest` | 3 tagged + 1 guard | the filter never widens a head's list and is actually applied; an invalid value → 422 on every list; the export and the headcount report with the filter stay in scope. Guard: HR's `employees?employment_type=trainee` returns exactly the trainees (passes already) | fails: attendance lists ignore the filter and the report refuses it |

**Tagged: 29.**

**Lead updates after the first draft (applied):**
- Grouped widgets carry entries `{key, value, link}`, and each entry == `meta.total` of its own link (new test).
- `my_pending_requests` and `decisions_waiting` are grouped. `decisions_waiting` links to `approvals/inbox`, `termination-requests` and `password-reset-requests`.
- `my_leave_balance` and `my_attendance_today` are `value` widgets with NO link (new test).
- `DashboardCountersTest` is now **10 tagged**.

**New list spec (lead item 4):** `Workflow/OverdueApprovalsListTest`, **5 tagged**. The contract is the auditor's proposal, waiting for the lead to confirm the path: GET `approvals/pending?overdue=1`, page-paginated; overdue = the pending step's `escalate_at` is in the past.
- A head sees its subtree only, never its own request.
- HR sees all except its own.
- Without `overdue` the list also shows steps that are not yet due.
- No restricted type or reason for a manager.
- No team and no `requests.view_all` → 403.
- Fails today: 404. The setup (API leave submissions, deadlines set on `approval_instance_steps`) works.

**Tagged total now: 36** (Dashboard 10 + 6, Clearance 12, Employment type 3, Overdue list 5).

### 10.1 HANDOVER (auditor, 2026-11-22: Phase 11 continues with a fresh auditor)

**State:** everything through Phase 2 and Phase 10 is closed. Phase 10 ended with an EMPTY `security-spec` group (§9.15). Phase 11 group 2 is specced. Every tagged test fails for the right reason: the feature is missing (404, missing table, a filter not applied); the setup steps were checked separately and pass. Nothing is half-written.

**Specced and tagged (36):**
- `tests/Security/Dashboard/DashboardCountersTest.php` (10): widgets, counters == linked list totals, grouped entries, link-less value widgets, D6 restricted types, no salary, CEO and Deputy complaint counters, the system admin, M-9.
- `tests/Security/Dashboard/DashboardCacheTest.php` (6): per-user cache and immediate invalidation (role, direct permission, a role permission edit, manager change, re-parent).
- `tests/Security/Clearance/ClearanceSpecTest.php` (12): see the table above.
- `tests/Security/Employees/EmploymentTypeFilterScopeTest.php` (3 tagged + 1 untagged guard).
- `tests/Security/Workflow/OverdueApprovalsListTest.php` (5).

**Open / not started:**
- (a) The lead must confirm the overdue-list path and the "overdue = `escalate_at` < now" rule. If it changes, adjust only `ovdList` / `ovdDeadline`.
- (b) After that list is built, add a dashboard assertion that `team_overdue_requests` / `overdue_requests` link to it. Not written yet.
- (c) The new narrowing filters (`attendance/department` status, `approvals/inbox` approver kind, `contract-renewals` status) are for normal tests (lead), not security specs.
- (d) Possible contract-name drift in `ClearanceSpecTest`: `subject_id` on items, the `manual` kind with a `title` column, `certificates[].supersedes_id`, `employee_documents.deleted_at`. If the builder's names differ, adjust the spec, not the rule.
- (e) Clearance export: plan step 10 (no spec yet).
- (f) The group-3 modules (onboarding, recruitment, training, correspondence) are not reviewed.

**Verification method:**
1. The auditor keeps a sha256 snapshot of every `tests/Security/*.php`. The current copy is `/tmp/claude-1000/-home-moh-Projects/e9f59253-7700-4084-8bf2-2bbcfe588945/scratchpad/security-snapshot.sha`. It is temporary; a new auditor should create its own with `find tests/Security -name '*.php' | sort | xargs sha256sum > <snapshot>`.
2. Before untagging anything, run `sha256sum -c <snapshot> | grep -v ': OK$'`, and list new files not in the snapshot. Any difference not made by the auditor is a worker edit, which must be reviewed (workers must not edit `tests/Security`, CLAUDE.md A.15).
3. Refresh the snapshot after every auditor edit.
4. A test leaves the group only after: its spec passes, a review of the fix's diff, and bypass probes. Probes that pass become untagged guards; failing probes stay tagged as new findings.

**Conventions relied on:**
- Tests run SERIALLY: `TEST_TOKEN=w1 DB_DATABASE=hr_test_w1 php artisan test <path>`. TEST_TOKEN gives a separate fake disk; without it, signed-file tests flake. The DB is `hr_test_w1` only, and never `migrate:fresh` elsewhere.
- Every test file starts with `expect(DB::connection()->getDatabaseName())->toStartWith('hr_test')`.
- On PostgreSQL, a write that is expected to be refused is wrapped in a savepoint (`DB::transaction(fn …)` or `DB::beginTransaction()/rollBack()`). Otherwise the outer test transaction is aborted.
- Hidden records answer 404 ("as unknown", M-1 rule): a refusal never reveals that a hidden record or hidden state exists. Rights are checked before state checks (see the override reject/withdraw ordering finding, §9.15).
- Shared fixtures:
  - `Tests\Feature\Complaints\Core\Support\CoreWorld`;
  - `tests/Security/Exports/ExportsSupport.php`: `expWorld`, `expViewer`, `expApi`, `expRun`, `expDownload`, `expSensitiveNeedles`, `expSentNotifications`;
  - the w3 helpers (`tests/Feature/Calendar/w3_helpers.php`, `Custody/CustodyFixtures.php`);
  - the Leave helpers (`lvType`, `lvRequest`).
- The Export rate limit is 5 per 10 minutes: travel 11 minutes between export runs in one test.
- One CEO seat: remove the role from the CEO before giving it to another user.
- Probe and debug files live only in the scratchpad and are never committed. Reports go to `main` via SendMessage.

### 10.2 Takeover check (auditor 2, 2026-11-22)

**Read in full** before any test run: this file (§4, §6.3, the residuals, §7, §8, §9.x, §10, §10.1), CLAUDE.md A.14/A.15, `docs/PHASE_11_PLAN.md` §0, §2–§4 and `docs/PHASE_10_PLAN.md` §6b–§6d.

**Snapshot:** the predecessor's snapshot matched every `tests/Security/*.php` (137 files) and listed no new file, so no worker had edited `tests/Security`. The new auditor's own snapshot is `/tmp/claude-1000/-home-moh-Projects/e9f59253-7700-4084-8bf2-2bbcfe588945/scratchpad/auditor2-snapshot.sha`. It is refreshed after every auditor edit.

**The 36 tagged tests on a clean export of `HEAD` (`e406a0e`) + the live `tests/Security`:** all 36 fail because the feature is missing. Dashboard and Clearance: 404, or the `clearances` table is missing. Q-CL2: the pending item request is not cancelled. Employment type: the attendance filter is ignored, an invalid value answers 200, and the report refuses the filter key (422). Overdue list: 404. No failure comes from the setup.

**The live working tree (workers building, not reported):** 17 of the 36 pass already: Dashboard cache ×6, Dashboard counters ×8 and employment type ×3. These are not verdicts; the tags stay until the worker reports and the auditor reviews. The 19 that fail: overdue list ×5 (404), Clearance ×12 (404), and 2 Dashboard counters. Those 2 are the head's missing `team_overdue_requests` and the CEO's headcount adding up to 19 when its employee list has 11.

**Lead pin confirmed:** the overdue list is `GET approvals/pending?overdue=1`, with overdue = `escalate_at` < now. The spec is unchanged.

**New spec (handover item (b)):** `Dashboard/DashboardOverdueLinkTest.php`, 2 tagged tests.
- The head's `team_overdue_requests` and HR's `overdue_requests` are `count` widgets linking to `approvals/pending` with `overdue=1`, and their value equals that list's `meta.total` as the viewer.
- The head's counter is exactly 1: its subtree's overdue request only. Its own overdue request, an OPS request and a step not yet due are not counted.
- HR's counter is exactly 3: every overdue request of others; the step not yet due is not counted.
- **Fails today:** 404 on `HEAD`; on the live tree the widgets are missing. The setup (API leave submissions, deadlines) passes.

**Tagged total: 38.**

### 10.3 Audit tiers for Phase 11 (owner, CLAUDE.md A.20, 2026-11-22)

| Tier | Modules | What the auditor does |
|---|---|---|
| **FULL** | Custody clearance, Dashboard, Recruitment, Correspondence, exports of the new lists | Matrix review, specs first, re-verification of the fix's diff, and a bypass round (failing probes become tagged findings) |
| **LIGHT** | Employment-type filters, Onboarding, Training | Matrix review and specs for the module's own rules only, relying on the permanent sweeps (A.19). A bypass round runs only if the review flags a risk. |

**Group-2 review (owner, later instruction):** the review is FULL for **clearance only**. The dashboard and the filters (employment type, the dashboard's narrowing filters, the overdue list) are reviewed LIGHT: the spec passes and the diff is checked, with no bypass round unless something looks wrong. slave2 finishes group 2 alone; slave3's sweeps are stopped.

**Parked (owner):** the abilities-coverage check, which would require every Resource with `abilities` to be a family in the F3 harness. No draft was written and the harness is unchanged. Two notes for when it resumes:
- `ClearanceResource` already exposes abilities and has no harness family yet.
- The pinned clearance keys `add_item`, `issue_certificate` and `resolve` differ from the §6b derived names (`items`, `certificate`). The harness would need an explicit-key option.

**Parked with them (CLAUDE.md A.19, until right before Phase 11 group 3):** the permanent sweeps. These are route × account type with no 5xx, upper-case ids, typed OpenAPI request bodies, and the signed-route check. The auditor reviews them when slave3 reports.

### 10.4 Group-2 LIGHT review: dashboard, employment-type filters, overdue list, helper filters (2026-11-22)

**Method:** the snapshot showed no worker edit in `tests/Security`. Every spec was run on `hr_test_w1`: 27/27 pass. The diffs were then reviewed. Under the owner's rule there was no bypass round, because nothing in the review looked wrong.

| Item (worker) | Verdict | Evidence |
|---|---|---|
| Dashboard (slave1) | **ACCEPTED** | `DashboardCountersTest` 10, `DashboardCacheTest` 6 and `DashboardOverdueLinkTest` 2 pass, untagged. Every count and entry is the `meta.total` of the list's own route run as the viewer (`ListGateway`), so it can't count a hidden row. A list the viewer can't open leaves the widget out. The value widgets (own annual balance, own day status, attendance rate) read the viewer's own lists and carry no leave type. The system admin (no employee record) gets `[]`. |
| Dashboard cache (Q-D1) | **ACCEPTED** | No listeners are used. The key is `dashboard:{user}:{locale}:{fingerprint}`, and the fingerprint hashes the active flag, roles, effective permissions (direct and through roles), employee id, department, status, headed top departments and the headed subtree. A change of rights makes a new key, so it is never served stale. That is equivalent to "cleared immediately". **Accepted residual (Q-D1):** visibility changes that aren't rights changes (a delegation granted or revoked, a new complaint) show up within 60 s, counts only. |
| Overdue list `GET approvals/pending` (slave2) | **ACCEPTED** | `OverdueApprovalsListTest` 5/5 pass, untagged. `authorize()` (`requests.view_all` or a managed subtree; inactive → false) runs before validation. Scope comes first: view_all sees all, a head the requester's department in its managed subtree, and the requester is never the viewer. Then `overdue=1` narrows (`escalate_at` not null and < now). Rows carry the request type and id, the requester and the step, with no leave type or reason. A CEO who heads the root sees the whole company here, consistent with the M-9 decision (a heading executive keeps its subtree). |
| Employment-type filters (slave2 attendance/leave; slave3 employees/contracts; slave1 reports) | **ACCEPTED** | `EmploymentTypeFilterScopeTest` 3 tagged + 1 guard pass, untagged. `Rule::enum` gives 422 on invalid values. The filter is applied after the scope in `ShowAttendanceDepartmentDay` / `Monthly` (after the department rows), `ListLeaveRequests` and `ListTeamBalances`. Employees and contracts already had it (F5). The reports pass `employment_type` through to the source list, which validates it as the requester. |
| Helper filters (`attendance/department` `status`, `approvals/inbox` `approver_kind`, `contract-renewals` `status`) | **ACCEPTED** | `status` is a `Rule::in` of the day statuses plus `late` and narrows the already-scoped rows; `on_leave` does not separate leave types. `approver_kind` is `person` or `role:<role>` (`Rule::in`) and is applied after the inbox rule. Contract-renewals `status` already existed. |

**Spec gap found and closed (auditor's own test):** the first dashboard test only required the keys of the viewer's LAST account type, so the HR widgets of an HR member who also heads a department were never required. New test `DashboardCountersTest` "D3, union": every key of every account type the viewer holds. It is **tagged and failing** only on `clearances_open`, which comes with the clearance module.

**Info:** a head's `team_on_leave_today` follows `leave-requests`, which also lists the head's own leave and leave it submitted on behalf of someone. The counter equals the list, so this is not a leak; at most a label question for the frontend.

**Tags removed: 26.** Still tagged: Clearance ×12 (under review) and the D3 union test.

### 10.5 Group-2 FULL review: custody clearance (slave4, with the termination listeners of slave2 and slave3), 2026-11-22

**Method:**
1. The snapshot showed no worker edit in `tests/Security`.
2. `ClearanceSpecTest` was run on `hr_test_w1`: 12/12 pass.
3. The module was reviewed: `src/Modules/Clearance/**`, migrations 210000/210100/210200, the permission and settings changes, and the recordDone contract.
4. Bypass probes in `Clearance/ClearanceBypassTest.php` (new).

**Verdict: ACCEPTED** (12 tests untagged), with one new Low finding below.

| Area | What the code does (reviewed) |
|---|---|
| Access (C1, H-04) | `clearance.manage` is new, SENSITIVE and HR-only. `ClearanceAccess`: an active holder acts on every clearance except its own (`employee_id`). The CEO or the Deputy acts only when no OTHER active holder exists. The list query is scoped first. 403 for anyone with no access, 404 for a hidden clearance such as one's own (M-1). Every write's FormRequest `authorize()` runs before validation. |
| Items | Every write locks the clearance row. A resolve re-reads the item by (id, clearance_id), so an item of another clearance gets 404 (probe). The flow-closed kinds (custody_record, custody_follower, evaluation_as_evaluator) answer 422 to a manual resolve. Resolve accepts only `done` / `not_applicable`. Q-CL2 `recordDone` is idempotent per subject and a no-op without a termination. |
| Certificate | Under the row lock, it re-checks "nothing pending" before and after rendering the PDF. A complete clearance gets 422. `supersedes_id` is unique. The PDF escapes every value (`e()`). It is archived as the `clearance_certificate` system type, `visible_to_manager=false`. The migration re-asserts the flags when it adopts an existing type by name (the G-31 lesson). |
| Reopen (Q-CL3) | A late personal custody (`custodyOpened`) or a manual item on a complete clearance → `reopened`. The old certificate row stays. |
| Notifications and reminders | Sent to the actors (`ClearanceAccess::actors`): other holders, else the CEO or Deputy, never the subject. They carry the employee's name only, with no custody detail. `clearance:remind` is idempotent through `last_reminded_at` under a row lock. The setting `clearance_reminder_working_days` is 1–30 and editable with `settings.manage` or `clearance.manage`; that is harmless, since only the reminder interval changes. |
| Audit | The models are not Auditable. Add, resolve and issue are written explicitly. Probes: the system admin reads neither an item's `title` nor its `note`, and no row shows the `clearance_certificate` type id (P-B11 parity); HR still reads them (guard). |
| No delete | No DELETE route. Triggers block DELETE and TRUNCATE on the clearance tables. |

**Bypass probes** (`Clearance/ClearanceBypassTest.php`): 5 pass, untagged. They cover V11 title and note, P-B11 type id, G-31 (HR cannot flip the type visible to managers), the certificate never in the department head's document list, and an item of another clearance → 404.

**New finding L-CL1 (Low, tagged, failing): the archived certificate can be deleted.** Another HR member (`documents.manage`) calls `DELETE documents/{certificate document}` and gets **204**: the archived certificate is soft-deleted from the employee file. That conflicts with the plan's "nothing is ever deleted" and Q-CL3's "the certificate stays in the file as history". It is restorable (`POST documents/{id}/restore`) and the delete is audited, which keeps it Low. It probably applies to every system-generated document (archived warnings and thank-you letters) as well.
- **Safe form:** documents of a coded system type (`document_types.code` not null) cannot be deleted through the API (403/422).
- **Owner/lead:** confirm whether the rule covers every coded type or only the clearance certificate.

**Dashboard follow-up:** slave1 added `clearances_open` (grouped: `clearances?status=open` and `?status=reopened`, each as the viewer). The D3 union test passes and is untagged.

**Tagged now: 1** (L-CL1).

**L-CL1 scope (lead, 2026-11-22):** EVERY document of a coded system type cannot be deleted through the API, for everyone including HR: 422 `documents.system_type_locked`. Today the coded types are thank_you_letter, warning, contract_letter and clearance_certificate, plus any future coded type. Restore stays as is.
- New spec `ClearanceBypassTest` "L-CL1 scope": for every coded type in `document_types`, a document deleted by either HR member → 422 and `deleted_at` stays null. Tagged.
- New guard: an ordinary (uncoded) document is still deletable by HR. It passes.
- **State while slave4 builds:** 3 of the 4 coded types already answer 422, and the original certificate probe passes. The clearance-certificate case answers **500**, because `lang/en/documents.php` line 8 fails to parse (a worker edit in progress). Re-verification waits for slave4's report.

**Tagged now: 2** (L-CL1 certificate probe, L-CL1 scope).

**L-CL1 re-verified (slave4): ACCEPTED.**
- `DeleteEmployeeDocument` refuses any document whose type has a code: 422 `documents.system_type_locked`, for everyone, and the document stays. That is the single API delete path. Both lang files parse.
- Both L-CL1 tests pass and are untagged.
- New bypass guard (untagged, passes): HR cannot strip, blank or rename a coded type's `code`, or deactivate the type, to unlock its documents. After `PATCH document-types` the code is unchanged and the DELETE still gets 422.
- `tests/Security/Clearance`: 21/21 pass.

**Phase 11 group 2 end state: the `security-spec` group is EMPTY (0 tagged tests in `tests/Security`).** No worker edit was found in `tests/Security` at any review.

**Snapshot note:** the lead ran Pint on `Clearance/ClearanceBypassTest.php` as part of the gate. The changes were style only: an unused import removed and fully-qualified class names turned into imports. Only that file differed from the auditor's snapshot. Pint `--test` now passes on the auditor's files, and the file passes 9/9. The snapshot is refreshed. From now on the auditor runs Pint on its own files before handing over.

## 11. Frontend triage items (owner-approved `docs/FRONTEND_REQUESTS_TRIAGE.md`, 2026-11-23)

**Tier (CLAUDE.md A.20): FULL for all ten security-relevant rows.**

| Row | Why it is FULL |
|---|---|
| B2-2 / B3-4 | personal data, the directory of people |
| B3-2 | medical leave masking |
| W-2 | an aggregate of personal and financial tabs |
| W-3 | files |
| W-4 | personal data, next to the account email |
| B2-4 | two-person flow, salary (M-6) |
| B4-1 | the attendance-integrity review |
| W-10 | salary |
| B1-3, B1-4 | complaint data |

The specs live in `tests/Security/Frontend/`. They were written from the triage answers and the lead's pins, with no worker code read.

| Row | File | Tagged | Fails today because |
|---|---|---|---|
| B2-2 / B3-4 | `B2EmployeeOptionsTest` | 5 | no route |
| B3-2 | `B3MaskedLeaveTypeShapeTest` | 1 (+1 guard) | `requests/feed` masks without `unit`; `leave-calendar` gives `leave_type: null`. The leave list and detail are already correct. The inbox and decisions carry no leave_type, so they are shape-checked only. |
| W-2 | `W2EmployeeOverviewTest` | 3 | no route |
| W-3 / W-4 | `W3W4SelfServiceTest` | 6 | no routes |
| B2-4 | `B2TerminationRequestShowTest` | 3 | no show route |
| B4-1 | `B4QuarantineBodiesTest` | 0 (3 guards) | nothing: void already requires a reason, the reason is audited and hidden from the system admin, and release ignores extra fields. What remains is typed OpenAPI bodies (R-1). |
| W-10 | `W10EmployeeWithContractTest` | 3 | the contract block is ignored |
| B1-3 | `B1AccessLogFiltersTest` | 3 | `from`, `to` and `action` are ignored |
| B1-4 | `B1AccessLogSummaryTest` | 3 | no route |

**What each spec pins:**
- **B2-2 / B3-4:** rows are exactly {id, employee_number, name}, active employees only. A delegate may be any active employee, so the audience is HR, the CEO, the Deputy and every head, who all get every active employee. `team=1` narrows a head to its subtree. A plain employee, the storekeeper and the system admin get 403. Search by email, phone or national id finds nothing. Throttled: 120 calls in a minute reach a 429.
- **B3-2:** every `leave_type` is an object; a masked one is exactly {id:null, code:null, name:"Leave", unit}.
- **W-2:** each of the 11 pinned parts (profile, contracts, documents, leave_balances, custody, schedule, job_history, evaluations, warnings, thank_you_letters, request_history) equals the `data` of its own endpoint for the same viewer, and is present exactly when that endpoint answers 200. An unknown part fails; a complaint part never appears (F8). For an employee the viewer can't open, the overview answers the same status as GET employees/{id}. No salary for a head, the CEO or the Deputy.
- **W-3:** own photo only (an employee_id in the body is ignored, HR included); audited; jpg/png content-checked with a size limit.
- **W-4:** phone and address only. Email and every other field never change, and no email change is started. Audited; the system admin never reads the values. An account without an employee record gets 403/404/422.
- **B2-4:** the show equals the actor's list row, abilities included; 404 otherwise. Hidden and unknown ids answer the same 404. M-6: the salary goes to the decider only, audited.
- **B1-3:** each filter is checked by equivalence with the unfiltered Deputy list. `from`/`to` keep exactly the in-range dates. `action` keeps exactly the rows whose DISPLAYED action matches, so a real masked action (escalated, level_raised, …) never isolates entries: no rows, or 422. A user filter is ignored or gets 422 (V23). The Deputy's party complaint never appears; others get 403.
- **B1-4:** the rows are exactly {complaint_ref, entry_count, last_access_at}; the key names are an ASSUMPTION for the lead to pin. Their references equal the list's. Each count is the list's `meta.total` for that reference, and each time is its newest `occurred_at`. No ids, numbers, levels, channels or persons. Deputy only (others 403).
- **W-10:** 422 under `contract.*` and no half-created employee. Rights are checked by equivalence with `POST employees/{id}/contracts`: the combined call succeeds exactly when that call would.

**Spec bug fixed (reported by slave4):** a positive `toContain(x, 'message')` treats the message as a second needle and can never pass. All such calls in the auditor-2 files now use `in_array` / `str_contains` with `toBeTrue` / `toBeFalse`.

**B2-4 re-verified (slave1): ACCEPTED.** `B2TerminationRequestShowTest` 3/3 pass, untagged. Reviewed:
- The route takes a plain uuid with no model binding, and `ShowTerminationRequest` runs `TerminationRequestAccess::mayList` first, so a viewer with no list gets 404.
- The query is `ListTerminationRequests::visibleTo`, the list's own query moved unchanged, then `whereKey`.
- The resource is the same as the list's, so abilities and the M-6 reveal through `CaseSalary` are unchanged.
- Probe (passes): an upper-cased id gives 200 to the decider and 404 to an employee.

**Round 2 of the frontend items (2026-11-23):**

| Item (worker) | Verdict | Evidence |
|---|---|---|
| F2 spec aligned (auditor) | – | `Workflow/F2F4F5…` "F2: a restricted leave type is masked" now expects the B3-2 shape `{id: null, code: null, name: "Leave", unit}` (`unit` = the type's own unit). That is the owner's one-shape rule; the assertion is otherwise unchanged. |
| B3-2 (slave2) | **ACCEPTED** for the leave resource, feed and calendar; **new finding** for the request history | `LeaveType::shapeFor(bool $visible)` is the one shape. It is used by `LeaveRequestResource`, `LeaveCalendar` and `ListRequestsFeed` with the same visibility decision as before (`typeVisibleTo`, E8). The original B3-2 test and the H-17 specs pass; that test is untagged. **Finding B3-2b (tagged, failing):** `employees/{id}/request-history` gives `leave_type: null` on leave rows and a plain string on memo rows, not the one shape. The masking holds (the title says "Leave"), so this is a contract gap, not a leak. Spec: `B3MaskedLeaveTypeShapeTest` "request history". Other hand-built `leave_type` outputs were reviewed: quote (the requester's own chosen type), `BalanceResource` (restricted rows are omitted for heads, so H-17 holds), entitlement overrides (HR only), the export report (masked through the list). Info: `unit` stays visible on a masked type (owner's shape). |
| B4-1 (slave2) | **ACCEPTED** | `AuthorizesQuarantineReview` is the old `authorize()` moved without change (G-46 device setter, H-16 own punch through `OwnRecordGuard`). Release and void each have their own FormRequest. The 3 guards pass. **Contract note for the lead:** release still REQUIRES a `reason` (`required`), while the triage answer says "release takes none". That is stricter and audited, so it is safe, but the frontend contract should match one or the other. |
| W-10 (slave3) | **ACCEPTED** | 3/3 pass, untagged. `authorize()` = may create an employee AND, when the block is sent, `OwnRecordGuard::mayActOn(…, contracts.manage)` (403 before validation). `CreateEmployee` runs the employee, history, account and `CreateContract` in one transaction, re-checks `mayActOn` on the saved employee, and re-keys `ContractRules` errors to `contract.*`. New bypass probe (untagged, passes): a block that passes validation but fails inside `CreateContract` (fixed-term without an end date) → 422 `contract.*`, and the rollback leaves no employee, no account, no notification, no mail and no queued job. |
| B1-3 (slave1) | **ACCEPTED** | 3/3 pass, untagged. The filters run on the list's own visible set: party complaints are excluded as before, and delegation entries are kept. `from`/`to` are inclusive days on `occurred_at`. `action` matches the DISPLAYED action: real actions for handled complaints and delegation entries, the oversight category for masked ones (`handledBy`, the same rule as `ResolveAccessLogMasking`). An unknown value → 422. There is no user filter (V23). |
| B1-4 (slave1) | **ACCEPTED** | 3/3 pass, untagged. Spec correction (lead agreed): G-19 delegation entries have `complaint_ref` null and are not complaints, so they have no summary row; the test drops null from the list's references. Reviewed: deputy_ceo only; it groups the list's own visible set per `complaint_id`; rows are exactly {complaint_ref, entry_count, last_access_at}. **Info:** ties on `last_access_at` are broken by `complaint_id` (a UUIDv7), so two references with the same last-access instant come out in filing order. V16 says a reference reveals no order. The effect is negligible; a tiebreak on the reference itself would remove it. |

**Tagged now: 15:** B2-2 ×5, W-2 ×3, W-3/W-4 ×6, B3-2b ×1. These wait for their builders.

**Lead decisions after round 2:**
- **Release reason:** release KEEPS its required `reason`, and the triage answer is corrected. The B4-1 guard now pins it: a release without a reason → 422.
- **Assignments:** B3-2b → slave3; the B1-4 tiebreak (by `complaint_ref`) → slave1.
- **Remaining:** slave4's B2-2, W-2 and W-3/W-4.

**Round 3 of the frontend items (2026-11-23):**

| Item (worker) | Verdict | Evidence |
|---|---|---|
| B2-2 / B3-4 picker (slave4) | **ACCEPTED** | 5/5 pass, untagged. `EmployeeOptionsRequest::authorize()` = active AND (`employees.view_all` OR heads a department); others 403, before validation. `ListEmployeeOptions`: active only; `search` uses ilike on the two names and the number only, with `%`, `_` and `\` escaped; `team=1` = the managed subtree. The rows select only id, number and the names. `throttle:60,1`. |
| W-2 overview (slave4) | **ACCEPTED** | 3/3 pass, untagged. `EmployeeOverview` fetches each of the 11 pinned parts by an internal GET to its own endpoint through the HTTP kernel, with the same headers and the same user resolver, so every part runs that endpoint's full middleware, policy and masking. A non-200 part is absent. A non-200 profile answer is returned as-is. The employee id spliced into the URIs is the route-bound model's key (canonical uuid), never raw input. No complaint part. Info: one overview makes 11 internal requests (performance only). |
| W-3 me/photo, W-4 me/profile (slave4) | **ACCEPTED** | 6/6 pass, untagged. `UpdateMyProfileRequest` keeps phone (≤32) and address (≤2000) only (`array_intersect_key` on the validated data), so other keys are ignored. The Employee model audits the change and the values are hidden from the system admin. No employee record → 404. `MyPhotoRequest` writes to the caller's own record only. **Tightening (slave4, no spec request):** both photo endpoints now also require real image dimensions (`dimensions:min_width=1,min_height=1`), because a disguised text file passed `mimes`. Confirmed by the W-3 disguised-file case. |
| B3-2b request history (slave3) | **ACCEPTED** | 3/3 pass, untagged. `leave_type` on leave, hourly-leave and leave-memo rows comes from `LeaveType::shapeFor` with the existing H-17 `maskedFor` decision; rows with no leave type stay null. The H-17 specs still pass. |
| B1-4 tiebreak (slave1, light) | **ACCEPTED** | The rows are sorted in PHP by last access (ms), descending, then the opaque reference; `complaint_id` no longer orders anything. `page` is validated. B1 specs 6/6. |
| RN-1 spec (auditor) | – | `Employees/RN1HrCaseSalaryTest.php`, 4 tagged. Lead pin: HR has `current_salary` on the case EXACTLY when it has `proposed_salary`, asserted as an equivalence over awaiting-recommendation, awaiting-decision and decided. It must appear at least once, and every reveal is audited without the value. A preparer without view_financial gets none. Never in the list, nor to the manager, the CEO, the system admin or the not-yet-deciding Deputy, and never on one's own case. The system admin's audit view never holds the value. **On the live tree it already passes 4/4 (slave4 is building).** It stays tagged until reviewed. |

**Tagged now: 4** (RN-1).

**RN-1 re-verified (slave4): ACCEPTED.** `RN1HrCaseSalaryTest` 4/4 pass (and `tests/Security/Employees` 37/37), untagged.
- The change is one branch of `RenewalController@show`, the `canPrepare` (preparer) branch. That branch already sets `withProposedSalary()`, and `canPrepare` excludes the case's subject.
- It adds `withSalary(CaseSalary::reveal(…))` only when the viewer also holds `employees.view_financial`. `reveal` writes `salary_viewed` with no value.
- The decider branch (M-6), lists, recommend answers and exports are unchanged.

**End state of the frontend-triage round: the `security-spec` group is EMPTY.** No test anywhere is tagged, and `php artisan test --group=security-spec` finds no tests. Note for the gate: Pest reports "No tests found" with a failing exit status for an empty group, so `composer test:security` may exit non-zero while there is nothing to run.

## 12. OBS-1: every /api request answers JSON (owner item, 2026-11-23)

**Tier: FULL** (platform-wide; an error page could leak stack details when APP_DEBUG is on). Spec: `Platform/OBS1JsonAlwaysTest.php`.

| Test | State |
|---|---|
| (1) every `auth:sanctum` API route, taken from the router, unauthenticated, with no Accept header, `text/html` and `*/*` → 401 JSON `{message}`; never a 5xx, redirect or HTML. Route parameters are filled per each route's constraint, so the auth layer is reached. | **Tagged, failing:** 927 answers (309 routes × 3) are 500, because the guest redirect calls `route('login')`. |
| (2) signed in, no Accept: 403 JSON (a plain employee on GET users), 404 JSON (unknown employee id), 422 JSON `{message, errors}` (POST leave-requests {}, POST employees invalid) | Already passes; an untagged guard. |
| (3) an unknown /api/v1 path → 404 JSON, as a guest (3 Accept variants) and signed in | Already passes; an untagged guard. |

**Tagged now: 1.**

**OBS-1 re-verified (lead fix + slave3 sweeps): ACCEPTED.**
- `bootstrap/app.php`: `redirectGuestsTo` returns null for `api/*` (and `/` elsewhere), so the existing `shouldRenderJsonWhen(api/* || expectsJson)` renders the 401 as JSON.
- `OBS1JsonAlwaysTest` passes 3/3 and is untagged.
- New bypass guard (untagged, passes): a wrong method (405), a guest with `Accept: application/xml` (401) and a throttled call with no Accept (429) all answer JSON.
- slave3's `tests/Feature/Security/AllRoutesRequireAuthTest` adds every authenticated route × 4 Accept variants (none, empty, `*/*`, a browser header) → 401 JSON. The `NoEmployeeListsTest` sweep gained no-Accept variants. These are normal gate tests.

**The `security-spec` group is EMPTY again.**

## 13. Owner items: demo accounts in production, custody "handed over by" (2026-11-23)

**(A) Demo accounts and seeders in production. FULL tier.** Spec `Platform/DemoAccountsProductionCheckTest.php`: 4 tagged + 1 guard (the baseline passes).

| Test | Pins | Fails today because |
|---|---|---|
| (1) | An ACTIVE user with any `@demo.test` email (any case) fails `hr:production-check`, which names the email. A disabled one is ignored. | the check is missing |
| (2) | An ACTIVE user whose password is ANY entry of `ProductionCheckCommand::DEMO_PASSWORDS` fails. That constant is the one list (assumed name, public) and must include at least password1, password, 12345678, 123456789, 123456, qwerty123, admin123, password123. The output never holds the password or its hash; disabled users are ignored. | no constant, no check |
| (3) | Every `database/seeders/Demo*Seeder.php` throws in production and writes nothing. Control: outside production it runs and writes rows, so the throw is proved to be the guard. | DemoDataSeeder runs in production |
| (4) (owner) | The check fails, naming the class, when a Demo*Seeder in `database_path('seeders')` does NOT refuse production; the guarded DemoDataSeeder passes; the check NEVER executes a seeder to find out. The test points the database path at a temporary copy holding an unguarded probe seeder. | the check is missing |

**Setup re-alignment:** `Complaints/H22DedicatedComplaintKeyTest` "baseline passes" now gives its users strong passwords, because the factory default `password1` is a demo password. The assertion is unchanged; 11/11 pass. `tests/Feature/Integration/ProductionCheckTest` creates no users and is unaffected.

**(B) Custody `handover.handed_over_by` / `handed_over_at`. LIGHT tier.** Spec `Custody/CustodyHandedOverByTest.php`, 3 tagged.
- Every viewer who may open the record (holder, manager, HR, keeper) sees `handed_over_by = {id: the keeper's user id, name}` and `handed_over_at`. An outsider gets neither the record nor the keeper.
- Every custody record has a handover line, so the null case is a handover with no recorded user (legacy or factory rows): `handed_over_by` is null, never an error.
- N+1 guard: the employee custody list makes no more queries for 5 records than for 1.
- **Fails today:** the fields don't exist.

**Tagged now: 7.**

**(B) re-verified (slave2): ACCEPTED.** `CustodyHandedOverByTest` 3/3 pass (`tests/Security/Custody` 12/12), untagged.
- `handed_over_by` / `handed_over_at` sit inside the existing `whenLoaded('handoverLine')` block, so the visibility is the record's own.
- `handedOverBy` is eager-loaded in every caller that loads `handoverLine.handover` (show, list, holder list, termination checks); a grep finds none left without it.

**Tagged now: 4** ((A), being built).

**(A) re-verified (slave1 command, lead trait): (1), (2), (3) ACCEPTED; (4) REJECTED (bypass).**
- `ProductionCheckCommand`: `DEMO_ACCOUNTS` checks active users with lower(email) like `%@demo.test`. `DEMO_PASSWORDS` is a public constant (the owner's 8 entries) with `Hash::check` per active user; the output names only the count and the emails. `DEMO_SEEDERS` reads each `Demo*Seeder.php` with `token_get_all` and never loads or runs it; it passes only when the class body uses `Database\Seeders\Concerns\RefusesProduction`.
- The trait overrides `__invoke` and throws in production before `parent::__invoke`. `DemoDataSeeder` uses it.
- Specs (1) to (3) pass and are untagged; the baseline guard passes.
- **Bypass L-DEMO1 (Low, tagged, failing):** `DemoAccountsProductionCheckTest` "DEMO (4) bypass". A `Demo*Seeder` that does `use RefusesProduction;` but declares its own `__invoke` (a class method overrides the trait's) passes the check and runs in production. **Safe form:** the check also fails when the class body declares `__invoke`, or adapts the trait's `__invoke` (`insteadof` / `as`). (Or the guard moves to a place a seeder can't override.) The original (4) stays tagged with it, per the rejected-finding convention.
- **Info:** (a) `app()->isProduction()` is an exact `APP_ENV=production` match, so a server deployed with another env name would neither guard the seeder nor be refused by it (checklist §7 #1 already mandates `production`). (b) `passwordIs` treats a hash of another algorithm as no match (a `RuntimeException` is caught), so a demo password hashed with a different driver would not be detected; there is one driver today.

**Tagged now: 2** ((4), (4) bypass).

**L-DEMO1 re-verified (slave1): REJECTED (one variant left).**
- The `__invoke`-override probe now passes and is untagged.
- New variants probe `DemoAccountsProductionCheckTest` "DEMO (4) bypass variants". These are refused: an upper-case `__INVOKE` declaration, an alias block (`__invoke as protected guarded`), and another trait's `__invoke` via `insteadof`.
- **Still passing the check:** a file holding a helper class that uses the guard trait AND an unguarded `DemoTwoClassSeeder`. The check accepts a guard in ANY class body of the file.
- **Safe form:** the class named after the file (the class `db:seed` loads) must itself use the guard, with no adaptation and no own `__invoke`.
- The variants test and the original (4) stay tagged.

**Tagged now: 2** ((4), (4) bypass variants).

**L-DEMO1 re-verified again (slave1): ACCEPTED.**
- `usesGuardTrait` now judges only `Database\Seeders\<file basename>`; a missing class or another namespace counts as unguarded.
- That class's own body must use the guard, with no own `__invoke` (any case, by-ref), no adaptation block on the guard and no adaptation naming `__invoke`. Helper classes don't count, and class-like bodies are tracked as a stack.
- Every probe passes: the override, upper case, alias, `insteadof` and the two-class file. The guarded DemoDataSeeder still passes the check. The production-check files pass 23/23 here (32/32 across the 5 files per slave1).
- Untagged.

**The `security-spec` group is EMPTY.**

## 14. Store workbook import / export (docs/STORE_IMPORT_PLAN.md, FULL tier, 2026-11-23)

The specs were written first, from the approved plan only. The contract names the plan left open are fixed in ONE place, `tests/Security/StoreImport/StoreImportSupport.php`, and the lead confirmed them. Lead pin: an expired preview gives the uploader 409 `{code: import_expired}`, anyone else 404, and everyone 404 once pruned.

| Group | File (`tests/Security/StoreImport/`) | Tagged | Pins |
|---|---|---|---|
| 1 Access | `StoreImportAccessTest` | 5 | `store.import` is SENSITIVE, held by storekeeper + hr only. Upload: those two get 202, everyone else 403 with nothing stored. Show, choices and confirm by anyone but the uploader → 404, like an unknown id. Candidates are exactly {id, employee_number, name}. The upload is audited (file name, size). |
| 2 File | `StoreImportFileRulesTest` | 4 | `.xlsx` by content (a CSV or plain zip in disguise, or a `.csv` name → 422, nothing kept). Row and size limits come from settings. A formula's cached value is used; a formula without a cached value is a row error; formula text is never stored. Private disk only; the file is deleted after apply; expiry is per the lead's pin, and the sweep `store:imports-prune` deletes the file. |
| 3 Apply | `StoreImportApplyRulesTest` | 8 | D1 (no stock change; details only with update_details, audited; track_serials locked once serials exist). D2 (numbered rows skipped). D5 (serial row → error; consumable → no custody). D6 (oldest first, below zero / future / before opening → error; file date on the handover and custody, the import day and the import id on the movements). All-or-nothing, including re-validation at confirm. |
| 4 Matching | `StoreImportMatchingTest` | 5 | D7: the number wins over the name, and an exact name with spaces collapsed matches. A folded match is a suggestion that is never applied without acceptance. Namesakes need a manual choice. Department custody, and a mismatch warning. A terminated match is a warning, then a clearance item, reopening a completed clearance (§6.1). |
| 5 Disputes | `StoreImportDisputesTest` | 6 | D3: one summary per recipient with only their own custody; the department head gets the department's. Disputes: own lines only, 14 days, one per summary. D4: the importer never decides; another HR member does; the CEO / Deputy only when no HR member may (H-04, own dispute). Reject, uphold close (stock back) and uphold transfer; the employee is notified; all audited. |
| 6 Export | `StoreWorkbookExportTest` | 3 | D8 `store_workbook`: storekeeper and HR only; two sheets with the computed columns and رقم التسليم; every text cell escaped against formula injection; export → re-import changes nothing. |

**All 31 fail today because the feature is missing** (404 routes, no permission, an unknown setting or export list). The setup steps up to the missing feature were checked: workbooks are built with OpenSpout, including cached and uncached formulas, plus stock, serial units, termination and clearance certificates.

**Tagged now: 31.**

**Catalog spec aligned (auditor, at slave4's report):** `Exports/ExportCatalogAndSysadminTest` (7) adds `store_workbook` to the known keys only for viewers holding `store.import`. It pins `store_workbook` ∈ catalog ⇔ the viewer holds `store.import`, so the system admin and everyone else never see it. It passes for every viewer. On the live tree, `StoreWorkbookExportTest` access and escaping already pass; the re-import case waits for the import routes. They stay tagged until reviewed.

**Store import review (S1 slave1, S2 slave2, S3 slave3, S4 slave4): ACCEPTED, with one new finding.**
- **Spec fixes (mine, reported by slave1 and slave2; assertions unchanged):**
  - the size fixture: an Excel cell holds ≤ 32,767 characters; now 60 rows give about 1.4 MB;
  - cached formula values: OpenSpout never writes `<v>` for a FormulaCell, so `siXlsx` now injects it (`t="str"` for text), verified in the XML;
  - the matching test's second department now has its own names.
- **All 31 specs pass on the live tree and are untagged.** The export catalog spec passes.
- **Reviewed:**
  - `StoreImportPolicy`: view, choices and confirm go to the uploader WHILE it holds `store.import`, re-checked on every request; others 404.
  - Upload: `extensions:xlsx` + the size setting + the parser's content checks (`not_xlsx`, `too_large_unpacked` against zip bombs, missing sheets / headers / columns).
  - Choices: `employee_id` exists (not deleted); `department_id` exists and is active.
  - Disputes are decided per `ImportDisputeAccess`.
- **Bypass probes (`StoreImport/StoreImportBypassTest.php`):**
  - (A) store.import revoked between the preview and a synchronous confirm → 403/404, nothing written. PASS.
  - (C) an external XML entity (`file:///etc/passwd`) in the sheet is never resolved. PASS.
  - (D) a terminated employee choice is refused or flagged; an inactive department → 422. PASS.
  - (E) uphold-transfer to the deciding HR member is refused. PASS.
  - (F) a decided dispute is final. PASS.
  - (G) choices or a second confirm on an applied import are refused, with no double apply. PASS.
- **New finding L-SI1 (Low-Med, tagged, failing):** probe (B). A QUEUED apply (> 1,000 rows) runs `ApplyStoreImport` for the uploader without re-checking `store.import` when the job runs. Confirm, then revoke the role before the job runs: 1,001 items, the movements and the stock are still written. This is the M-12 rule for exports.
  - **Safe form:** the job re-checks the uploader (active, holds `store.import`) before applying; otherwise it fails with nothing written and tells the uploader.
  - (The preview job is lower risk: it builds a preview only the uploader sees.)

**Tagged now: 1** (L-SI1), plus the rooms specs below.

**L-SI1 re-verified (slave2 apply, slave1 preview): ACCEPTED.**
- `ApplyStoreImport` (queued) re-checks the uploader under the import lock: active, no `must_change_password`, `store.import`, plus `inventory.manage` for `template=rooms`.
- If that fails: status `failed` / `uploader_forbidden`, nothing written, the file deleted, the uploader notified. `BuildStoreImportPreview` has the same check.
- Probe (B) passes and is untagged; `StoreImportBypassTest` 5/5. The store import group is EMPTY.

## 15. Rooms and room inventory (docs/ROOMS_PLAN.md, FULL tier, 2026-11-23): specs first

The picks live in `tests/Security/Rooms/RoomsSupport.php`, and the lead confirmed them:
- (a) rooms are created and edited by HR; a head changes only the responsible;
- (b) "own department" = the exact managed department, so a parent head gets 404;
- (c) registration is HR only;
- (d) split: HR and the storekeeper;
- (e) the room's responsible signs (password);
- (f) pdf-link / docx-link;
- (h) the export `room_inventory`;
- count lines split by condition: `conditions` [{condition, quantity}], 2–10 entries, summing to `counted_quantity`.

The lead's 8 import decisions override (g); the rooms template is HR only.

| Group | File | Tagged | Pins |
|---|---|---|---|
| 1 Access | `RoomsAccessTest` | 4 | R1 HR creates; a general room is in the HR department with a responsible. R2 the head sets only the responsible, to its own department's employees, for its own rooms. R11 HR / head / responsible / storekeeper see it; everyone else, the parent head included, gets 404 like an unknown id; the list = the openable rooms. |
| 2 Custody | `RoomCustodyTest` | 6 | R4-2 registration (numbered, kind registration, no stock, new item at zero stock, audited); HR only. R4-1 a store handover into a room of the recipient department only. R5 split (same handover line, audited, quantity bounds). R9 room transfer (audited, transfer rights). R8 / R3 HR sets the employee's room; the personal-custody section stays separate; an employee still sees nothing. |
| 3 Counts | `RoomCountTest` | 4 | R7 HR schedules; a department schedule opens one count per room. R6 the responsible signs with the password; differences go to HR; the reviewer is never the counter; the review splits by condition. §5 pdf / docx: the room's viewers only, the form's labels, conditions split, S/N, signature name and date, no-store, 5-minute links. |
| 4 Import / export | `RoomImportExportTest` | 4 | The lead's decisions (1)–(8): HR only, exact active room or needs_choice (never created), responsible mismatch = warning, condition rules and the mixed split, labels required, registration handovers with no stock; export scope and one sheet per room. |

**All 18 fail today because the feature is missing.** Rooms CRUD is partly built on the live tree; registrations, `template=rooms` and counts are not.

**Rooms review (S1 slave3, S2 slave2, S3 slave4, S4 slave1): ACCEPTED.** All 18 specs pass and are untagged; `tests/Security/Rooms` plus StoreImport pass on the live tree.
- **`RoomAccess`:**
  - viewing: `custody.view_all` (HR, storekeeper), the head of the room's EXACT department (`manager_employee_id`, never a parent), or the responsible; when no responsible is set, the department's custody follower;
  - everyone else: 404;
  - the list is scoped first;
  - create / edit: `inventory.manage` (HR);
  - responsible: HR, or the exact head for a non-general room.
- **Signing:** the password is re-checked under a per-user limiter (`room-count-sign:<user>`, 5 per minute; Retry-After).
- **Bypass probes (`Rooms/RoomsBypassTest.php`, untagged guards, all PASS):**
  - (1) a plain IT employee reads no room name or id through `departments/{id}/custody`, `custody/{id}` or `custody`;
  - (2) a replaced responsible loses the room, the signing and the pdf-link at once, and a link it minted before no longer opens;
  - (3) a transfer never leaves custody in a room of another department than its holder;
  - (4) a terminated employee cannot be made responsible;
  - (5) no filter widens the room list;
  - (6) an item name with `</w:t>…` / HTML markup stays literal text in a valid `.docx`;
  - (7) 12 wrong signing passwords hit a 429, and the RIGHT password is refused while throttled (no oracle).
- **Info:** the signing limiter is separate from `change-password`'s, so a stolen session gets two small budgets of guesses. Each needs the account's own open room count, so the impact is low.

## 16. Correspondence (PHASE_11_PLAN §0.5 CO1–CO7, X1, X2, §8, C4; FULL tier, 2026-11-23): specs first

The picks live in `tests/Security/Correspondence/CorrespondenceSupport.php`, and the lead confirmed them. The lead also pinned:
- numbers come from DocumentNumber, by registration year;
- the database refuses DELETE and TRUNCATE;
- confidential audit rows keep no content;
- a concerned person, HR / CEO / Deputy included, gets 404 everywhere;
- assigning a concerned person, or a concern that hits an assignee, is a generic 422;
- status: the first assign → assigned; removing the last assignee → registered; closed is read-only until HR reopens it;
- `in_reply_to` is absent unless the viewer sees the referenced letter;
- the overdue count and notice exclude letters concerning the receiving HR member.

| Group | File | Tagged | Pins |
|---|---|---|---|
| 1 Access | `CorrespondenceAccessTest` | 4 | CO1 `correspondence.manage` sensitive, HR only. CO2 HR / CEO / Deputy / assignees see a letter; everyone else 404, not listed, not found by `q`. C4 a concerned person (HR, Deputy) → 404, not listed or searchable; the assign and concern conflicts → generic 422. Unassigning removes access at once. |
| 2 Workflow | `CorrespondenceWorkflowTest` | 6 | CO3 statuses (assignee in_progress / closed; only HR reopens, audited; closed is read-only; assigned / registered transitions). CO4 assignee rights. Q-CO1 gapless IN / OUT per year and direction, unique in the database, a year restart. No delete (route and database). The system admin sees no subject or summary; confidential audit rows hold no content, even for HR. |
| 3 Replies / notices / files | `CorrespondenceRepliesNoticesFilesTest` | 4 | CO5 `in_reply_to` / `replies` only for those who see both. CO6 generic confidential notices; reminders and overdue notices never reach a concerned person. CO7 types by content, 10 MB, 10 files, a closed letter takes none; signed links re-checked (an unassigned person's link fails; a concerned person gets no link; no-store). |
| 4 Export / dashboard | `CorrespondenceExportDashboardTest` | 3 | X1 the `correspondence` export for HR / CEO / Deputy only, holding only the exporter's visible letters (never one concerning it), formula-escaped. X2 HR's `letters_overdue` equals its list and never counts a letter concerning that member. |

**All 17 fail today because the feature is missing** (no routes).

**Correspondence review (slave3 module, slave2 export and `letters_overdue`): ACCEPTED.** All 17 specs pass and are untagged.
- **Spec fixes (mine, assertions unchanged):** a streamed download is asserted through `assertOk()`; the export reader formats date cells.
- **Reviewed `CorrespondenceAccess`:**
  - viewing: the C4 exclusion first (a concerned person, whatever the role); then `correspondence.manage`, the CEO and the Deputy, or an active assignee;
  - managing: `correspondence.manage` + visible; working (status / comments / attachments): HR or an active assignee;
  - the list scope excludes concerned confidential letters first, then limits non-readers to their active assignments.
- **slave3's picks accepted:** finfo content check; concerns only grow; assignees need an employee record; a closed letter refuses everything but unassign; `letter_date` ≤ today; the reminder and overdue cadence; `concerns` shown to HR only.
- **Bypass probes (`Correspondence/CorrespondenceBypassTest.php`, untagged guards, all PASS):**
  - (1) `in_reply_to_id` naming a letter the HR member can't see answers exactly like an unknown id and never links;
  - (2) `replies` never lists a confidential reply concerning the viewer;
  - (3) a concerned person gets 404 first on PATCH, assign, unassign, status, comments and attachments;
  - (4) an export filtered by `q` never reaches a letter concerning the exporter;
  - (5) a future `letter_date` → 422.

## 17. Recruitment (PHASE_11_PLAN §0.5 R1–R9, §6; FULL tier, 2026-11-23): specs first

The picks live in `tests/Security/Recruitment/RecruitmentSupport.php`, and the lead confirmed them. Lead pin: convert takes the `POST employees` fields CreateEmployee needs, pre-filled from the candidate, and only `{employee_id}` plus the rules are pinned.

| Group | File | Tagged | Pins |
|---|---|---|---|
| 1 Access | `RecruitmentAccessTest` | 4 | `recruitment.manage` sensitive, HR only. R1 the EXACT hiring department's head sees its candidates (a parent head, CEO, Deputy, employee, system admin: 404 like unknown; list / q / filters the same; never another department's). R2 stages (interview included) and department are HR's only. R3 interview notes for HR and that head; general notes HR only. |
| 2 CV / notes / notices | `RecruitmentCvNotesTest` | 4 | R4 a PDF only by content (DOCX, image or disguised file → 422), ≤ 10 MB, HR uploads, private disk; the signed link is bound and re-checked (a head who lost the department can't open it), with attachment, nosniff and no-store. OWNER: candidate audit rows hold who / what / which fields, never values or note text, for anyone (HR included). R9 notices (head: new candidate, interview; HR: notes added) carry no contact data, CV or note text; the parent head gets none. |
| 3 Lifecycle | `RecruitmentLifecycleTest` | 4 | R5 no national id or birth date column. R6 convert: accepted only, HR only, once (a second convert refused; one employee); then read-only; nothing onboarding-related. R8 the rejection reason is required and from the list. R7 the purge after 6 months (not before) keeps only department, job title, source, stage dates and the reason category; the name, contacts, free text, notes and CV file are gone, and no audit row holds the name, phone, email or note text (owner). |

**All 12 fail today because the feature is missing** (no routes).

**Recruitment review (slave4): ACCEPTED.** All 13 specs (incl. the CV-route probe) pass and are untagged.
- **`CandidateAccess`:** HR (active, `recruitment.manage`) sees all; a head sees only the EXACT department it currently manages (live `manager_employee_id`, active employee); everyone else 404; scope first.
- **CV file route:** takes a plain string id, resolved AFTER `signed` + `EnsureSignedRequesterUsable`, so the existence oracle is gone (the probe passes).
- **Audit (owner Q3 b):** rows carry field names and non-personal values only; the purge logs counts only.
- **Convert:** locks the candidate row (a second convert → 409), needs `recruitment.manage` + the create-Employee gate, and answers 201 {employee_id, account}.
- **Minimisation:** the head's views carry no phone, email or rejection note, and the head searches names only.
- **Bypass probes (`Recruitment/RecruitmentBypassTest.php`, untagged guards, all PASS):**
  - (1) the head never finds a candidate by phone or email and never reads them or the rejection note;
  - (2) a head that loses the department loses its candidates at once, and the new head gains them;
  - (3) create cannot set the stage, a conversion or a purge date;
  - (4) after a conversion, no candidate audit row holds the name, phone or email.

**The `security-spec` group is EMPTY** (no tag anywhere in `tests/`).

## 18. Training (PHASE_11_PLAN §0.5 T1–T8; LIGHT tier, 2026-11-23): specs first

`tests/Security/Training/TrainingSpecTest.php`, 4 tagged tests. The picks sent to the lead are in the file header: `trainings` CRUD with `employee_id` for HR only; approve / reject {reason} / withdraw; `certificate-link`; the `training_certificate` document type.

| Test | Pins |
|---|---|
| T1 / T4 | An employee submits only its own. Only HR decides (the employee, head, CEO, Deputy and system admin are refused). An HR member never approves its own; another HR member does; the CEO is refused while one exists; the Deputy decides when none exists. |
| T3 / T8 | A rejection needs a reason, and the employee is notified with it. HR is told of a submission; the head is told nothing. A rejected record is neither edited nor withdrawn; only the owner withdraws. |
| T5 | Show and list: the employee, its head, HR, CEO and Deputy see it; a colleague, OPS worker, parent head and system admin get 404. The head, CEO and Deputy cannot decide; the head cannot submit for its employee. |
| T2 / T7 | A disguised file or 11 MB → 422; hours outside 0.5–500 or an end before the start → 422. Approval archives a `training_certificate` employee document; an outsider gets 404 for the certificate link. |

**All 4 fail today because the feature is missing.** Per the LIGHT tier, the review will be spec + diff, with a bypass round only if something looks wrong.

**Training LIGHT review (slave1): ACCEPTED.** 4/4 pass and are untagged.
- `TrainingAccess`: the scope is HR (`training.manage`) / CEO / Deputy = all; otherwise one's own records plus those of employees of the EXACT department one heads. `visible()` scopes first, else 404. Deciding goes through `OwnRecordGuard::mayActOn(…, training.manage)` (H-04 fallback).
- slave1's picks are accepted: magic-byte check (%PDF-, PNG, JPEG); HR's entries for an employee also start under review; 403 before 409; the approved certificate is copied to `employee_documents` (`training_certificate`); one's own copy is served by a signed route with a plain string id.
- Nothing looked wrong, so there was no bypass round.

**Pinned lists updated (normal gate, X1 / X2):**
- `Exports/ExportCatalogAndSysadminTest` (7): `correspondence` is in the catalog ⇔ the viewer holds `correspondence.manage` or is the CEO / Deputy.
- `Dashboard/DashboardCountersTest`: HR's pinned keys gain `letters_overdue`.
- Both pass (38/38).

**Recruitment probe added (reported by slave1):** `RecruitmentCvNotesTest` "the CV file route checks the signature BEFORE the candidate exists". It is tagged and **fails today**: an unsigned request gives 403 for a real candidate and 404 for an unknown id, an existence oracle caused by model binding before `signed`. slave4 is fixing it.

## Appendix A: full route table (303 routes, `php artisan route:list --json`)

Middleware abbreviations: `auth` = `Illuminate\Auth\Middleware\Authenticate:sanctum`; `usable` = `account.usable` (`EnsureAccountIsUsable`); `ValidateSignature` = `signed`; `ThrottleRequests:n,1` = n per minute; `api`/`web` = groups. Actions drop the `Modules\` and `Http\Controllers\` prefixes.

| # | Method | URI | Action | Middleware |
|---|---|---|---|---|
| 1 | GET | `/` | Closure | web |
| 2 | GET | `_scramble/dev-tools/devtools.js` | Closure | web,RestrictedDocsAccess |
| 3 | GET | `api/v1/administrative-needs` | Requests\AdministrativeNeedController@index | api,auth,usable |
| 4 | POST | `api/v1/administrative-needs` | Requests\AdministrativeNeedController@store | api,auth,usable |
| 5 | GET | `api/v1/administrative-needs/{administrativeNeed}` | Requests\AdministrativeNeedController@show | api,auth,usable |
| 6 | POST | `api/v1/administrative-needs/{administrativeNeed}/withdraw` | Requests\AdministrativeNeedController@withdraw | api,auth,usable |
| 7 | GET | `api/v1/approval-chains` | Workflow\ApprovalChainController@index | api,auth,usable |
| 8 | GET | `api/v1/approval-chains/{approvalChain}` | Workflow\ApprovalChainController@show | api,auth,usable |
| 9 | PATCH | `api/v1/approval-chains/{approvalChain}` | Workflow\ApprovalChainController@update | api,auth,usable |
| 10 | PUT | `api/v1/approval-chains/{approvalChain}/steps` | Workflow\ApprovalChainController@syncSteps | api,auth,usable |
| 11 | POST | `api/v1/approval-steps/{approvalStep}/approve` | Workflow\ApprovalStepController@approve | api,auth,usable |
| 12 | POST | `api/v1/approval-steps/{approvalStep}/reject` | Workflow\ApprovalStepController@reject | api,auth,usable |
| 13 | GET | `api/v1/approvals/decisions` | Workflow\ApprovalDecisionController@index | api,auth,usable |
| 14 | GET | `api/v1/approvals/inbox` | Workflow\ApprovalInboxController@index | api,auth,usable |
| 15 | GET | `api/v1/attachments/{attachment}/download` | Requests\AttachmentController@downloadLink | api,auth,usable |
| 16 | GET | `api/v1/attachments/{attachment}/file` | Requests\AttachmentController@file | api,ValidateSignature |
| 17 | GET | `api/v1/attendance/corrections` | Attendance\FingerprintCorrectionController@index | api,auth,usable |
| 18 | POST | `api/v1/attendance/corrections` | Attendance\FingerprintCorrectionController@store | api,auth,usable |
| 19 | GET | `api/v1/attendance/corrections/{correction}` | Attendance\FingerprintCorrectionController@show | api,auth,usable |
| 20 | POST | `api/v1/attendance/corrections/{correction}/withdraw` | Attendance\FingerprintCorrectionController@withdraw | api,auth,usable |
| 21 | GET | `api/v1/attendance/department` | Attendance\AttendanceController@department | api,auth,usable |
| 22 | GET | `api/v1/attendance/devices` | Attendance\AttendanceDeviceController@index | api,auth,usable |
| 23 | POST | `api/v1/attendance/devices` | Attendance\AttendanceDeviceController@store | api,auth,usable |
| 24 | GET | `api/v1/attendance/devices/{device}` | Attendance\AttendanceDeviceController@show | api,auth,usable |
| 25 | PATCH | `api/v1/attendance/devices/{device}` | Attendance\AttendanceDeviceController@update | api,auth,usable |
| 26 | POST | `api/v1/attendance/imports` | Attendance\AttendanceImportController@store | api,auth,usable |
| 27 | GET | `api/v1/attendance/imports` | Attendance\AttendanceImportController@index | api,auth,usable |
| 28 | GET | `api/v1/attendance/imports/{batch}` | Attendance\AttendanceImportController@show | api,auth,usable |
| 29 | GET | `api/v1/attendance/monthly` | Attendance\AttendanceController@departmentMonthly | api,auth,usable |
| 30 | POST | `api/v1/attendance/punches` | Attendance\AttendancePunchController@store | api,auth,usable |
| 31 | PATCH | `api/v1/attendance/punches/{punch}` | Attendance\AttendancePunchController@update | api,auth,usable |
| 32 | POST | `api/v1/attendance/punches/{punch}/void` | Attendance\AttendancePunchController@void | api,auth,usable |
| 33 | GET | `api/v1/attendance/unmatched-punches` | Attendance\UnmatchedPunchController@index | api,auth,usable |
| 34 | POST | `api/v1/attendance/unmatched-punches/link` | Attendance\UnmatchedPunchController@link | api,auth,usable |
| 35 | GET | `api/v1/audit-logs` | Shared\AuditLogController@index | api,auth,usable |
| 36 | POST | `api/v1/auth/change-password` | Identity\AuthController@changePassword | api,auth |
| 37 | POST | `api/v1/auth/forgot-password` | Identity\PasswordResetController@forgot | api,ThrottleRequests:6,1 |
| 38 | POST | `api/v1/auth/login` | Identity\AuthController@login | api |
| 39 | POST | `api/v1/auth/logout` | Identity\AuthController@logout | api,ThrottleRequests:30,1 |
| 40 | POST | `api/v1/auth/logout-all` | Identity\AuthController@logoutAll | api,auth |
| 41 | GET | `api/v1/auth/me` | Identity\AuthController@me | api,auth |
| 42 | PATCH | `api/v1/auth/me/locale` | Identity\AuthController@updateLocale | api,auth |
| 43 | POST | `api/v1/auth/refresh` | Identity\AuthController@refresh | api,ThrottleRequests:30,1 |
| 44 | POST | `api/v1/auth/reset-password` | Identity\PasswordResetController@reset | api,ThrottleRequests:6,1 |
| 45 | GET | `api/v1/calendar/working-days` | Calendar\WorkingDaysController | api,auth,usable |
| 46 | GET | `api/v1/circulars` | Circulars\CircularController@index | api,auth,usable |
| 47 | POST | `api/v1/circulars` | Circulars\CircularController@store | api,auth,usable |
| 48 | GET | `api/v1/circulars/{circular}` | Circulars\CircularController@show | api,auth,usable |
| 49 | POST | `api/v1/circulars/{circular}/acknowledge` | Circulars\CircularController@acknowledge | api,auth,usable |
| 50 | GET | `api/v1/circulars/{circular}/recipients` | Circulars\CircularController@recipients | api,auth,usable |
| 51 | POST | `api/v1/circulars/{circular}/withdraw` | Circulars\CircularController@withdraw | api,auth,usable |
| 52 | GET | `api/v1/complaint-access-logs` | Complaints\ComplaintAccessLogController@index | api,auth,usable |
| 53 | GET | `api/v1/complaint-attachments/{attachment}/file` | Complaints\ComplaintAttachmentController@file | api,ValidateSignature |
| 54 | GET | `api/v1/complaint-delegations` | Complaints\ComplaintDelegationController@index | api,auth,usable |
| 55 | POST | `api/v1/complaint-delegations` | Complaints\ComplaintDelegationController@store | api,auth,usable |
| 56 | POST | `api/v1/complaint-delegations/{delegation}/revoke` | Complaints\ComplaintDelegationController@revoke | api,auth,usable |
| 57 | GET | `api/v1/complaints` | Complaints\ComplaintController@index | api,auth,usable |
| 58 | POST | `api/v1/complaints` | Complaints\ComplaintController@store | api,auth,usable |
| 59 | GET | `api/v1/complaints/accused-options` | Complaints\AccusedPickerController@index | api,auth,usable |
| 60 | GET | `api/v1/complaints/dashboard` | Complaints\ComplaintStatsController@dashboard | api,auth,usable |
| 61 | POST | `api/v1/complaints/level-preview` | Complaints\ComplaintController@preview | api,auth,usable |
| 62 | GET | `api/v1/complaints/stats/monthly` | Complaints\ComplaintStatsController@monthly | api,auth,usable |
| 63 | GET | `api/v1/complaints/{complaint}` | Complaints\ComplaintController@show | api,auth,usable |
| 64 | GET | `api/v1/complaints/{complaint}/access-log` | Complaints\ComplaintAccessLogController@show | api,auth,usable |
| 65 | POST | `api/v1/complaints/{complaint}/assign` | Complaints\ComplaintController@assign | api,auth,usable |
| 66 | GET | `api/v1/complaints/{complaint}/attachments` | Complaints\ComplaintAttachmentController@index | api,auth,usable |
| 67 | POST | `api/v1/complaints/{complaint}/attachments` | Complaints\ComplaintAttachmentController@store | api,auth,usable |
| 68 | GET | `api/v1/complaints/{complaint}/attachments/{attachment}/download` | Complaints\ComplaintAttachmentController@link | api,auth,usable |
| 69 | POST | `api/v1/complaints/{complaint}/close` | Complaints\ComplaintController@close | api,auth,usable |
| 70 | POST | `api/v1/complaints/{complaint}/disclose` | Complaints\ComplaintController@disclose | api,auth,usable |
| 71 | POST | `api/v1/complaints/{complaint}/forward` | Complaints\ComplaintController@forward | api,auth,usable |
| 72 | GET | `api/v1/complaints/{complaint}/messages` | Complaints\ComplaintMessageController@index | api,auth,usable |
| 73 | POST | `api/v1/complaints/{complaint}/messages` | Complaints\ComplaintMessageController@store | api,auth,usable |
| 74 | POST | `api/v1/complaints/{complaint}/raise` | Complaints\ComplaintController@raise | api,auth,usable |
| 75 | POST | `api/v1/complaints/{complaint}/take` | Complaints\ComplaintController@take | api,auth,usable |
| 76 | GET | `api/v1/contract-renewals` | Contracts\RenewalController@index | api,auth,usable |
| 77 | GET | `api/v1/contract-renewals/{renewal}` | Contracts\RenewalController@show | api,auth,usable |
| 78 | POST | `api/v1/contract-renewals/{renewal}/decide` | Contracts\RenewalController@decide | api,auth,usable |
| 79 | POST | `api/v1/contract-renewals/{renewal}/inform` | Contracts\RenewalController@inform | api,auth,usable |
| 80 | POST | `api/v1/contract-renewals/{renewal}/recommend` | Contracts\RenewalController@recommend | api,auth,usable |
| 81 | PATCH | `api/v1/contracts/{contract}` | Employees\ContractController@update | api,auth,usable |
| 82 | DELETE | `api/v1/contracts/{contract}` | Employees\ContractController@destroy | api,auth,usable |
| 83 | GET | `api/v1/contracts/{contract}/file` | Employees\ContractController@file | api,auth,usable |
| 84 | GET | `api/v1/custody` | Custody\CustodyRecordController@index | api,auth,usable |
| 85 | GET | `api/v1/custody-returns` | Custody\CustodyRecordController@returns | api,auth,usable |
| 86 | POST | `api/v1/custody-returns/{return}/decision` | Custody\CustodyController@decide | api,auth,usable |
| 87 | GET | `api/v1/custody/{custody}` | Custody\CustodyRecordController@show | api,auth,usable |
| 88 | POST | `api/v1/custody/{custody}/return` | Custody\CustodyController@return | api,auth,usable |
| 89 | POST | `api/v1/custody/{custody}/transfer` | Custody\CustodyController@transfer | api,auth,usable |
| 90 | POST | `api/v1/custody/{custody}/write-off` | Custody\CustodyController@writeOff | api,auth,usable |
| 91 | GET | `api/v1/delegations` | Workflow\DelegationController@index | api,auth,usable |
| 92 | POST | `api/v1/delegations` | Workflow\DelegationController@store | api,auth,usable |
| 93 | POST | `api/v1/delegations/{delegation}/revoke` | Workflow\DelegationController@revoke | api,auth,usable |
| 94 | GET | `api/v1/department-reports` | DepartmentReports\DepartmentReportController@index | api,auth,usable |
| 95 | GET | `api/v1/department-reports/{report}` | DepartmentReports\DepartmentReportController@show | api,auth,usable |
| 96 | PATCH | `api/v1/department-reports/{report}` | DepartmentReports\DepartmentReportController@update | api,auth,usable |
| 97 | POST | `api/v1/department-reports/{report}/refresh` | DepartmentReports\DepartmentReportController@refresh | api,auth,usable |
| 98 | POST | `api/v1/department-reports/{report}/submit` | DepartmentReports\DepartmentReportController@submit | api,auth,usable |
| 99 | GET | `api/v1/departments` | Organization\DepartmentController@index | api,auth,usable |
| 100 | POST | `api/v1/departments` | Organization\DepartmentController@store | api,auth,usable |
| 101 | GET | `api/v1/departments/tree` | Organization\DepartmentController@tree | api,auth,usable |
| 102 | GET | `api/v1/departments/{department}` | Organization\DepartmentController@show | api,auth,usable |
| 103 | PATCH | `api/v1/departments/{department}` | Organization\DepartmentController@update | api,auth,usable |
| 104 | POST | `api/v1/departments/{department}/activate` | Organization\DepartmentController@activate | api,auth,usable |
| 105 | GET | `api/v1/departments/{department}/custody` | Custody\CustodyController@department | api,auth,usable |
| 106 | PUT | `api/v1/departments/{department}/custody-follower` | Custody\CustodyController@appointFollower | api,auth,usable |
| 107 | POST | `api/v1/departments/{department}/deactivate` | Organization\DepartmentController@deactivate | api,auth,usable |
| 108 | GET | `api/v1/document-types` | Documents\DocumentTypeController@index | api,auth,usable |
| 109 | POST | `api/v1/document-types` | Documents\DocumentTypeController@store | api,auth,usable |
| 110 | PATCH | `api/v1/document-types/{documentType}` | Documents\DocumentTypeController@update | api,auth,usable |
| 111 | DELETE | `api/v1/documents/{document}` | Documents\EmployeeDocumentController@destroy | api,auth,usable |
| 112 | GET | `api/v1/documents/{document}/download` | Documents\EmployeeDocumentController@downloadLink | api,auth,usable |
| 113 | GET | `api/v1/documents/{document}/file` | Documents\EmployeeDocumentController@file | api,ValidateSignature |
| 114 | POST | `api/v1/documents/{document}/restore` | Documents\EmployeeDocumentController@restore | api,auth,usable |
| 115 | GET | `api/v1/employees` | Employees\EmployeeController@index | api,auth,usable |
| 116 | POST | `api/v1/employees` | Employees\EmployeeController@store | api,auth,usable |
| 117 | GET | `api/v1/employees/{employee}` | Employees\EmployeeController@show | api,auth,usable |
| 118 | PATCH | `api/v1/employees/{employee}` | Employees\EmployeeController@update | api,auth,usable |
| 119 | GET | `api/v1/employees/{employee}/attendance` | Attendance\AttendanceController@days | api,auth,usable |
| 120 | GET | `api/v1/employees/{employee}/attendance/monthly` | Attendance\AttendanceController@monthly | api,auth,usable |
| 121 | GET | `api/v1/employees/{employee}/attendance/punches` | Attendance\AttendanceController@punches | api,auth,usable |
| 122 | GET | `api/v1/employees/{employee}/contracts` | Employees\ContractController@index | api,auth,usable |
| 123 | POST | `api/v1/employees/{employee}/contracts` | Employees\ContractController@store | api,auth,usable |
| 124 | GET | `api/v1/employees/{employee}/custody` | Custody\CustodyController@employee | api,auth,usable |
| 125 | GET | `api/v1/employees/{employee}/documents` | Documents\EmployeeDocumentController@index | api,auth,usable |
| 126 | POST | `api/v1/employees/{employee}/documents` | Documents\EmployeeDocumentController@store | api,auth,usable |
| 127 | GET | `api/v1/employees/{employee}/evaluations/summary` | Performance\PerformanceController@yearSummary | api,auth,usable |
| 128 | GET | `api/v1/employees/{employee}/job-history` | Employees\EmployeeController@jobHistory | api,auth,usable |
| 129 | GET | `api/v1/employees/{employee}/leave-balances` | Leave\BalanceController@index | api,auth,usable |
| 130 | POST | `api/v1/employees/{employee}/leave-balances/adjustments` | Leave\BalanceController@adjust | api,auth,usable |
| 131 | GET | `api/v1/employees/{employee}/leave-balances/history` | Leave\BalanceController@history | api,auth,usable |
| 132 | POST | `api/v1/employees/{employee}/leave-balances/opening` | Leave\BalanceController@opening | api,auth,usable |
| 133 | GET | `api/v1/employees/{employee}/leave-entitlements` | Leave\EntitlementOverrideController@index | api,auth,usable |
| 134 | POST | `api/v1/employees/{employee}/leave-entitlements` | Leave\EntitlementOverrideController@store | api,auth,usable |
| 135 | GET | `api/v1/employees/{employee}/leave-types/available` | Leave\LeaveTypeController@available | api,auth,usable |
| 136 | POST | `api/v1/employees/{employee}/photo` | Employees\EmployeeController@uploadPhoto | api,auth,usable |
| 137 | GET | `api/v1/employees/{employee}/photo` | Employees\EmployeeController@photo | api,auth,usable |
| 138 | GET | `api/v1/employees/{employee}/request-history` | Requests\RequestHistoryController@index | api,auth,usable |
| 139 | GET | `api/v1/employees/{employee}/schedule` | Calendar\EmployeeScheduleController | api,auth,usable |
| 140 | POST | `api/v1/employees/{employee}/terminate` | Employees\EmployeeController@terminate | api,auth,usable |
| 141 | GET | `api/v1/employees/{employee}/termination-checks` | Custody\CustodyController@terminationChecks | api,auth,usable |
| 142 | GET | `api/v1/evaluation-criteria` | Performance\PerformanceController@criteria | api,auth,usable |
| 143 | POST | `api/v1/evaluation-criteria` | Performance\PerformanceController@storeCriterion | api,auth,usable |
| 144 | PATCH | `api/v1/evaluation-criteria/{criterion}` | Performance\PerformanceController@updateCriterion | api,auth,usable |
| 145 | GET | `api/v1/evaluations` | Performance\EvaluationController@index | api,auth,usable |
| 146 | GET | `api/v1/evaluations/{evaluation}` | Performance\EvaluationController@show | api,auth,usable |
| 147 | POST | `api/v1/evaluations/{evaluation}/acknowledge` | Performance\EvaluationController@acknowledge | api,auth,usable |
| 148 | POST | `api/v1/evaluations/{evaluation}/comment` | Performance\EvaluationController@comment | api,auth,usable |
| 149 | POST | `api/v1/evaluations/{evaluation}/exclude` | Performance\EvaluationController@exclude | api,auth,usable |
| 150 | POST | `api/v1/evaluations/{evaluation}/hr-response` | Performance\EvaluationController@respond | api,auth,usable |
| 151 | POST | `api/v1/evaluations/{evaluation}/reassign` | Performance\EvaluationController@reassign | api,auth,usable |
| 152 | POST | `api/v1/evaluations/{evaluation}/reopen` | Performance\EvaluationController@reopen | api,auth,usable |
| 153 | PUT | `api/v1/evaluations/{evaluation}/scores` | Performance\EvaluationController@scores | api,auth,usable |
| 154 | POST | `api/v1/evaluations/{evaluation}/submit` | Performance\EvaluationController@submit | api,auth,usable |
| 155 | GET | `api/v1/fault-reports` | Requests\FaultReportController@index | api,auth,usable |
| 156 | POST | `api/v1/fault-reports` | Requests\FaultReportController@store | api,auth,usable |
| 157 | GET | `api/v1/fault-reports/{faultReport}` | Requests\FaultReportController@show | api,auth,usable |
| 158 | POST | `api/v1/fault-reports/{faultReport}/status` | Requests\FaultReportController@changeStatus | api,auth,usable |
| 159 | GET | `api/v1/files/contracts/{contract}` | Employees\SignedFileController@contract | api,ValidateSignature |
| 160 | GET | `api/v1/files/employee-photos/{employee}` | Employees\SignedFileController@photo | api,ValidateSignature |
| 161 | GET | `api/v1/handovers` | Store\HandoverController@index | api,auth,usable |
| 162 | POST | `api/v1/handovers` | Store\HandoverController@store | api,auth,usable |
| 163 | GET | `api/v1/handovers/{handover}` | Store\HandoverController@show | api,auth,usable |
| 164 | POST | `api/v1/handovers/{handover}/acknowledge` | Store\HandoverController@acknowledge | api,auth,usable |
| 165 | POST | `api/v1/handovers/{handover}/attachments` | Store\HandoverController@attach | api,auth,usable |
| 166 | GET | `api/v1/handovers/{handover}/print` | Store\HandoverController@print | api,auth,usable |
| 167 | GET | `api/v1/holidays` | Calendar\HolidayController@index | api,auth,usable |
| 168 | POST | `api/v1/holidays` | Calendar\HolidayController@store | api,auth,usable |
| 169 | PUT|PATCH | `api/v1/holidays/{holiday}` | Calendar\HolidayController@update | api,auth,usable |
| 170 | DELETE | `api/v1/holidays/{holiday}` | Calendar\HolidayController@destroy | api,auth,usable |
| 171 | GET | `api/v1/inventory-counts` | Custody\InventoryCountController@index | api,auth,usable |
| 172 | GET | `api/v1/inventory-counts/{count}` | Custody\InventoryCountController@show | api,auth,usable |
| 173 | PUT | `api/v1/inventory-counts/{count}/lines` | Custody\InventoryCountController@saveLines | api,auth,usable |
| 174 | POST | `api/v1/inventory-counts/{count}/review` | Custody\InventoryCountController@review | api,auth,usable |
| 175 | POST | `api/v1/inventory-counts/{count}/submit` | Custody\InventoryCountController@submit | api,auth,usable |
| 176 | GET | `api/v1/inventory-schedules` | Custody\InventoryCountController@schedules | api,auth,usable |
| 177 | POST | `api/v1/inventory-schedules` | Custody\InventoryCountController@storeSchedule | api,auth,usable |
| 178 | PATCH | `api/v1/inventory-schedules/{schedule}` | Custody\InventoryCountController@updateSchedule | api,auth,usable |
| 179 | GET | `api/v1/issues` | Memos\MemoController@issues | api,auth,usable |
| 180 | GET | `api/v1/issues/{issue}` | Memos\MemoController@showIssue | api,auth,usable |
| 181 | POST | `api/v1/issues/{issue}/status` | Memos\MemoController@issueStatus | api,auth,usable |
| 182 | GET | `api/v1/item-requests` | Store\ItemRequestController@index | api,auth,usable |
| 183 | POST | `api/v1/item-requests` | Store\ItemRequestController@store | api,auth,usable |
| 184 | GET | `api/v1/item-requests/{itemRequest}` | Store\ItemRequestController@show | api,auth,usable |
| 185 | POST | `api/v1/item-requests/{itemRequest}/close` | Store\ItemRequestController@close | api,auth,usable |
| 186 | POST | `api/v1/item-requests/{itemRequest}/handovers` | Store\ItemRequestController@handover | api,auth,usable |
| 187 | PATCH | `api/v1/item-requests/{itemRequest}/lines` | Store\ItemRequestController@lower | api,auth,usable |
| 188 | POST | `api/v1/item-requests/{itemRequest}/withdraw` | Store\ItemRequestController@withdraw | api,auth,usable |
| 189 | GET | `api/v1/job-titles` | Organization\JobTitleController@index | api,auth,usable |
| 190 | POST | `api/v1/job-titles` | Organization\JobTitleController@store | api,auth,usable |
| 191 | PATCH | `api/v1/job-titles/{jobTitle}` | Organization\JobTitleController@update | api,auth,usable |
| 192 | DELETE | `api/v1/job-titles/{jobTitle}` | Organization\JobTitleController@destroy | api,auth,usable |
| 193 | GET | `api/v1/leave-balances` | Leave\BalanceController@team | api,auth,usable |
| 194 | GET | `api/v1/leave-calendar` | Leave\LeaveRequestController@calendar | api,auth,usable |
| 195 | DELETE | `api/v1/leave-entitlements/{entitlement}` | Leave\EntitlementOverrideController@destroy | api,auth,usable |
| 196 | GET | `api/v1/leave-requests` | Leave\LeaveRequestController@index | api,auth,usable |
| 197 | POST | `api/v1/leave-requests` | Leave\LeaveRequestController@store | api,auth,usable |
| 198 | POST | `api/v1/leave-requests/quote` | Leave\QuoteController | api,auth,usable |
| 199 | GET | `api/v1/leave-requests/{leaveRequest}` | Leave\LeaveRequestController@show | api,auth,usable |
| 200 | POST | `api/v1/leave-requests/{leaveRequest}/attachments` | Leave\LeaveRequestController@attach | api,auth,usable |
| 201 | POST | `api/v1/leave-requests/{leaveRequest}/cancel` | Leave\LeaveRequestController@cancel | api,auth,usable |
| 202 | POST | `api/v1/leave-requests/{leaveRequest}/shorten` | Leave\LeaveRequestController@shorten | api,auth,usable |
| 203 | POST | `api/v1/leave-requests/{leaveRequest}/withdraw` | Leave\LeaveRequestController@withdraw | api,auth,usable |
| 204 | GET | `api/v1/leave-types` | Leave\LeaveTypeController@index | api,auth,usable |
| 205 | POST | `api/v1/leave-types` | Leave\LeaveTypeController@store | api,auth,usable |
| 206 | PATCH | `api/v1/leave-types/{leaveType}` | Leave\LeaveTypeController@update | api,auth,usable |
| 207 | GET | `api/v1/leave-types/{leaveType}/entitlements` | Leave\EntitlementDefaultController@show | api,auth,usable |
| 208 | PUT | `api/v1/leave-types/{leaveType}/entitlements` | Leave\EntitlementDefaultController@update | api,auth,usable |
| 209 | GET | `api/v1/letter-templates` | Letters\LetterTemplateController@index | api,auth,usable |
| 210 | POST | `api/v1/letter-templates` | Letters\LetterTemplateController@store | api,auth,usable |
| 211 | PATCH | `api/v1/letter-templates/{template}` | Letters\LetterTemplateController@update | api,auth,usable |
| 212 | GET | `api/v1/letters/{type}/{id}/pdf` | Letters\LetterPdfController@file | api,ValidateSignature |
| 213 | GET | `api/v1/me/profile` | Employees\EmployeeController@me | api,auth,usable |
| 214 | GET | `api/v1/memos` | Memos\MemoController@index | api,auth,usable |
| 215 | POST | `api/v1/memos` | Memos\MemoController@store | api,auth,usable |
| 216 | GET | `api/v1/memos/{memo}` | Memos\MemoController@show | api,auth,usable |
| 217 | POST | `api/v1/memos/{memo}/withdraw` | Memos\MemoController@withdraw | api,auth,usable |
| 218 | GET | `api/v1/notifications` | Notifications\NotificationController@index | api,auth,usable |
| 219 | POST | `api/v1/notifications/read-all` | Notifications\NotificationController@markAllRead | api,auth,usable |
| 220 | GET | `api/v1/notifications/unread-count` | Notifications\NotificationController@unreadCount | api,auth,usable |
| 221 | POST | `api/v1/notifications/{notification}/read` | Notifications\NotificationController@markRead | api,auth,usable |
| 222 | GET | `api/v1/performance/consistency` | Performance\PerformanceController@consistency | api,auth,usable |
| 223 | GET | `api/v1/performance/cycles` | DepartmentReports\DepartmentReportController@cycles | api,auth,usable |
| 224 | GET | `api/v1/performance/cycles/{cycle}` | DepartmentReports\DepartmentReportController@cycle | api,auth,usable |
| 225 | GET | `api/v1/permissions` | Identity\PermissionController@index | api,auth,usable |
| 226 | POST | `api/v1/push-subscriptions` | Notifications\PushSubscriptionController@store | api,auth,usable |
| 227 | DELETE | `api/v1/push-subscriptions` | Notifications\PushSubscriptionController@destroy | api,auth,usable |
| 228 | GET | `api/v1/push/vapid-public-key` | Notifications\PushSubscriptionController@vapidPublicKey | api,auth,usable |
| 229 | GET | `api/v1/roles` | Identity\RoleController@index | api,auth,usable |
| 230 | PUT | `api/v1/roles/{role}/permissions` | Identity\RoleController@syncPermissions | api,auth,usable |
| 231 | GET | `api/v1/schedule-assignments` | Calendar\ScheduleAssignmentController@index | api,auth,usable |
| 232 | POST | `api/v1/schedule-assignments` | Calendar\ScheduleAssignmentController@store | api,auth,usable |
| 233 | PUT|PATCH | `api/v1/schedule-assignments/{assignment}` | Calendar\ScheduleAssignmentController@update | api,auth,usable |
| 234 | DELETE | `api/v1/schedule-assignments/{assignment}` | Calendar\ScheduleAssignmentController@destroy | api,auth,usable |
| 235 | GET | `api/v1/schedule-overrides` | Calendar\ScheduleOverrideController@index | api,auth,usable |
| 236 | POST | `api/v1/schedule-overrides` | Calendar\ScheduleOverrideController@store | api,auth,usable |
| 237 | PUT|PATCH | `api/v1/schedule-overrides/{override}` | Calendar\ScheduleOverrideController@update | api,auth,usable |
| 238 | DELETE | `api/v1/schedule-overrides/{override}` | Calendar\ScheduleOverrideController@destroy | api,auth,usable |
| 239 | GET | `api/v1/schedules` | Calendar\WorkScheduleController@index | api,auth,usable |
| 240 | POST | `api/v1/schedules` | Calendar\WorkScheduleController@store | api,auth,usable |
| 241 | GET | `api/v1/schedules/{schedule}` | Calendar\WorkScheduleController@show | api,auth,usable |
| 242 | PUT|PATCH | `api/v1/schedules/{schedule}` | Calendar\WorkScheduleController@update | api,auth,usable |
| 243 | DELETE | `api/v1/schedules/{schedule}` | Calendar\WorkScheduleController@destroy | api,auth,usable |
| 244 | GET | `api/v1/settings` | Shared\SettingsController@show | api,auth,usable |
| 245 | PATCH | `api/v1/settings` | Shared\SettingsController@update | api,auth,usable |
| 246 | POST | `api/v1/store/adjustments` | Store\StockController@adjustment | api,auth,usable |
| 247 | GET | `api/v1/store/categories` | Store\CatalogController@categories | api,auth,usable |
| 248 | POST | `api/v1/store/categories` | Store\CatalogController@storeCategory | api,auth,usable |
| 249 | PATCH | `api/v1/store/categories/{category}` | Store\CatalogController@updateCategory | api,auth,usable |
| 250 | GET | `api/v1/store/items` | Store\CatalogController@items | api,auth,usable |
| 251 | POST | `api/v1/store/items` | Store\CatalogController@storeItem | api,auth,usable |
| 252 | GET | `api/v1/store/items/{item}` | Store\CatalogController@item | api,auth,usable |
| 253 | PATCH | `api/v1/store/items/{item}` | Store\CatalogController@updateItem | api,auth,usable |
| 254 | GET | `api/v1/store/items/{item}/movements` | Store\CatalogController@movements | api,auth,usable |
| 255 | GET | `api/v1/store/items/{item}/units` | Store\CatalogController@units | api,auth,usable |
| 256 | POST | `api/v1/store/receipts` | Store\StockController@receipt | api,auth,usable |
| 257 | POST | `api/v1/store/write-offs` | Store\StockController@writeOff | api,auth,usable |
| 258 | GET | `api/v1/termination-requests` | Employees\TerminationRequestController@index | api,auth,usable |
| 259 | POST | `api/v1/termination-requests/{terminationRequest}/approve` | Employees\TerminationRequestController@approve | api,auth,usable |
| 260 | POST | `api/v1/termination-requests/{terminationRequest}/cancel` | Employees\TerminationRequestController@cancel | api,auth,usable |
| 261 | POST | `api/v1/termination-requests/{terminationRequest}/reject` | Employees\TerminationRequestController@reject | api,auth,usable |
| 262 | GET | `api/v1/thank-you-letters` | Letters\ThankYouLetterController@index | api,auth,usable |
| 263 | POST | `api/v1/thank-you-letters` | Letters\ThankYouLetterController@store | api,auth,usable |
| 264 | GET | `api/v1/thank-you-letters/{letter}` | Letters\ThankYouLetterController@show | api,auth,usable |
| 265 | PATCH | `api/v1/thank-you-letters/{letter}` | Letters\ThankYouLetterController@update | api,auth,usable |
| 266 | POST | `api/v1/thank-you-letters/{letter}/acknowledge` | Letters\ThankYouLetterController@acknowledge | api,auth,usable |
| 267 | POST | `api/v1/thank-you-letters/{letter}/approve` | Letters\ThankYouLetterController@approve | api,auth,usable |
| 268 | POST | `api/v1/thank-you-letters/{letter}/cancel` | Letters\ThankYouLetterController@cancel | api,auth,usable |
| 269 | GET | `api/v1/thank-you-letters/{letter}/pdf-link` | Letters\ThankYouLetterController@pdfLink | api,auth,usable |
| 270 | POST | `api/v1/thank-you-letters/{letter}/signed-copy` | Letters\ThankYouLetterController@signedCopy | api,auth,usable |
| 271 | GET | `api/v1/users` | Identity\UserController@index | api,auth,usable |
| 272 | POST | `api/v1/users` | Identity\UserController@store | api,auth,usable |
| 273 | GET | `api/v1/users/{user}` | Identity\UserController@show | api,auth,usable |
| 274 | POST | `api/v1/users/{user}/activate` | Identity\UserController@activate | api,auth,usable |
| 275 | POST | `api/v1/users/{user}/deactivate` | Identity\UserController@deactivate | api,auth,usable |
| 276 | PUT | `api/v1/users/{user}/roles` | Identity\UserController@syncRoles | api,auth,usable |
| 277 | POST | `api/v1/users/{user}/temporary-password` | Identity\UserController@issueTemporaryPassword | api,auth,usable |
| 278 | GET | `api/v1/warnings` | Letters\WarningController@index | api,auth,usable |
| 279 | POST | `api/v1/warnings` | Letters\WarningController@store | api,auth,usable |
| 280 | GET | `api/v1/warnings/{warning}` | Letters\WarningController@show | api,auth,usable |
| 281 | POST | `api/v1/warnings/{warning}/decide` | Letters\WarningController@decide | api,auth,usable |
| 282 | POST | `api/v1/warnings/{warning}/dismiss` | Letters\WarningController@dismiss | api,auth,usable |
| 283 | POST | `api/v1/warnings/{warning}/inform` | Letters\WarningController@inform | api,auth,usable |
| 284 | GET | `api/v1/warnings/{warning}/pdf-link` | Letters\WarningController@pdfLink | api,auth,usable |
| 285 | POST | `api/v1/warnings/{warning}/propose` | Letters\WarningController@propose | api,auth,usable |
| 286 | POST | `api/v1/warnings/{warning}/record` | Letters\WarningController@record | api,auth,usable |
| 287 | POST | `api/v1/warnings/{warning}/respond` | Letters\WarningController@respond | api,auth,usable |
| 288 | POST | `api/v1/warnings/{warning}/signed-copy` | Letters\WarningController@signedCopy | api,auth,usable |
| 289 | GET | `docs/api` | Closure | web,RestrictedDocsAccess |
| 290 | GET | `docs/api.json` | Closure | web,RestrictedDocsAccess |
| 291 | GET | `docs/swagger` | Closure | web |
| 292 | GET | `iclock/cdata` | Attendance\DevicePushController@handshake | ThrottleRequests:600,1 |
| 293 | POST | `iclock/cdata` | Attendance\DevicePushController@receive | ThrottleRequests:600,1 |
| 294 | GET | `iclock/cdata.aspx` | Attendance\DevicePushController@handshake | ThrottleRequests:600,1 |
| 295 | POST | `iclock/cdata.aspx` | Attendance\DevicePushController@receive | ThrottleRequests:600,1 |
| 296 | POST | `iclock/devicecmd` | Attendance\DevicePushController@commandResult | ThrottleRequests:600,1 |
| 297 | POST | `iclock/devicecmd.aspx` | Attendance\DevicePushController@commandResult | ThrottleRequests:600,1 |
| 298 | GET | `iclock/getrequest` | Attendance\DevicePushController@pollCommands | ThrottleRequests:600,1 |
| 299 | GET | `iclock/getrequest.aspx` | Attendance\DevicePushController@pollCommands | ThrottleRequests:600,1 |
| 300 | GET | `sanctum/csrf-cookie` | Laravel\Sanctum\CsrfCookieController@show | web |
| 301 | GET | `storage/{path}` | Closure |  |
| 302 | PUT | `storage/{path}` | Closure |  |
| 303 | GET | `up` | Illuminate\Foundation\Http\HealthCheck |  |
