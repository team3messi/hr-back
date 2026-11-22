# Phase 3 Plan: Attendance

**Status:** ✅ Built (2026-11-20).
**Business decisions:** `docs/archive/ROADMAP_DECISIONS.md` (Phase 3: A1–A6) plus section 1 below.

---

## 1. Decisions (answered by the project owner, 2026-11-19)

| # | Topic | Decision |
|---|---|---|
| T1 | Devices | **One ZKTeco device in one office** today; the design supports registering more later. |
| T2 | Unexcused absence | Marked **"absent (unexcused)"**; the employee and their manager are notified the next morning. The employee can still submit leave for that day (e.g. sick leave within 3 working days) or a fingerprint correction, which turns it into excused. **Nothing is deducted automatically**; payroll can use the record later. |
| T3 | Lateness / early leave | Recorded per day (beyond the 10-minute grace, A4) and totalled per month, shown to the employee, manager and HR (and next to the evaluation in Phase 6). Hourly leave covers it. **Warning** when an employee's monthly late + early-leave minutes first exceed **60** → their department manager + HR, once per month. The threshold is editable. |
| T4 | Incomplete day (one punch) | Counts as **present, hours unknown** (flagged). The employee is notified to submit a correction within 3 working days; after the deadline it stays "incomplete" for HR to decide. |
| T5 | HR direct punches | HR can **add, edit or void** a punch with a required reason; audited; original device punches are never deleted (voided punches stay visible). |
| T6 | Visibility | Employee: own. Department manager: subtree (automatic). `attendance.view_all`: hr, administration, ceo, deputy_ceo. `attendance.manage` (manual punches, imports, attendance settings): hr. `attendance.devices` (device registration only, no personal data): system_admin, hr. |
| T7 | Fingerprint corrections | Add a missing check-in and/or check-out, or fix a wrong time; one request per day; reason required; within 3 working days (A5); only for scheduled working days; can't overlap approved leave for that time. Flow: employee → department manager → HR on the **same approval engine** (manager may submit on behalf). On final approval the corrected punch is added (originals kept, marked) and the day is recalculated. |
| T8 | Device and imports | The device is registered by **serial number**; pushes from unknown serials are rejected and logged. ⚠️ Many ZKTeco models push over **plain HTTP**: the endpoint requires HTTPS when the model supports it, otherwise it relies on the registered serial + an **IP allow-list** (the office's public IP); verify on the device. Punches with an unknown fingerprint ID go to an **"unmatched" list** for HR to link, and are applied once linked. File import supports ZKTeco's standard attendance export (attlog) and a simple CSV; duplicates are ignored. |
| T9 | Calculation | Each day is recalculated when punches arrive, nightly for the previous day (to detect absences), and after corrections, leave, holidays or schedule changes. The device clock is treated as Asia/Baghdad. |

| T10 | Lateness precision | **Whole minutes**: seconds are ignored (08:10:59 = 10 min = within the grace; late from 08:11:00). Same for early leave and the overtime threshold. |
| T11 | Overtime threshold / breaks | No break deduction; overtime counts only beyond **15 minutes** after the shift end (setting `attendance_overtime_threshold_minutes`), then in full. |
| T12 | Fingerprint IDs | Numeric IDs ignore **leading zeros**; Arabic-Indic and Persian digits and invisible spaces are normalized everywhere. |
| T13 | Device IP allow-list | **Required**; very broad ranges refused. The office's static public IP is confirmed before go-live. |
| T14 | No half-day leave | **Reverses R10**: only full-day leave (and hourly leave). |

Already agreed (A1–A6): first punch = in, last punch = out (night shifts: punches up to the next morning belong to
the start day); 10-minute grace for check-in and check-out; approved hourly leave covers lateness/early leave;
overtime is recorded only.

---

## 2. Module and data model (`src/Modules/Attendance`)

| Table | Purpose |
|---|---|
| `attendance_devices` | Registered devices: serial number (unique), name, location, allowed IPs, active flag, last seen. |
| `attendance_punches` | Every punch: employee (null while unmatched), fingerprint ID, time, source (device / import / manual / correction), device or import batch, the raw record, voided-at / by / reason. Never deleted. Unique per fingerprint ID + time (duplicates ignored). |
| `attendance_import_batches` | File imports: file name, format, counts (total / imported / duplicate / unmatched), who imported. |
| `attendance_days` | One computed row per employee per date: status (present, absent, incomplete, on leave, holiday, weekend, not scheduled), scheduled start/end, first in, last out, worked minutes, late minutes, early-leave minutes, overtime minutes, minutes covered by hourly leave, computed at. |
| `attendance_lateness_warnings` | One row per employee per month when the T3 warning was sent (so it's sent once). |
| `fingerprint_corrections` | Correction requests (approval engine subject): employee, date, requested check-in / check-out, reason, status, real submitter. |

New settings (editable): `attendance_grace_minutes` (10), `attendance_lateness_warning_minutes` (60),
`attendance_correction_window_working_days` (3).

---

## 3. API overview

| Area | Endpoints |
|---|---|
| Device push (ZKTeco ADMS protocol) | `GET/POST /iclock/cdata`, `GET /iclock/getrequest` (outside `/api/v1`, device-authenticated by serial + IP) |
| Devices | list / register / update / deactivate devices (`attendance.devices`) |
| Imports | upload a file, list batches, batch details (`attendance.manage`) |
| Unmatched punches | list, link a fingerprint ID to an employee (`attendance.manage`) |
| Punches | an employee's punches by date range; HR add / edit / void with reason (`attendance.manage`) |
| Attendance days | an employee's days (range), a department's day view, monthly totals per employee and per department |
| Corrections | quote-free submit / list / show / withdraw, decisions through `approval-steps/{id}/approve|reject` |
| Settings | the 3 attendance settings via the existing settings API |

---

## 4. Execution plan (lead + 3 workers)

**Stage 1 (lead):** migrations + ERD, permissions (T6) with default roles, settings defaults, the
`fingerprint_correction` request type + default chain (manager → HR), module skeleton, morph name, scheduled jobs.

**Stage 2 (parallel):**
- **W1, ingestion:** ADMS endpoints (serial + IP checks, HTTPS where possible), device registration, file import
  (attlog + CSV) with duplicate detection, unmatched punches and linking.
- **W2, calculation:** the day calculator (schedules, night shifts, grace, half-day leave, hourly leave coverage,
  holidays, weekends, incomplete/absent), recalculation triggers (punches, corrections, leave, holidays, schedule
  changes), the nightly job, monthly totals, the lateness warning (T3).
- **W3, corrections and views:** fingerprint corrections on the approval engine, HR manual punches, the attendance
  view endpoints with T6 visibility, notifications (absence next morning, incomplete day, lateness warning).

**Cross-reviews** between workers, then **Stage 3 (lead):** integration, an end-to-end attendance test, docs,
full gate, push.
