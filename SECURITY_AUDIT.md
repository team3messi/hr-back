# SECURITY_AUDIT.md: Phase 0 (map) + Phase 1 (exploit specs)

**Target:** `hr-back` @ `992a466` (Laravel 13, PHP 8.5, PostgreSQL 18), audited 2026-11-21. No code changed in Phase 0 or Phase 1. Owner decisions of 2026-11-21 are in §4; the Phase 1 results are in §6; the pre-launch checklist is in §7.
**Auditor stance:** independent. Code is the evidence; comments and docs are only used as *intent*.

## 0. Scope and method

| Item | Detail |
|---|---|
| Intent sources | `docs/PHASE_9_PLAN.md` (V1–V23, authoritative), `SYSTEM_STUDY.md`, `PHASE_4/5/6/7_PLAN.md`, `ROADMAP_DECISIONS.md`, `FRONTEND_GUIDE.md`, the Arabic PDF (text extract), and the owner's business rules from the audit brief. PHASE_9 wins over the PDF. |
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
| G-04 | **High** | `/iclock` device authentication is the device serial (visible on the device) plus the source IP only: no secret, no signature. Anyone behind an allow-listed IP or range (up to /24) can forge ATTLOG punches for any PIN, dated up to 2 years back, 5,000 lines per request. Forged punches bypass the correction workflow and record no actor. | `Attendance/Services/DevicePush/DeviceGate.php:20-53`; `Attendance/Actions/ReceiveDevicePush.php:30-56`; `Attendance/Services/PunchRecorder.php:33-129` | R+ | H. ASSUMPTION: devices sit behind a shared office NAT IP. |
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

| ID | Question | Recommendation |
|---|---|---|
| H-16 | G-04 fix shape: one /32 per device plus quarantine of back-dated device punches, and/or a VPN or reverse proxy in front of `/iclock`. | Both: /32 + quarantine in code, VPN in deployment. |
| H-17 | P-B10: should the first-stage approver (the manager) see the leave **type** of a sick leave? H-13 covers only reports. | Show "leave" to everyone except the employee, HR and the approver of the current step. |
| H-18 | P-B01: is a complainant's own department head who holds hr excluded from **confidential** complaints? | Yes (rule: hidden from "the department head and their department"). |
| H-19 | P-B03: complaint numbering, per complainant or random, instead of the global gapless counter. | A random reference. |
| H-20 | G-41 B / H-05: also block executive (ceo, deputy_ceo) + system_admin on one account? | Yes. |
| H-21 | P-B15: may HR shorten a leave retroactively (refunding days already taken)? | Future days only; the past needs a second person. |
| H-22 | R-02: a separate complaint encryption key before go-live? | Yes, kept outside `.env` (KMS or secret store). |

### 6.4 Lead (master session) recommendations for H-16 to H-22

Added by the lead, not by the auditor. **Owner decision: pending.**

| # | Lead recommendation | Same as the auditor? |
|---|---|---|
| H-16 | One fixed /32 per device; back-dated device punches (beyond the correction window) are quarantined for HR review instead of applied; a VPN or reverse proxy in front of `/iclock` in deployment. | Yes |
| H-17 | The first-stage approver (the manager) sees **"leave"**, not the restricted type (consistent with H-13); HR and the employee see the type. | **No**: the auditor would show the type to the approver. |
| H-18 | Yes, hide it, as the rule says. | Yes |
| H-19 | A random reference (e.g. `CMP-7K3F9Q`) instead of the gapless counter. | Yes |
| H-20 | Yes: `ceo` / `deputy_ceo` never together with `system_admin`. | Yes |
| H-21 | Future days only; shortening into the past needs a second person (another HR member, or the CEO / Deputy). | Yes |
| H-22 | Yes: a dedicated complaint key, provided outside `.env` (secret store), required in production. | Yes |

## 7. Pre-launch checklist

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
| 12 | Frontend: `npm audit`, raw-HTML sinks, token storage. | §3 | **Awaiting frontend input** |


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
