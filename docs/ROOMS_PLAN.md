# Rooms and room inventory (plan)

Owner request 2026-11-23. Status: **approved 2026-11-23**. Built **after** the store workbook import
(`STORE_IMPORT_PLAN.md`), whose import engine it reuses. Audit tier: **FULL** (custody of departments and people,
counts with electronic signature, a reviewer separate from the counter, files).

Keep it small: rooms are a **place** for existing department custody. Custody records, handovers, transfers,
write-offs, inventory counts and schedules, the import engine and the Exports module are reused.

## 1. Decisions (owner, 2026-11-23)

| # | Topic | Decision |
|---|---|---|
| R1 | Rooms | A room belongs to a department (e.g. Software: 3 rooms). **General rooms** (meeting room, kitchen, reception) are rooms of the HR department with a `general` flag. |
| R2 | Responsible | Per room, optional: empty = the department's custody follower (default the head). The head may set another responsible per room of **their own department** (employees of that department only); HR sets it for general rooms (required; any active employee). Audited. |
| R3 | What a room holds | **Department custody** = everything in the room (AC, whiteboards, furniture, curtains, fans …). **Personal custody** (laptop, keyboard, monitor …) stays per employee as today: it moves with the employee and returns at clearance. |
| R4 | How contents arrive | (1) A store handover to a room (stock decreases), as today's department handover plus a room. (2) A **registration handover**: HR or the import registers items directly in a room **without stock**: a handover with a number (HO-YYYY-NNNN), no stock movement; the item must exist in the catalog (created on the fly as returnable, zero stock, if new; audited). Custody keeps one shape, so counts, transfers, write-offs, exports and clearance work unchanged. |
| R5 | Room line | Item, quantity, **condition** (new / used / damaged), optional free-text **serial** (registered items; serial-tracked stock units keep their unit serial), notes. **Splitting** by condition (4 chairs: 3 used, 1 damaged) makes two custody records from the same handover line; audited. |
| R6 | Room count | The paper form "استمارة جرد محتويات الغرفة": room / department, count date, responsible, signature; table ت · اسم المادة أو الغرض · العدد · الحالة. The responsible confirms quantity and condition per line and **signs electronically** (the submit, with password re-entry); a **printable PDF** in the same layout. Differences (quantity or condition) go to HR; HR's review applies them (splitting when needed). The reviewer is never the person who counted (existing rule). |
| R7 | Schedules | Set by HR, reusing inventory count schedules: per room or per department (a department schedule opens one count per room). |
| R8 | Employee's room | Optional `room` on the employee. The room form shows a separate read-only section **"personal custody of employees in this room"** (not counted by the responsible). |
| R9 | Moving | Moving department custody between rooms = a custody transfer, audited (same department; between departments as today's transfer). |
| R10 | Import | An Excel template mirroring the paper form (room, department, responsible, item, quantity, condition, serial, notes), with the **same two-step preview / confirm and rules as the store import** (limits, values only, all-or-nothing, suggestions never auto-applied, audit); also used to load the existing paper forms. Rows become registration handovers (R4-2). Export in the same layout through the Exports module. |
| R11 | Who sees | Rooms, room custody and room counts: **HR**, the **department head** (own department's rooms), the room's **responsible** person, and the **storekeeper**. **Employees see nothing of rooms**: no room list, no room contents; only their own personal custody, as today. Anyone else: 404. |

## 2. Data (additive)

- `rooms`: id, department_id, name_ar, name_en, code, `general` bool, `responsible_employee_id` (nullable), is_active.
- `custody_records`: `room_id` (nullable; department custody only), `condition` (new / used / damaged; nullable for
  personal custody), `serial` (nullable), `notes`; existing department custody keeps `room_id` null ("no room yet")
  until moved.
- `handovers`: `kind` (`store` | `registration`), `room_id` (nullable).
- `employees`: `room_id` (nullable).
- `inventory_counts`: `room_id` (nullable), `signed_at`, `signed_by_employee_id`; `inventory_count_lines.condition`
  widened to new / used / damaged.
- `inventory_count_schedules`: `room_id` (nullable).

## 3. Endpoints (new)

- `GET/POST rooms`, `GET/PATCH rooms/{id}` (name, general, responsible, active), `GET rooms/{id}/custody` (room lines +
  the read-only personal-custody section), `POST rooms/{id}/registrations` (registration handover),
  `POST custody/{id}/split {condition, quantity}`, room transfers through `POST custody/{id}/transfer` with `room_id`.
- Counts: existing `inventory-counts` with `room_id`; `POST inventory-counts/{id}/submit` signs (password); new
  `GET inventory-counts/{id}/pdf-link` (signed link, the paper layout).
- Import / export: `store/imports` engine with a `rooms` template; Exports kind `room_inventory`.
- `PATCH employees/{id}` gains `room_id` (HR).

## 4. Build (after the store import, auditor's specs first)

| Slice | Owner | Content |
|---|---|---|
| S0 | lead | migration, permissions (reuse custody / inventory ones; no new role), routes registration |
| S1 | worker | rooms CRUD, responsible rules, visibility (R11) |
| S2 | worker | room custody: store handover to a room, registration handover, condition, split, room transfer |
| S3 | worker | room counts: schedules per room, sign, differences to HR, PDF |
| S4 | worker | room import template + export (reusing the store import engine and Exports) |
| S5 | lead | docs (`FRONTEND_GUIDE.md`, `API_CHANGELOG.md`, `ERD.md`), OpenAPI |

## 5. The room inventory form (owner, 2026-11-23)

The company's Word form "استمارة جرد محتويات الغرفة" is the layout for every output; the blank template is
`docs/templates/room-inventory-form.docx` (the original's sample data removed).

- **Layout, in this order:** title "استمارة جرد محتويات الغرفة" · "اسم الغرفة  / او القسم :" · "تاريخ الجرد:" · the
  table **ت · اسم المادة أو الغرض · العدد · الحالة** (one row per line, numbered) · "اسم مسؤول الغرفة :" ·
  "التوقيع :" · "التاريخ :". Arabic, right-to-left, Arial (title 16 pt, text 12 pt, table 10–12 pt as in the form),
  the same column widths (684 / 5420 / 1312 / 1825 twips), 1.27 cm margins. **A4** (the Word file itself is US
  Letter; the owner asked for A4).
- **الحالة:** جديد / مستعمل / تالف. Mixed conditions are **separate lines** (the form's "1مستعمل+1جديد" becomes two
  rows). A serial is printed in the item cell, "(S/N …)", as the form does.
- **Signature:** "التوقيع" shows the electronic signature: the responsible's name and the signing time; "التاريخ"
  the signing date. Unsigned counts print the lines empty.
- **Outputs, from the system's data:** a printable **PDF** (mPDF) and a **Word (.docx)** download made by filling the
  company's template (no new package; PHP zip + DOM), both through 5-minute signed links; and the **Excel import
  template**.
- **Excel template (owner):** **one sheet per room, like the form**: the title, "اسم الغرفة / او القسم" and
  "تاريخ الجرد" cells, the table (ت · اسم المادة أو الغرض · العدد · الحالة, then optional الرقم التسلسلي · ملاحظات),
  then "اسم مسؤول الغرفة". A workbook holds many rooms; a mixed condition such as "1مستعمل+1جديد" is accepted and
  split into lines in the preview. Same two-step preview / confirm and rules as the store import.
