# Store workbook: import, export, manual add (plan)

Owner request 2026-11-23. Status: **approved 2026-11-23** (built before rooms; its import engine is reused by the room import). Audit tier: **FULL** (files, stock, custody of named
people, a dispute flow with separation of duties).

## 1. The workbook (the company's real layout)

- **"رصيد المواد":** ت · اسم المادة · الكمية الداخلة للمخزن · مجموع الكمية المسلّمة · العدد المتبقي · ملاحظات, then
  optional: تاريخ الإدخال · الفئة (default "عام") · الوحدة (default "قطعة") · النوع (default returnable) ·
  تتبع الأرقام التسلسلية · الحد الأدنى.
- **"حركة التسليم":** ت · اسم المادة · الكمية المسلّمة · اسم المستلم · القسم · تاريخ التسليم · التوقيع · ملاحظات,
  then optional: الرقم الوظيفي · رقم التسليم.
- Ignored on import: ت, المسلّمة, المتبقي (computed), التوقيع (acknowledgment is electronic). ملاحظات → the item's
  description / the handover's notes.

## 2. Decisions (owner, 2026-11-23)

| # | Topic | Decision |
|---|---|---|
| D1 | Existing items | Re-import **never changes stock**: a row naming an existing item with a quantity is flagged and skipped. With the explicit **"update details"** option, existing items update descriptive fields only (category, unit, min_stock, notes, kind, track_serials only while no serials are recorded). Audited. |
| D2 | Already recorded handovers | The export carries **رقم التسليم** (`HO-YYYY-NNNN`); a row with a number is existing and skipped; rows without one are new. |
| D3 | Acknowledgment | Imported handovers open custody at once, marked "acknowledged on paper, imported by <user>". Each recipient gets **one summary notification** listing the custody imported in their name, with a **dispute** action for **14 days**; department custody → the department head gets the summary. No dispute = the custody stands. |
| D4 | Disputes | HR decides: **reject** (note; custody stands) or **uphold** (note; then close the record as "imported in error" with the quantity back in stock, or transfer it to the right holder). The employee is notified either way. One dispute per summary, covering chosen lines with a reason. **The importer can't decide disputes on rows of their import; an HR member's own dispute is decided by another HR member, or the CEO / Deputy if none (as H-04).** Audited. |
| D5 | Serial / consumable | Serial-tracked item row = per-row error (hand over on screen). Consumable row: handover recorded, stock lowered, **no custody** (as on screen); the preview says so. |
| D6 | Dates and stock | Rows applied **oldest first**; a row taking stock below zero = per-row error. Never in the future. New items of this import: the opening balance counts as before every handover in the file (dated by **تاريخ الإدخال**, or on / before the item's earliest handover in the file). Existing items: not before their real opening date. Handover and custody carry the file's date; stock movements are recorded on the import day with the file's date noted (and the import id). |
| D7 | Matching | Employee: **الرقم الوظيفي** first, else exact full Arabic or English name (spaces trimmed and collapsed). No exact match → letter-folded match (أ/إ/آ/ا, ة/ه, ى/ي) shown as a **suggestion needing a confirm click**, never auto-applied. None or several = manual choice. Department: exact Arabic / English name or code. Empty recipient + department filled = department custody, received by the follow-up person or manager (flagged if none). Both filled = the employee's custody; a department mismatch is a warning. A **terminated** employee match is a warning; once confirmed, the custody joins that employee's clearance checklist. |
| D8 | Export | A new **"store workbook"** kind in the Exports module (queued, signed link, audited, formula-injection escaping), same two-sheet layout with المسلّمة and المتبقي computed, رقم التسليم and the optional columns, so export → edit → re-import works. |
| D9 | Limits | One `.xlsx`, either or both sheets. Defaults **10 MB** and **10,000 rows per sheet**, editable **settings** (HR / system admin). Above **1,000 rows** the preview and the apply run as a **queued job**; the user is notified when the preview is ready and when the import finishes. Unknown category → created (shown as "new", audited); unknown unit → per-row error. |

## 3. Flow

1. `POST store/imports` (multipart `file`, `update_details` bool) → `202 {id, status}`; small files reach
   `preview_ready` at once.
2. `GET store/imports/{id}` → status, per-sheet counts, per-row results (`ok` / `skipped` / `error` / `warning` /
   `needs_choice` with candidates).
3. `PATCH store/imports/{id}/choices` → the uploader's choices for flagged rows (recipient, suggestion confirm,
   duplicate rows in the file).
4. `POST store/imports/{id}/confirm` → re-validates everything with the choices; **all-or-nothing** transaction;
   `applied` or the errors. The preview expires 30 minutes after it is ready; only the uploader sees or confirms it.
5. Disputes: `POST custody/import-disputes` (lines + reason, within 14 days), `GET custody/import-disputes`,
   `POST …/{id}/reject {note}`, `POST …/{id}/uphold {note, action: close | transfer, …}`.
6. **Manual add** already exists: `POST store/items`, `POST store/receipts`, direct handovers. Nothing new.

## 4. Security (FULL)

- **Who:** new permission `store.import` (sensitive; storekeeper + HR by default); disputes decided with
  `custody.import_disputes.decide` (HR by default), never by the importer of those rows, never on one's own dispute.
- **File:** `.xlsx` only (content-checked), size and row limits from settings, private disk, deleted after apply or
  expiry; cell **values only, never formulas** (OpenSpout reads cached values; a formula cell without a value is a row
  error); no external links or macros executed.
- **Audit:** upload (who, file name, size, rows), each choice, confirm (counts, items / handovers created), each dispute
  and decision.
- **Scope:** the preview never shows more than the importer may see (employee names and numbers come from the
  importer's own matching scope); the summary notification and dispute carry only the recipient's own custody.
- **Export:** formula-injection escaping (`= + - @` and control characters) as every export.

## 5. Build (after the auditor's specs)

| Slice | Owner | Content |
|---|---|---|
| S0 | lead | migrations (`store_imports`, `store_import_rows`, `custody_import_disputes` + lines, opening-balance date), permissions, settings, routes, provider |
| S1 | worker A | upload + parser (OpenSpout, values only) + preview (validation, matching, suggestions, duplicates) + queued path |
| S2 | worker B | confirm (all-or-nothing apply via HandoverService / CustodyRegistry, back-dated), summary notifications |
| S3 | worker C | disputes (submit, list, reject, uphold close / transfer, separation of duties) + clearance link |
| S4 | worker D | Exports "store workbook" kind (two sheets, computed columns, escaping) |
| S5 | lead | `FRONTEND_GUIDE.md`, `API_CHANGELOG.md`, `ERD.md`, OpenAPI |

## 6. Confirmed

1. **Clearance already completed:** a confirmed terminated-employee match whose clearance already has a certificate
   reopens it (Q-CL3: reopen + new certificate). Owner: yes.
