# Entity Relationship Diagram

> Kept in sync with `database/migrations`. Every migration change updates this file in the same commit.

**Status:** Phase 1 and Phase 2 tables. All primary keys are UUID v7 (`HasUuids`), except Spatie's `roles` / `permissions`
lookup tables (integer IDs, agreed P2) and framework tables.

## Organization, people and access

```mermaid
erDiagram
    departments {
        uuid id PK
        uuid parent_id FK "nullable, self (tree)"
        uuid manager_employee_id FK "nullable"
        string code UK
        string name_ar
        string name_en "nullable"
        bool is_active
    }
    job_titles {
        uuid id PK
        string name_ar UK
        string name_en "nullable"
        bool is_active
    }
    employees {
        uuid id PK
        string employee_number UK
        string fingerprint_id UK "nullable"
        string full_name_ar
        string full_name_en "nullable"
        string gender "male | female"
        date date_of_birth "nullable"
        string national_id_number UK "nullable"
        string phone "nullable"
        string email UK "nullable, synced to users.email"
        text address "nullable"
        string photo_path "nullable"
        uuid department_id FK
        uuid job_title_id FK
        date hire_date
        string employment_type "permanent | fixed_term | part_time | trainee"
        string status "active | terminated"
        date terminated_at "nullable"
        text termination_reason "nullable"
        timestamp deleted_at "soft delete"
    }
    employee_job_history {
        uuid id PK
        uuid employee_id FK
        uuid department_id FK
        uuid job_title_id FK
        date started_on
        date ended_on "nullable = current"
        uuid changed_by_user_id FK "nullable"
    }
    contracts {
        uuid id PK
        decimal salary "IQD, nullable; employee + HR only (F6)"
        uuid employee_id FK
        string type "= employment type"
        date starts_on
        date ends_on "nullable (required for fixed_term, trainee)"
        string file_path "nullable"
        string file_original_name "nullable"
        text notes "nullable"
        uuid created_by_user_id FK "nullable"
        timestamp deleted_at "soft delete"
    }
    users {
        uuid id PK
        timestamptz password_changed_at "nullable; signed links issued before it die (L-A3)"
        string email "lower-cased; unique ignoring case (G-24)"
        uuid employee_id FK "nullable, unique"
        string name
        string email UK "nullable"
        string password
        bool must_change_password
        bool is_active
        timestamp last_login_at "nullable"
    }
    roles {
        bigint id PK
        string name "7 roles"
        string guard_name
    }
    permissions {
        bigint id PK
        string name "15 permissions"
        string guard_name
    }

    departments ||--o{ departments : "parent of"
    employees |o--o{ departments : "manages"
    departments ||--o{ employees : "has"
    job_titles ||--o{ employees : "held by"
    employees ||--o{ employee_job_history : "history"
    employees ||--o{ contracts : "has"
    employees |o--o| users : "login account"
    refresh_tokens {
        uuid id PK
        timestamp family_started_at "password login; session ends 90 days later (G-35)"
        uuid user_id FK
        uuid family_id "one family per login"
        string token_hash UK "sha256 only"
        timestamp last_used_at "nullable"
        timestamp rotated_at "nullable"
        timestamp revoked_at "nullable"
    }
    users ||--o{ refresh_tokens : "sessions"
    users }o--o{ roles : "model_has_roles"
    roles }o--o{ permissions : "role_has_permissions"
```

## Documents

```mermaid
erDiagram
    document_types {
        uuid id PK
        string name_ar UK
        string name_en "nullable"
        bool visible_to_manager
        bool is_financial "never visible to managers"
        bool has_expiry
        bool is_active
    }
    employee_documents {
        uuid id PK
        uuid employee_id FK
        uuid document_type_id FK
        string title "nullable"
        string file_path "private disk"
        string original_name
        string mime_type
        bigint size_bytes
        date expires_on "nullable"
        uuid uploaded_by_user_id FK "nullable"
        timestamp deleted_at "soft delete"
    }
    employees ||--o{ employee_documents : "has"
    document_types ||--o{ employee_documents : "classifies"
```

## Work calendar

