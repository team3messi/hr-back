# Backend security changes for hr-front (2026-11-21)

**For:** the hr-front developer. **From:** the backend team, after the independent security audit (Phase 2).
**Full details:** `hr-back/SECURITY_AUDIT.md` (§8.4 is the source of this page), `hr-back/docs/FRONTEND_GUIDE.md`,
`hr-back/docs/openapi.json` (refreshed). Earlier role-model changes (Phase 9): `hr-back/docs/API_CHANGELOG.md`.

These are **API and behaviour changes the frontend must handle**. Most of them are new refusals (403 / 404 / 422),
new "pending" answers (**202**) where a second person must approve, and a few new endpoints and fields.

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

## What to do in the UI

- **Handle 202 "pending"** answers as "waiting for approval" (resets of accounts without email, first email of a used
  account, past schedule overrides) and show who must approve.
- **Email changes:** after saving, show "a confirmation link was sent to the new address"; build the page at
  `/auth/confirm-email?token=…` that calls `POST /api/v1/auth/confirm-email`.
- **Security notice:** if `data.security_notice` is present after login, show it (who requested / approved the reset,
  recent logins) until the user changes their password.
- **Masked leave types:** managers may receive `leave_type` with `id: null` and the name "Leave"; never try to resolve it.
- **Devices and quarantine:** a device list badge for `approval_status: pending` with an Approve button (hidden for its
  registrant); a quarantine review screen with single and batch release and the offline period.
- **Never cache** responses that contain a one-time password (`Cache-Control: no-store`); show it once.
- Keep the **access token in memory only**; the refresh cookie needs the frontend and API on the **same site** in
  production.
- Still waiting from you: `npm audit` output, the list of `dangerouslySetInnerHTML` / `innerHTML` / `v-html` uses, and
  where the token is stored.
