# API Changelog (for hr-front)

Changes to the `/api/v1` contract that the frontend must follow. The live, complete reference is the Swagger UI at
`/docs/swagger` (not in production).

## 2026-11-19: Phase 2 (new endpoints)

All under `/api/v1`, Bearer token. Full request/response shapes in Swagger (`/docs/swagger`).

| Area | Endpoints |
|---|---|
| Approvals | `GET approvals/inbox` · `POST approval-steps/{id}/approve` `{note?}` · `POST approval-steps/{id}/reject` `{reason}` · `GET/PATCH approval-chains[/{id}]` · `PUT approval-chains/{id}/steps` · `GET/POST delegations` · `POST delegations/{id}/revoke` |
| Leave types and balances | `GET/POST/PATCH leave-types` · `GET/PUT leave-types/{id}/entitlements` · `GET employees/{id}/leave-types/available` · `GET employees/{id}/leave-balances[/history]` · `POST employees/{id}/leave-balances/opening` and `/adjustments` · `GET/POST employees/{id}/leave-entitlements` · `GET leave-balances` (team) |
| Leave requests | `POST leave-requests/quote` · `GET/POST leave-requests` · `GET leave-requests/{id}` · `POST leave-requests/{id}/withdraw` · `/cancel` · `/shorten` · `/attachments` · `GET leave-calendar` |
| Requests | `GET/POST administrative-needs` · `GET administrative-needs/{id}` · `POST administrative-needs/{id}/withdraw` · `GET/POST fault-reports` · `GET fault-reports/{id}` · `POST fault-reports/{id}/status` · `GET attachments/{id}/download` |
| Notifications | `GET notifications` · `GET notifications/unread-count` · `POST notifications/{id}/read` · `POST notifications/read-all` |
| Profile | `PATCH auth/me/locale` `{locale: ar|en}`; `auth/me` and login `user` now include `locale` |

**Notification deep links** (`url_path` in each notification): `/requests/leave_request/{id}`,
`/requests/administrative_need/{id}`, `/fault-reports/{id}`. `subject_type` uses the same names.

**File downloads** (attachments, documents, contract files, photos) all return `{"data": {"url", "expires_at"}}` with a
5-minute signed URL. Restricted (medical) attachments appear to managers as `{id, restricted: true}` only.

## 2026-11-19: Authentication (breaking)

All calls that rely on the refresh cookie must send credentials (`fetch(..., { credentials: 'include' })`,
axios `withCredentials: true`). JavaScript never sees the refresh token. Frontend and API must be on the **same site**
(e.g. `hr.company.com` + `api.company.com`, or `localhost:5173` + `localhost:8000` in development).

| Endpoint | Contract |
|---|---|
| `POST auth/login` `{login, password}` | `200 {data: {token, token_type: "Bearer", expires_in: 900, user}}` + cookie `hr_refresh_token` (`HttpOnly; Secure; SameSite=Strict; Path=/api/v1/auth; Max-Age=30 days`). `422` generic failure, `429` throttled. |
| `POST auth/refresh` (no body, no Bearer) | `200` same body as login + a **new** cookie (the old one is dead). `401` (cookie cleared) when the cookie is missing/unknown/revoked, unused for 30 days, or the account is disabled → go to login. Re-sending an already-used cookie ends that login (theft detection), **except** within 30 s of a refresh (second tab): then just `401` without logout, retry with the current cookie. Keep one refresh in flight. `429` after 30/min. |
| Access token | Valid for `expires_in` seconds (900); at expiry every call returns `401`. Refresh shortly before, or once on a `401`, then retry. |
| `POST auth/logout` | Bearer **optional**, always send credentials. Works with the Bearer, the cookie alone, or both. `200` + cookie cleared; `401` (cookie cleared) when neither is valid (treat as logged out). `429` after 30/min. |
| `POST auth/logout-all` | Bearer. Ends every session of the user, clears the cookie. |
| `POST auth/change-password` | Bearer, `{current_password, password, password_confirmation}`. `200` **login-shaped body + a new cookie**: switch to the NEW token; the old token and cookie stop working; all other devices are logged out. |
| Temporary password users | Can log in and refresh; until they change the password only `auth/me`, `change-password`, `logout`, `logout-all`, `refresh` work (others: `403 password_change_required`). |

## 2026-11-19: Work schedules (breaking)

- `GET schedules`, `GET schedules/{id}`: `days` is **removed**. New: `current_version: {id, effective_from, days[]} | null`
  and `versions[]` (oldest first, each with `days`).
- `PATCH schedules/{id}` with `days` **requires** `effective_from` (today or later once the schedule is used); the same
  date replaces that version.
- `GET employees/{id}/schedule`: adds `version: {id, effective_from, days}` in effect on the requested date.
- `PATCH settings` (`weekend_days`): `422` listing the schedules that still have hours on a newly added weekend day.
- Yearly-repeating holidays are limited to 31 days (`422`).

## 2026-11-19: Documentation

- Swagger UI: `/docs/swagger`. Raw OpenAPI: `/docs/api.json`.