```mermaid
erDiagram
    work_schedules {
        uuid id PK
        string name_ar UK
        string name_en "nullable"
        bool is_active
    }
    work_schedule_versions {
        uuid id PK
        uuid work_schedule_id FK
        date effective_from "unique per schedule"
    }
    work_schedule_days {
        uuid id PK
        uuid work_schedule_version_id FK
        smallint weekday "0 = Sun ... 6 = Sat"
        time starts_at
        time ends_at
        bool crosses_midnight "night shift"
    }
    schedule_assignments {
        uuid id PK
        uuid work_schedule_id FK
        string scope "company | department | employee"
        uuid department_id FK "nullable"
        uuid employee_id FK "nullable"
        date effective_from
        date effective_to "nullable = open-ended"
    }
    schedule_overrides {
        uuid id PK
        string approval_status "pending|approved"
        uuid deletion_requested_by_user_id FK "pending deletion (2nd person)"
        timestamptz deletion_requested_at
        jsonb pending_changes "proposed edit; the row keeps applying"
        uuid pending_changes_requested_by_user_id FK
        timestamptz pending_changes_requested_at
        uuid work_schedule_id FK
        string name_ar
        string name_en "nullable"
        date starts_on
        date ends_on
        bool applies_to_everyone
    }
    schedule_override_targets {
        uuid id PK
        uuid schedule_override_id FK
        uuid department_id FK "nullable (exactly one set)"
        uuid employee_id FK "nullable (exactly one set)"
    }
    holidays {
        uuid id PK
        string name_ar
        string name_en "nullable"
        date starts_on
        date ends_on
        bool repeats_yearly
    }
    work_schedules ||--o{ work_schedule_versions : "hours versioned by date"
    work_schedule_versions ||--o{ work_schedule_days : "hours per weekday"
    work_schedules ||--o{ schedule_assignments : "assigned via"
    work_schedules ||--o{ schedule_overrides : "used by"
    schedule_overrides ||--o{ schedule_override_targets : "targets"
```

Hours on a date come from the schedule **version** with the latest `effective_from` <= that date, so past dates keep
the hours that applied then. Schedule precedence for an employee on a date: **active override** > **employee** assignment > **department**
assignment > **company** assignment. Weekend days come from the `weekend_days` setting (default Friday).

## Approval workflow (Phase 2)

```mermaid
erDiagram
    approval_chains {
        uuid id PK
        string request_type UK "leave | administrative_need"
        string name_ar
        bool is_active
    }
    approval_chain_steps {
        uuid id PK
        uuid approval_chain_id FK
        smallint position
        string approver_kind "department_manager | role"
        string approver_role "nullable"
        smallint reminder_after_working_days "nullable"
        smallint escalate_after_working_days "nullable"
    }
    approval_instances {
        uuid id PK
        string subject_type "morph"
        uuid subject_id "morph"
        string request_type
        uuid requester_employee_id FK
        uuid submitted_by_user_id FK "real submitter (on behalf)"
        string status
        smallint current_position
    }
    approval_instance_steps {
        uuid id PK
        uuid approval_instance_id FK
        smallint position "snapshot of the chain step"
        string status "waiting | pending | approved | rejected | skipped"
        uuid assigned_employee_id FK "resolved manager"
        string assigned_role "resolved role"
        timestamptz remind_at
        timestamptz escalate_at
        uuid decided_by_user_id FK
        uuid on_behalf_of_employee_id FK "delegation"
    }
    approval_events {
        uuid id PK
        uuid approval_instance_id FK
        string type "timeline, append-only"
        timestamptz occurred_at
    }
    delegations {
        uuid id PK
        uuid delegator_employee_id FK
        uuid delegate_employee_id FK
        date starts_on
        date ends_on
        timestamptz revoked_at "nullable"
    }
    approval_chains ||--o{ approval_chain_steps : "template steps"
    approval_chains ||--o{ approval_instances : "used by"
    approval_instances ||--o{ approval_instance_steps : "snapshot"
    approval_instances ||--o{ approval_events : "timeline"
```

## Leave (Phase 2)

