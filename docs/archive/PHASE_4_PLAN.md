# Phase 4 Plan: Store and Custody

**Status:** ✅ Built and cross-reviewed (2026-11-20).
**Business decisions:** `docs/archive/ROADMAP_DECISIONS.md` (Phase 4: ST1–ST4) plus section 1 below.
**Technical design:** proposed by worker 3. **Team:** slave2 + slave3 (Phase 5 runs in parallel with slave1 + slave4).

---

## 1. Decisions (answered by the project owner, 2026-11-20)

| # | Topic | Decision |
|---|---|---|
| K1 | Who requests items | Every employee for **personal** items; only the **department manager** (or the department's custody follow-up person) for the department's **shared** custody. Chain: employee → department manager → Administration. |
| K2 | Handover record (محضر استلام) | The recipient **acknowledges receipt in the app** (required: until acknowledged, the custody is not their personal responsibility); the storekeeper may also upload a scan of a paper-signed record. Printable HTML record now; PDF in Phase 7. |
| K3 | Damaged / lost | Damaged: not returned to stock; Administration decides (write off or keep for repair). Lost: written off by Administration with a required reason. **No financial charge** in v1; everything recorded in the custody history. |
| K4 | Items | Units from a fixed list (piece, box, pack, ream, set, kg, litre, metre; extendable). Serial numbers optional per item (each unit tracked; the handover picks units). Employees see "available / out of stock" only, never quantities. |
| K5 | Requests | A shared (department) request is a flag on the same request type and chain. The Administration (final) step may **lower** quantities per line with a note; nobody raises them. Partial handover allowed when stock is short; the rest later, or closed by Administration. The storekeeper may hand over **without a request** (e.g. a new-hire kit) with a reason, audited. |
| K6 | Stock | Stock is deducted **only at handover** and never goes below zero (ST2). Adjustments (count corrections) by Administration directly, reason required. Low-stock alert → storekeeper + Administration, once each time stock drops below the minimum. Consumables: per-employee usage history kept. No prices or values in v1. |
| K7 | Shared custody | One follow-up person per department, appointed by its manager (without one, the manager counts). Administration sets the count schedule; the follow-up person counts within 3 working days (reminders); Administration reviews; overdue → Administration notified. |
| K8 | Write-offs and transfers | Write-offs: Administration directly, reason required. Transfers between employees/departments: by the storekeeper, with a **new handover record** acknowledged by the new holder. |
| K9 | Termination (ST4) | HR sees the employee's open custody before confirming; the storekeeper + Administration are notified; custody stays open until returned or written off (a warning, not a block). |
| K10 | Fault reports | May link to the reporter's own open custody or their department's shared custody. |
| K11 | Roles | New role **`storekeeper`**, granted/revoked by **Administration** (a narrow right for that role only) or system_admin. storekeeper: catalog, stock-in, handover, returns and transfers, view all. administration: catalog, adjustments, write-offs, count schedules and reviews, view all, final approval of item requests. hr: read-only store + custody. Department manager (automatic): first approval, department shared custody, appoints the follow-up person. Employee: request items, see and acknowledge own custody. |

---

## 2. Modules

| Module | Owns | Depends on |
|---|---|---|
| **Store** | Catalog (categories, items, serial units), stock + the append-only stock movement ledger, low-stock alerts, item requests (approval engine, request type `store_item`), handovers (the only stock-out for requested items), stock-in, adjustments | Workflow, Employees, Organization, Requests (attachments), Custody (service) |
| **Custody** | Custody records (personal / shared), returns, write-offs, transfers, follow-up persons, count schedules and count sessions, termination warning | Store (items), Employees, Organization |

One shared **StockLedger** service is the only writer of stock (locks the item row, posts the movement, updates the
balance, never below zero; a database CHECK as backstop). A **CustodyRegistry** service opens and closes custody
records inside the handover transaction.

## 3. Data model (summary)

`store_categories`, `store_items` (unit, consumable/returnable, serial tracking, min stock, cached current stock ≥ 0),
`store_item_units` (serials), `stock_movements` (append-only: receipt, handover, return, adjustment in/out,
write-off; quantity, balance after), `item_requests` + `item_request_lines` (requested / approved / handed-over
quantities), `handovers` + `handover_lines` (numbered record, recipient, acknowledgment, optional scan),
`custody_records` (holder employee or department, open/returned/written off/transferred), `custody_returns`,
`custody_write_offs`, `department_custody_followers`, `inventory_count_schedules`, `inventory_counts` +
`inventory_count_lines`; `fault_reports.custody_record_id`. Full ERD added in Stage 1.

## 4. Execution plan

**Stage 1 (lead):** migrations (append-only ledger, CHECKs) + ERD; role `storekeeper` + permissions; request type
`store_item` + default chain (manager → administration); morph names; models + factories; StockLedger and
CustodyRegistry interfaces; events; module skeletons with the registrar pattern.

**Stage 2 (slave2 + slave3, parallel):**
- **slave2:** catalog, StockLedger implementation, stock-in, adjustments, item requests on the engine (lines,
  quantity lowering, withdraw, on-behalf), handovers (numbering, partial, serials, acknowledgment, scan, print view).
- **slave3:** CustodyRegistry implementation, custody views, returns / write-offs / transfers, follow-up persons,
  count schedules and sessions, termination warning, fault-report link, all Phase 4 notifications.

**Cross-review**, then **Stage 3 (lead):** integration, end-to-end test, docs, gate, push.