```mermaid
erDiagram
    leave_types {
        uuid id PK
        string code UK "annual | sick | unpaid | maternity | hourly | custom"
        string unit "days | minutes"
        string counting "working_days | calendar_days"
        string balance_mode "accrual_monthly | annual_grant | monthly_quota | none"
        decimal carry_over_max "nullable"
        bool attachment_restricted "managers can't open"
    }
    leave_entitlement_defaults {
        uuid id PK
        uuid leave_type_id FK
        string employment_type
        decimal amount
    }
    employee_leave_entitlements {
        uuid id PK
        uuid employee_id FK
        uuid leave_type_id FK
        decimal amount
        date effective_from
    }
    leave_balance_entries {
        uuid id PK
        uuid employee_id FK
        uuid leave_type_id FK
        smallint year
        smallint month "nullable"
        string kind "opening | accrual | grant | carry_over | forfeit | adjustment | refund"
        decimal amount "signed, append-only"
    }
    leave_requests {
        uuid id PK
        uuid employee_id FK
        uuid leave_type_id FK
        date starts_on
        date ends_on
        string day_part
        time starts_at "hourly"
        decimal amount
        string status
    }
    leave_request_days {
        uuid id PK
        uuid leave_request_id FK
        date date
        string part
        decimal amount
        bool is_active "no double booking"
    }
    leave_types ||--o{ leave_entitlement_defaults : "per employment type"
    leave_types ||--o{ employee_leave_entitlements : "overrides"
    leave_types ||--o{ leave_requests : "type"
    leave_requests ||--o{ leave_request_days : "counted days"
    leave_requests ||--o{ leave_balance_entries : "refunds"
```

## Requests and notifications (Phase 2)

```mermaid
erDiagram
    request_attachments {
        uuid id PK
        string attachable_type "morph"
        uuid attachable_id "morph"
        string file_path "private disk"
        bool restricted "medical: managers can't open"
        uuid employee_document_id FK "copy on approval (D5)"
    }
    administrative_needs {
        uuid id PK
        uuid employee_id FK
        string title
        text description
        string status
    }
    fault_reports {
        uuid id PK
        uuid reporter_employee_id FK
        uuid department_id FK
        string item_text
        string status "open | in_progress | resolved | closed_not_fault"
    }
    fault_report_status_changes {
        uuid id PK
        uuid fault_report_id FK
        string to_status
    }
    notifications {
        uuid id PK
        string notifiable_type "morph"
        uuid notifiable_id "morph"
        jsonb data
        timestamp read_at "nullable"
    }
    fault_reports ||--o{ fault_report_status_changes : "history"
```

`users.locale` (default `ar`) stores each account's language for emails and notifications (E7).

## Store and custody (Phase 4)

`stock_movements` is append-only (database triggers). `store_items.current_stock` is a cached balance changed only by
the StockLedger together with a movement, and can never go below zero (CHECK). Custody is opened only by a handover
line of a returnable item; a write-off decided on a damaged return links to that return.

```mermaid
erDiagram
    store_categories ||--o{ store_items : groups
    store_items ||--o{ store_item_units : "serial units"
    store_items ||--o{ stock_movements : ledger
    store_items ||--o{ item_request_lines : requested
    item_requests ||--|{ item_request_lines : lines
    employees ||--o{ item_requests : requests
    departments ||--o{ item_requests : "shared for"
    item_requests ||--o{ handovers : "handed over by"
    handovers ||--|{ handover_lines : lines
    store_items ||--o{ handover_lines : item
    store_item_units ||--o{ handover_lines : unit
    stock_movements ||--o| handover_lines : "stock out"
    handover_lines ||--o| custody_records : opens
    employees ||--o{ custody_records : "personal holder"
    departments ||--o{ custody_records : "shared holder"
    custody_records ||--o{ custody_returns : returns
    custody_records ||--o{ custody_write_offs : "write-offs"
    custody_returns ||--o| custody_write_offs : "damaged decided"
    custody_records ||--o{ handovers : "transferred from"
    departments ||--o| department_custody_followers : "follow-up person"
    inventory_count_schedules ||--o{ inventory_counts : opens
    departments ||--o{ inventory_counts : counted
    inventory_counts ||--|{ inventory_count_lines : lines
    custody_records ||--o{ inventory_count_lines : counted
    custody_records ||--o{ fault_reports : "fault on"

    store_items {
        uuid id PK
        uuid category_id FK
        string unit "piece|box|pack|ream|set|kg|litre|metre"
        string kind "consumable|returnable"
        bool track_serials
        decimal min_stock
        decimal current_stock "CHECK >= 0"
        bool below_min_alerted
    }
    stock_movements {
        uuid id PK
        uuid item_id FK
        string type "receipt|handover|return|adjustment_in|adjustment_out|write_off"
        smallint direction "+1|-1"
        decimal quantity
        decimal balance_after
        text reason
    }
    item_requests {
        uuid id PK
        string number UK "IR-YYYY-NNNN (G-36)"
        uuid employee_id FK
        uuid for_department_id FK "null = personal"
        string status
    }
    item_request_lines {
        uuid id PK
        decimal quantity_requested
        decimal quantity_approved "lowered by Administration"
        decimal quantity_handed_over
    }
    handovers {
        uuid id PK
        string number "HO-YYYY-NNNN"
        uuid item_request_id FK "null = direct"
        string recipient_type "employee|department"
        uuid received_by_employee_id FK
        timestamptz acknowledged_at
    }
    custody_records {
        uuid id PK
        string holder_type "employee|department"
        decimal quantity
        string status "open|returned|written_off|transferred"
    }
    custody_returns {
        uuid id PK
        string condition "good|damaged|lost"
        string decision "repaired|written_off"
    }
    custody_write_offs {
        uuid id PK
        uuid custody_record_id FK "null = from stock"
        uuid custody_return_id FK "unique"
        text reason
    }
    inventory_counts {
        uuid id PK
        uuid department_id FK "one open per department"
        date due_on
        string status "open|submitted|reviewed"
    }
```

## Complaints (Phase 5)

Never deleted or truncated (database triggers); the history tables are append-only; the level can only be raised
(never below the forced minimum); a closed complaint is frozen. Subject, description, messages, closing note and
attachment names are encrypted (APP_KEY); attachment files are encrypted on disk. Complaints never enter
`audit_logs`; every access goes to `complaint_access_logs` (metadata only).

```mermaid
erDiagram
    employees ||--o{ complaints : files
    departments ||--o{ complaints : "routing (frozen)"
    complaints ||--o| complaints : "references (CP3)"
    complaints ||--|{ complaint_parties : accuses
    employees ||--o{ complaint_parties : accused
    departments ||--o{ complaint_parties : accused
    complaints ||--o{ complaint_level_changes : history
    complaints ||--o{ complaint_assignments : handlers
    complaints ||--o{ complaint_messages : messages
    complaints ||--o{ complaint_attachments : files
    complaint_messages ||--o{ complaint_attachments : "attached to"
    complaints ||--o{ complaint_access_logs : "access log"
    complaints ||--o{ complaint_disclosures : "disclosed to"
    users ||--o{ complaint_delegations : "CEO / owner delegates"

    complaints {
        uuid id PK
        string number "CMP-YYYY-NNNN"
        string level "normal|confidential|very_confidential|owner"
        string minimum_level "forced by the accused"
        string channel "department_manager|administration|ceo|owner"
        string status "open|in_progress|closed"
        text subject "encrypted"
        text description "encrypted"
        uuid handler_user_id FK
        timestamptz due_at "10 working days"
        timestamptz escalated_at
        text closing_note "encrypted"
    }
    complaint_parties {
        uuid id PK
        string party_type "employee|department"
        string forced_level
        string forced_reason
    }
    complaint_messages {
        uuid id PK
        string audience "shared|internal"
        text body "encrypted"
    }
    complaint_access_logs {
        uuid id PK
        uuid complaint_id FK "null only for delegation_granted / delegation_revoked (G-19)"
        uuid user_id FK
        string action
        jsonb meta "never content"
    }
    complaint_delegations {
        uuid id PK
        string kind "grant|revocation; append-only (G-19)"
        uuid revokes_delegation_id FK "UK; the grant a revocation revokes"
        text reason "encrypted (complaints key)"
        string channel "ceo|owner"
        date starts_on
        date ends_on
        timestamptz revoked_at
    }
```

## Evaluations and department reports (Phase 6)

A cycle per month (opened on the 1st of the next month); one form per eligible employee; grades 1–5 per criterion
(criteria snapshotted per cycle). A department is complete when both its evaluations and its report are submitted.

```mermaid
erDiagram
    performance_cycles ||--o{ department_cycles : departments
    performance_cycles ||--o{ employee_evaluations : forms
    performance_cycles ||--o{ department_reports : reports
    departments ||--o{ department_cycles : progress
    employees ||--o{ employee_evaluations : evaluated
    employees ||--o{ employee_evaluations : evaluator
    employee_evaluations ||--|{ employee_evaluation_scores : grades
    evaluation_criteria ||--o{ employee_evaluation_scores : criterion
    employees ||--o{ annual_evaluation_summaries : "year-end"
    users ||--o{ push_subscriptions : "web push"

    performance_cycles {
        uuid id PK
        smallint year
        smallint month
        date deadline_on "working day 3"
        date escalation_on
        jsonb criteria_snapshot
    }
    department_cycles {
        uuid id PK
        int evaluations_total
        int evaluations_submitted
        timestamptz report_submitted_at
        timestamptz completed_at
        bool is_late
    }
    employee_evaluations {
        uuid id PK
        string status "draft|submitted|acknowledged|excluded"
        jsonb attendance_snapshot
        text employee_comment
        bool is_objection
        text hr_response
    }
    employee_evaluation_scores {
        uuid id PK
        smallint grade "1-5"
    }
    department_reports {
        uuid id PK
        jsonb data "compiled sections"
        text manager_notes
        string status "draft|submitted"
    }
```

## Letters, contract renewals, circulars and memos (Phase 7)

```mermaid
erDiagram
    letter_templates ||--o{ thank_you_letters : template
    employees ||--o{ thank_you_letters : receives
    employees ||--o{ warnings : "warned"
    contracts ||--o| contract_renewal_cases : "renewal case"
    employee_documents ||--o| thank_you_letters : archived
    employee_documents ||--o| warnings : archived
    employee_documents ||--o| contract_renewal_cases : "letter archived"
    circulars ||--|{ circular_recipients : recipients
    employees ||--o{ circular_recipients : receives
    employees ||--o{ memos : submits
    memos ||--o| leave_requests : "leave memo -> approved leave"
    memos ||--o| issues : "problem memo -> issue"
    issues ||--o{ issue_status_changes : history

    thank_you_letters {
        uuid id PK
        string number "TL-YYYY-NNNN at issue"
        string status "draft|issued|cancelled"
        text body "frozen at issue"
        timestamptz acknowledged_at
    }
    warnings {
        uuid id PK
        string number "WR-YYYY-NNNN at approval"
        string source "manager|hr"
        string status
        date response_due_on "recorded + 3 working days"
        string proposed_level "note|warning|final_warning"
        string decision "approved|rejected"
    }
    contract_renewal_cases {
        uuid id PK
        decimal proposed_salary "IQD; HR + the case decider only (M-6)"
        date ends_on
        date decision_due_on "alert + 5 working days"
        string hr_recommendation "renew|not_renew"
        string decision "renew|not_renew"
    }
    circulars {
        uuid id PK
        string number "CR-YYYY-NNNN"
        string scope "department|department_heads|all_employees|departments"
        bool requires_acknowledgment
    }
    circular_recipients {
        uuid id PK
        timestamptz read_at
        timestamptz acknowledged_at
    }
    memos {
        uuid id PK
        string number "MM-YYYY-NNNN"
        string type "leave|problem"
        string status "pending|converted|rejected|cancelled"
    }
```

## Role model v2: executive seats and termination requests (Phase 9)

`executive_seats` mirrors who holds the `ceo` / `deputy_ceo` roles (database trigger on `model_has_roles`): one row per
seat, one seat per account and per employee, so there is at most one CEO and one Deputy CEO and never the same person.
A protected account holder's termination waits in `employee_termination_requests` until the CEO or the Deputy CEO
approves it.

```mermaid
erDiagram
    users ||--o| executive_seats : "holds a seat"
    employees ||--o| executive_seats : "seat person"
    employees ||--o{ employee_termination_requests : "termination of"
    users ||--o{ employee_termination_requests : "requested / decided by"

    executive_seats {
        string seat PK "ceo | deputy_ceo"
        uuid user_uuid UK
        uuid employee_id UK
        timestamptz assigned_at
    }
    employee_termination_requests {
        uuid id PK
        uuid employee_id FK "one pending per employee"
        date terminated_at
        text termination_reason
        string status "pending|approved|rejected|cancelled"
        uuid decided_by_user_id FK
    }
```


## Exports (Phase 10)

```mermaid
erDiagram
    users ||--o{ exports : requests
    exports {
        uuid id PK
        uuid user_id FK
        string list_key "list or report key"
        string format "xlsx|pdf"
        jsonb filters "the list's validated filters"
        string status "queued|running|done|failed|expired"
        int row_count
        string file_path "private disk; deleted after 24 h"
        bigint file_size
        string error_code "forbidden|invalid_filters|row_limit_exceeded|timeout|internal"
        timestamptz finished_at
        timestamptz expires_at
    }
```

Database guards added in Phase 10: `complaint_delegations` refuses UPDATE / DELETE / TRUNCATE, a new owner-channel grant,
and a revocation that doesn't copy its grant or isn't made by its delegator; `users` and `employees` have unique
`lower(email)` indexes.


## Custody clearance (Phase 11)

```mermaid
erDiagram
    employees ||--o{ clearances : "cleared at termination"
    clearances ||--o{ clearance_items : has
    clearances ||--o{ clearance_certificates : issues
    clearance_certificates ||--o| clearance_certificates : supersedes
    employee_documents ||--o| clearance_certificates : archives
    clearances {
        uuid id PK
        uuid employee_id FK
        date terminated_at "UK with employee_id (rehire-safe)"
        string status "open|complete|reopened"
        timestamptz opened_at
        timestamptz completed_at
        uuid completed_by_user_id FK
        timestamptz last_reminded_at
    }
    clearance_items {
        uuid id PK
        uuid clearance_id FK
        string kind "custody_record|item_request|leave_request|administrative_need|fingerprint_correction|memo|schedule_override|delegation|custody_follower|evaluation_as_evaluator|manual"
        string title "manual items"
        string subject_type
        uuid subject_id
        string status "pending|done|written_off|not_applicable"
        uuid resolved_by_user_id FK
        timestamptz resolved_at
        text note
    }
    clearance_certificates {
        uuid id PK
        uuid clearance_id FK
        uuid document_id FK
        timestamptz issued_at
        uuid issued_by_user_id FK
        uuid supersedes_id FK "UK"
    }
```

The three tables refuse DELETE and TRUNCATE (records are never deleted).

## Store workbook import (2026-11-23)

```mermaid
erDiagram
    users ||--o{ store_imports : uploads
    store_imports ||--o{ store_import_rows : previews
    store_imports ||--o{ handovers : "imported handovers"
    store_imports ||--o{ stock_movements : "imported movements"
    store_imports ||--o{ custody_import_disputes : disputed
    custody_import_disputes ||--o{ custody_import_dispute_lines : covers
    custody_records ||--o{ custody_import_dispute_lines : disputed
    store_imports {
        uuid id PK
        uuid uploaded_by_user_id FK
        string template "store | rooms"
        string file_name
        string file_path "nullable (private; null once applied / expired)"
        string status "processing | preview_ready | applied | failed | expired"
        boolean update_details
        jsonb summary "nullable"
        timestamptz expires_at "nullable"
        timestamptz applied_at "nullable"
    }
    store_import_rows {
        uuid id PK
        uuid store_import_id FK
        string sheet "items | handovers | sheet index (rooms)"
        int row "Excel row"
        string status "ok | skipped | error | warning | needs_choice"
        jsonb data
        jsonb messages "nullable"
        jsonb candidates "nullable"
        jsonb choice "nullable"
    }
    custody_import_disputes {
        uuid id PK
        uuid store_import_id FK
        uuid submitted_by_user_id FK
        uuid employee_id FK "nullable"
        uuid department_id FK "nullable"
        text reason
        string status "pending | rejected | upheld"
        uuid decided_by_user_id FK "nullable"
        text decision_note "nullable"
    }
```

`handovers` gain `store_import_id`, `acknowledged_on_paper`; `stock_movements` gain `store_import_id`, `occurred_on`
(the file's date).

## Rooms (2026-11-23)

```mermaid
erDiagram
    departments ||--o{ rooms : has
    employees |o--o{ rooms : "responsible (nullable)"
    rooms |o--o{ custody_records : holds
    rooms |o--o{ handovers : "to a room"
    rooms |o--o{ employees : "sits in (nullable)"
    rooms |o--o{ inventory_counts : counted
    rooms |o--o{ inventory_count_schedules : scheduled
    rooms {
        uuid id PK
        uuid department_id FK
        string name_ar
        string name_en "nullable"
        string code "nullable, unique"
        boolean general "meeting room, kitchen (HR's department)"
        uuid responsible_employee_id FK "nullable: department follower / head"
        boolean is_active
    }
```

Added columns: `custody_records.room_id / condition (new | used | damaged) / serial / notes`; `handovers.kind (store |
registration) / room_id`; `employees.room_id`; `inventory_counts.room_id / signed_by_employee_id / signed_at`;
`inventory_count_schedules.room_id`. One open count per room (and one open room-less count per department); a count may
hold several lines per record (condition parts).

## Correspondence (2026-11-23)

```mermaid
erDiagram
    correspondence ||--o{ correspondence_assignees : assigned
    correspondence ||--o{ correspondence_concerns : "concerns (never see it)"
    correspondence ||--o{ correspondence_comments : has
    correspondence ||--o{ correspondence_attachments : has
    correspondence ||--o{ correspondence_status_events : history
    correspondence |o--o{ correspondence : "in reply to"
    correspondence {
        uuid id PK
        string direction "incoming | outgoing"
        string number "IN-YYYY-NNNN / OUT-YYYY-NNNN, unique"
        smallint year
        string external_reference "nullable"
        date letter_date
        date registered_on
        string counterparty
        string subject
        text summary "nullable"
        boolean is_confidential
        string status "registered | assigned | in_progress | closed"
        date due_on "nullable"
        uuid in_reply_to_id FK "nullable"
    }
    correspondence_assignees {
        uuid id PK
        uuid correspondence_id FK
        uuid user_id FK
        timestamptz assigned_at
        timestamptz removed_at "nullable (access ends)"
    }
```

Nothing in these tables can be deleted (DELETE and TRUNCATE triggers).

## Recruitment and training (2026-11-23)

```mermaid
erDiagram
    departments ||--o{ candidates : hiring
    candidates ||--o{ candidate_notes : has
    candidates ||--o{ candidate_stage_events : history
    candidates |o--o| employees : "converted to"
    employees ||--o{ trainings : has
    trainings |o--o| employee_documents : "approved certificate"
    candidates {
        uuid id PK
        string full_name "nullable (purged)"
        string phone "nullable (purged)"
        string email "nullable (purged)"
        string cv_path "nullable (PDF; purged)"
        uuid department_id FK
        uuid job_title_id FK "nullable"
        string source "referral | advert | other"
        string stage "new | interview | accepted | rejected"
        string rejection_reason "nullable (category)"
        uuid converted_employee_id FK "nullable, unique"
        timestamptz purge_after "nullable (rejection + 6 months)"
    }
    trainings {
        uuid id PK
        uuid employee_id FK
        string course_name
        string provider
        date starts_on
        date ends_on
        decimal hours
        string status "under_review | approved | rejected | withdrawn"
        text rejection_reason "nullable"
        uuid certificate_document_id FK "nullable"
    }
```

## System

```mermaid
erDiagram
    settings {
        string key PK
        jsonb value
        uuid updated_by_user_id FK "nullable"
    }
    audit_logs {
        uuid id PK
        timestamptz occurred_at
        uuid actor_user_id "nullable"
        string action
        string subject_type "nullable"
        uuid subject_id "nullable"
        jsonb old_values "nullable"
        jsonb new_values "nullable"
        jsonb meta "nullable"
        string ip_address "nullable"
        text user_agent "nullable"
    }
```

`audit_logs` is **append-only**: a PostgreSQL trigger rejects every `UPDATE`, `DELETE` and `TRUNCATE`.

Framework tables (no business relationships): `password_reset_tokens`, `sessions`, `personal_access_tokens`
(UUID morph), `model_has_roles` / `model_has_permissions` (UUID morph key), `role_has_permissions`,
`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`.
