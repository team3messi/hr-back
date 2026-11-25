# Entity-relationship diagrams

Generated from the actual database schema (all migrations applied, including later `Schema::table` changes) and the
models of `src/Modules/*`. Key columns only: primary keys, foreign keys, single-column unique keys (UK), status / kind
columns and flags. Cardinality comes from the foreign keys: `||` required, `|o` optional, `o{` many, `o|` at most one
(unique foreign key). Columns that only record who did something (`*_by_user_id`, `actor_user_id`, …) are listed but
not drawn. Tables of another module appear as a stub (`id` only). Polymorphic links (approval `subject_type` /
`subject_id`, audit subjects, attachments) have no foreign key and are not drawn. The Dashboard module has no tables.

## 1. Overview

An arrow reads "is referenced by" (the target module holds foreign keys to the source). Dashed arrows: requests that
run through the approval engine (polymorphic subject).

```mermaid
flowchart LR
    Calendar --> Attendance
    Custody --> Employees
    Custody --> Requests
    Custody --> Store
    Documents --> Clearance
    Documents --> Contracts
    Documents --> Leave
    Documents --> Letters
    Documents --> Requests
    Documents --> Training
    Employees --> Attendance
    Employees --> Calendar
    Employees --> Circulars
    Employees --> Clearance
    Employees --> Complaints
    Employees --> Contracts
    Employees --> Correspondence
    Employees --> Custody
    Employees --> DepartmentReports
    Employees --> Documents
    Employees --> Identity
    Employees --> Leave
    Employees --> Letters
    Employees --> Memos
    Employees --> Organization
    Employees --> Performance
    Employees --> Recruitment
    Employees --> Requests
    Employees --> Store
    Employees --> Training
    Employees --> Workflow
    Identity --> Complaints
    Identity --> Correspondence
    Identity --> Exports
    Identity --> HrImports
    Identity --> Notifications
    Leave --> Memos
    Organization --> Calendar
    Organization --> Circulars
    Organization --> Complaints
    Organization --> Custody
    Organization --> DepartmentReports
    Organization --> Employees
    Organization --> Performance
    Organization --> Recruitment
    Organization --> Requests
    Organization --> Store
    Organization --> Workflow
    Performance --> DepartmentReports
    Store --> Custody
    Workflow -.-> Leave
    Workflow -.-> Requests
    Workflow -.-> Attendance
    Workflow -.-> Store
    Workflow -.-> Memos
```

## 2. Modules

### 2.1 Organization

The department tree and job titles.

```mermaid
erDiagram
    departments {
        uuid id PK
        uuid parent_id FK
        uuid manager_employee_id FK
        string code UK
        string name_ar
        bool is_active
        bool is_admin_hr
    }
    job_titles {
        uuid id PK
        string name_ar UK
        bool is_active
    }
    employees {
        uuid id PK
    }
    employees |o--o{ departments : "manager_employee_id"
    departments |o--o{ departments : "parent_id"
```

### 2.2 Identity

Login accounts, tokens, two-person password resets, the executive seats and the default permissions removed from a
role (V26).

```mermaid
erDiagram
    executive_seats {
        string seat PK
        uuid user_uuid FK,UK
        uuid employee_id FK,UK
    }
    password_reset_requests {
        uuid id PK
        uuid user_id FK
        uuid requested_by_user_id FK
        string status
        uuid decided_by_user_id FK
        string kind
    }
    refresh_tokens {
        uuid id PK
        uuid user_id FK
        string token_hash UK
    }
    role_permission_removals {
        uuid id PK
        string role_name
        string permission_name
        uuid removed_by_user_id FK
    }
    users {
        uuid id PK
        uuid employee_id FK,UK
        string email UK
        bool must_change_password
        bool is_active
    }
    employees {
        uuid id PK
    }
    employees ||--o| executive_seats : "employee_id"
    users ||--o{ password_reset_requests : "user_id"
    users ||--o{ refresh_tokens : "user_id"
    employees |o--o| users : "employee_id"
```

### 2.3 Employees

The employee record, job history, contracts and protected terminations.

```mermaid
erDiagram
    contracts {
        uuid id PK
        uuid employee_id FK
        string type
        uuid created_by_user_id FK
    }
    employee_job_history {
        uuid id PK
        uuid employee_id FK
        uuid department_id FK
        uuid job_title_id FK
        uuid changed_by_user_id FK
        string employment_type
    }
    employee_termination_requests {
        uuid id PK
        uuid employee_id FK
        uuid requested_by_user_id FK
        string status
        uuid decided_by_user_id FK
    }
    employees {
        uuid id PK
        string employee_number UK
        string fingerprint_id UK
        string gender
        string national_id_number UK
        string email UK
        uuid department_id FK
        uuid job_title_id FK
        string employment_type
        string status
        uuid room_id FK
    }
    departments {
        uuid id PK
    }
    job_titles {
        uuid id PK
    }
    rooms {
        uuid id PK
    }
    employees ||--o{ contracts : "employee_id"
    departments ||--o{ employee_job_history : "department_id"
    employees ||--o{ employee_job_history : "employee_id"
    job_titles ||--o{ employee_job_history : "job_title_id"
    employees ||--o{ employee_termination_requests : "employee_id"
    departments ||--o{ employees : "department_id"
    job_titles ||--o{ employees : "job_title_id"
    rooms |o--o{ employees : "room_id"
```

### 2.4 Documents

Files in the employee record.

```mermaid
erDiagram
    document_types {
        uuid id PK
        string name_ar UK
        bool visible_to_manager
        bool is_financial
        bool has_expiry
        bool is_active
        string code UK
    }
    employee_documents {
        uuid id PK
        uuid employee_id FK
        uuid document_type_id FK
        string mime_type
        uuid uploaded_by_user_id FK
    }
    employees {
        uuid id PK
    }
    document_types ||--o{ employee_documents : "document_type_id"
    employees ||--o{ employee_documents : "employee_id"
```

### 2.5 Contracts

Contract renewal cases (contracts themselves live with Employees).

```mermaid
erDiagram
    contract_renewal_cases {
        uuid id PK
        uuid contract_id FK,UK
        uuid employee_id FK
        string status
        uuid recommended_by_user_id FK
        string decision
        uuid decided_by_user_id FK
        uuid informed_by_user_id FK
        uuid new_contract_id FK
        uuid letter_document_id FK
    }
    contracts {
        uuid id PK
    }
    employee_documents {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    contracts ||--o| contract_renewal_cases : "contract_id"
    employees ||--o{ contract_renewal_cases : "employee_id"
    employee_documents |o--o{ contract_renewal_cases : "letter_document_id"
    contracts |o--o{ contract_renewal_cases : "new_contract_id"
```

### 2.6 Calendar

Holidays, versioned work schedules, assignments and temporary overrides.

```mermaid
erDiagram
    holidays {
        uuid id PK
        string name_ar
        bool repeats_yearly
    }
    schedule_assignments {
        uuid id PK
        uuid work_schedule_id FK
        string scope
        uuid department_id FK
        uuid employee_id FK
    }
    schedule_override_targets {
        uuid id PK
        uuid schedule_override_id FK
        uuid department_id FK
        uuid employee_id FK
    }
    schedule_overrides {
        uuid id PK
        uuid work_schedule_id FK
        string name_ar
        bool applies_to_everyone
        string approval_status
        uuid requested_by_user_id FK
        uuid approved_by_user_id FK
        uuid deletion_requested_by_user_id FK
        uuid pending_changes_requested_by_user_id FK
    }
    work_schedule_days {
        uuid id PK
        bool crosses_midnight
        uuid work_schedule_version_id FK
    }
    work_schedule_versions {
        uuid id PK
        uuid work_schedule_id FK
    }
    work_schedules {
        uuid id PK
        string name_ar UK
        bool is_active
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    departments |o--o{ schedule_assignments : "department_id"
    employees |o--o{ schedule_assignments : "employee_id"
    work_schedules ||--o{ schedule_assignments : "work_schedule_id"
    departments |o--o{ schedule_override_targets : "department_id"
    employees |o--o{ schedule_override_targets : "employee_id"
    schedule_overrides ||--o{ schedule_override_targets : "schedule_override_id"
    work_schedules ||--o{ schedule_overrides : "work_schedule_id"
    work_schedule_versions ||--o{ work_schedule_days : "work_schedule_version_id"
    work_schedules ||--o{ work_schedule_versions : "work_schedule_id"
```

### 2.7 Attendance

Devices, punches, imports, computed days, lateness warnings and corrections.

```mermaid
erDiagram
    attendance_days {
        uuid id PK
        uuid employee_id FK
        string status
        bool is_excused
        uuid work_schedule_id FK
    }
    attendance_devices {
        uuid id PK
        string serial_number UK
        bool is_active
        uuid registered_by_user_id FK
        uuid allowed_ips_changed_by_user_id FK
        string approval_status
        uuid approved_by_user_id FK
    }
    attendance_import_batches {
        uuid id PK
        string format
        uuid imported_by_user_id FK
    }
    attendance_lateness_warnings {
        uuid id PK
        uuid employee_id FK
        int year
        int month
    }
    attendance_punches {
        uuid id PK
        uuid employee_id FK
        string source
        uuid device_id FK
        uuid import_batch_id FK
        uuid fingerprint_correction_id FK
        uuid created_by_user_id FK
        uuid voided_by_user_id FK
        uuid quarantine_released_by_user_id FK
    }
    fingerprint_corrections {
        uuid id PK
        uuid employee_id FK
        bool requested_out_next_day
        string status
        uuid submitted_by_user_id FK
    }
    employees {
        uuid id PK
    }
    work_schedules {
        uuid id PK
    }
    employees ||--o{ attendance_days : "employee_id"
    work_schedules |o--o{ attendance_days : "work_schedule_id"
    employees ||--o{ attendance_lateness_warnings : "employee_id"
    attendance_devices |o--o{ attendance_punches : "device_id"
    employees |o--o{ attendance_punches : "employee_id"
    fingerprint_corrections |o--o{ attendance_punches : "fingerprint_correction_id"
    attendance_import_batches |o--o{ attendance_punches : "import_batch_id"
    employees ||--o{ fingerprint_corrections : "employee_id"
```

### 2.8 Leave

Leave types, entitlements, the balance ledger and leave requests.

```mermaid
erDiagram
    employee_leave_entitlements {
        uuid id PK
        uuid employee_id FK
        uuid leave_type_id FK
        uuid created_by_user_id FK
    }
    leave_balance_entries {
        uuid id PK
        uuid employee_id FK
        uuid leave_type_id FK
        int year
        int month
        string kind
        uuid leave_request_id FK
        uuid created_by_user_id FK
    }
    leave_entitlement_defaults {
        uuid id PK
        uuid leave_type_id FK
        string employment_type
        bool is_eligible
    }
    leave_request_days {
        uuid id PK
        uuid leave_request_id FK
        uuid employee_id FK
        uuid leave_type_id FK
        int year
        int month
        string part
        bool is_active
    }
    leave_requests {
        uuid id PK
        uuid employee_id FK
        uuid leave_type_id FK
        string status
        uuid submitted_by_user_id FK
        bool recorded_by_hr
    }
    leave_types {
        uuid id PK
        string code UK
        string name_ar UK
        string unit
        bool allows_half_day
        string gender
        uuid attachment_document_type_id FK
        bool attachment_restricted
        bool same_day_only
        bool start_after_today
        bool is_active
        bool is_system
    }
    document_types {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    employees ||--o{ employee_leave_entitlements : "employee_id"
    leave_types ||--o{ employee_leave_entitlements : "leave_type_id"
    employees ||--o{ leave_balance_entries : "employee_id"
    leave_requests |o--o{ leave_balance_entries : "leave_request_id"
    leave_types ||--o{ leave_balance_entries : "leave_type_id"
    leave_types ||--o{ leave_entitlement_defaults : "leave_type_id"
    employees ||--o{ leave_request_days : "employee_id"
    leave_requests ||--o{ leave_request_days : "leave_request_id"
    leave_types ||--o{ leave_request_days : "leave_type_id"
    employees ||--o{ leave_requests : "employee_id"
    leave_types ||--o{ leave_requests : "leave_type_id"
    document_types |o--o{ leave_types : "attachment_document_type_id"
```

### 2.9 Workflow

Approval chains, per-request instances and steps, the timeline and delegations.

```mermaid
erDiagram
    approval_chain_steps {
        uuid id PK
        uuid approval_chain_id FK
        string approver_kind
    }
    approval_chains {
        uuid id PK
        string request_type UK
        string name_ar
        bool is_active
    }
    approval_events {
        uuid id PK
        uuid approval_instance_id FK
        uuid approval_instance_step_id FK
        string type
    }
    approval_instance_steps {
        uuid id PK
        uuid approval_instance_id FK
        string approver_kind
        string status
        uuid assigned_employee_id FK
        uuid assigned_department_id FK
        uuid decided_by_user_id FK
        uuid on_behalf_of_employee_id FK
    }
    approval_instances {
        uuid id PK
        string subject_type
        string request_type
        uuid approval_chain_id FK
        uuid requester_employee_id FK
        uuid submitted_by_user_id FK
        string status
        uuid cancelled_by_user_id FK
    }
    delegations {
        uuid id PK
        uuid delegator_employee_id FK
        uuid delegate_employee_id FK
        uuid created_by_user_id FK
        uuid revoked_by_user_id FK
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    approval_chains ||--o{ approval_chain_steps : "approval_chain_id"
    approval_instances ||--o{ approval_events : "approval_instance_id"
    approval_instance_steps |o--o{ approval_events : "approval_instance_step_id"
    approval_instances ||--o{ approval_instance_steps : "approval_instance_id"
    departments |o--o{ approval_instance_steps : "assigned_department_id"
    employees |o--o{ approval_instance_steps : "assigned_employee_id"
    employees |o--o{ approval_instance_steps : "on_behalf_of_employee_id"
    approval_chains |o--o{ approval_instances : "approval_chain_id"
    employees ||--o{ approval_instances : "requester_employee_id"
    employees ||--o{ delegations : "delegate_employee_id"
    employees ||--o{ delegations : "delegator_employee_id"
```

### 2.10 Requests

Administrative needs, fault reports and request attachments.

```mermaid
erDiagram
    administrative_needs {
        uuid id PK
        uuid employee_id FK
        string status
        uuid completed_by_user_id FK
        uuid submitted_by_user_id FK
    }
    fault_report_status_changes {
        uuid id PK
        uuid fault_report_id FK
        string from_status
        string to_status
        uuid changed_by_user_id FK
    }
    fault_reports {
        uuid id PK
        uuid reporter_employee_id FK
        uuid reported_by_user_id FK
        uuid department_id FK
        string status
        uuid handled_by_user_id FK
        uuid custody_record_id FK
    }
    request_attachments {
        uuid id PK
        string attachable_type
        string mime_type
        bool restricted
        uuid uploaded_by_user_id FK
        uuid employee_document_id FK
    }
    custody_records {
        uuid id PK
    }
    departments {
        uuid id PK
    }
    employee_documents {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    employees ||--o{ administrative_needs : "employee_id"
    fault_reports ||--o{ fault_report_status_changes : "fault_report_id"
    custody_records |o--o{ fault_reports : "custody_record_id"
    departments ||--o{ fault_reports : "department_id"
    employees ||--o{ fault_reports : "reporter_employee_id"
    employee_documents |o--o{ request_attachments : "employee_document_id"
```

### 2.11 Memos

Memos and the issues tracked from them.

```mermaid
erDiagram
    issue_status_changes {
        uuid id PK
        uuid issue_id FK
        string from_status
        string to_status
        uuid changed_by_user_id FK
    }
    issues {
        uuid id PK
        string number UK
        uuid reporter_employee_id FK
        uuid memo_id FK
        string status
        uuid handled_by_user_id FK
    }
    memos {
        uuid id PK
        string number UK
        uuid employee_id FK
        uuid submitted_by_user_id FK
        string type
        uuid leave_type_id FK
        string status
        uuid converted_leave_request_id FK
        uuid converted_issue_id FK
    }
    employees {
        uuid id PK
    }
    leave_requests {
        uuid id PK
    }
    leave_types {
        uuid id PK
    }
    issues ||--o{ issue_status_changes : "issue_id"
    memos |o--o{ issues : "memo_id"
    employees ||--o{ issues : "reporter_employee_id"
    issues |o--o{ memos : "converted_issue_id"
    leave_requests |o--o{ memos : "converted_leave_request_id"
    employees ||--o{ memos : "employee_id"
    leave_types |o--o{ memos : "leave_type_id"
```

### 2.12 Store

Catalog, stock ledger, item requests, handovers and workbook imports.

```mermaid
erDiagram
    handover_lines {
        uuid id PK
        uuid handover_id FK
        uuid item_id FK
        uuid unit_id FK
        uuid stock_movement_id FK
    }
    handovers {
        uuid id PK
        string number UK
        uuid item_request_id FK
        string recipient_type
        uuid recipient_employee_id FK
        uuid recipient_department_id FK
        uuid received_by_employee_id FK
        uuid handed_over_by_user_id FK
        uuid acknowledged_by_user_id FK
        uuid transferred_from_custody_id FK
        uuid store_import_id FK
        bool acknowledged_on_paper
        string kind
        uuid room_id FK
    }
    item_request_lines {
        uuid id PK
        uuid item_request_id FK
        uuid item_id FK
    }
    item_requests {
        uuid id PK
        uuid employee_id FK
        uuid for_department_id FK
        string status
        uuid submitted_by_user_id FK
        string number UK
    }
    stock_movements {
        uuid id PK
        uuid item_id FK
        string type
        int direction
        uuid actor_user_id FK
        uuid item_request_id FK
        uuid handover_id FK
        uuid custody_record_id FK
        uuid inventory_count_id FK
        uuid unit_id FK
        uuid store_import_id FK
    }
    store_categories {
        uuid id PK
        string name_ar UK
        bool is_active
    }
    store_import_rows {
        uuid id PK
        uuid store_import_id FK
        string sheet
        string status
    }
    store_imports {
        uuid id PK
        uuid uploaded_by_user_id FK
        bool update_details
        string status
        string template
    }
    store_item_units {
        uuid id PK
        uuid item_id FK
        string status
    }
    store_items {
        uuid id PK
        uuid category_id FK
        string code UK
        string name_ar
        string unit
        string kind
        bool track_serials
        bool below_min_alerted
        bool is_active
    }
    custody_records {
        uuid id PK
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    inventory_counts {
        uuid id PK
    }
    rooms {
        uuid id PK
    }
    handovers ||--o{ handover_lines : "handover_id"
    store_items ||--o{ handover_lines : "item_id"
    stock_movements |o--o{ handover_lines : "stock_movement_id"
    store_item_units |o--o{ handover_lines : "unit_id"
    item_requests |o--o{ handovers : "item_request_id"
    employees ||--o{ handovers : "received_by_employee_id"
    departments |o--o{ handovers : "recipient_department_id"
    employees |o--o{ handovers : "recipient_employee_id"
    rooms |o--o{ handovers : "room_id"
    store_imports |o--o{ handovers : "store_import_id"
    custody_records |o--o{ handovers : "transferred_from_custody_id"
    store_items ||--o{ item_request_lines : "item_id"
    item_requests ||--o{ item_request_lines : "item_request_id"
    employees ||--o{ item_requests : "employee_id"
    departments |o--o{ item_requests : "for_department_id"
    custody_records |o--o{ stock_movements : "custody_record_id"
    handovers |o--o{ stock_movements : "handover_id"
    inventory_counts |o--o{ stock_movements : "inventory_count_id"
    store_items ||--o{ stock_movements : "item_id"
    item_requests |o--o{ stock_movements : "item_request_id"
    store_imports |o--o{ stock_movements : "store_import_id"
    store_item_units |o--o{ stock_movements : "unit_id"
    store_imports ||--o{ store_import_rows : "store_import_id"
    store_items ||--o{ store_item_units : "item_id"
    store_categories ||--o{ store_items : "category_id"
```

### 2.13 Custody

Custody records, rooms, returns, write-offs, counts and import disputes.

```mermaid
erDiagram
    custody_import_dispute_lines {
        uuid id PK
        uuid dispute_id FK
        uuid custody_record_id FK
        string action
    }
    custody_import_disputes {
        uuid id PK
        uuid store_import_id FK
        uuid submitted_by_user_id FK
        uuid employee_id FK
        uuid department_id FK
        string status
        uuid decided_by_user_id FK
    }
    custody_records {
        uuid id PK
        uuid item_id FK
        uuid unit_id FK
        string holder_type
        uuid holder_employee_id FK
        uuid holder_department_id FK
        uuid handover_line_id FK
        string status
        uuid closed_by_user_id FK
        uuid room_id FK
        string condition
    }
    custody_returns {
        uuid id PK
        uuid custody_record_id FK
        string condition
        uuid received_by_user_id FK
        uuid stock_movement_id FK
        string decision
        uuid decided_by_user_id FK
    }
    custody_write_offs {
        uuid id PK
        uuid custody_record_id FK
        uuid item_id FK
        uuid approved_by_user_id FK
        uuid stock_movement_id FK
        uuid custody_return_id FK,UK
    }
    department_custody_followers {
        uuid id PK
        uuid department_id FK,UK
        uuid employee_id FK
        uuid appointed_by_user_id FK
    }
    inventory_count_lines {
        uuid id PK
        uuid inventory_count_id FK
        uuid custody_record_id FK
        string condition
    }
    inventory_count_schedules {
        uuid id PK
        uuid department_id FK
        string frequency
        bool is_active
        uuid room_id FK
    }
    inventory_counts {
        uuid id PK
        uuid schedule_id FK
        uuid department_id FK
        string status
        uuid counted_by_employee_id FK
        uuid reviewed_by_user_id FK
        uuid room_id FK
        uuid signed_by_employee_id FK
    }
    rooms {
        uuid id PK
        uuid department_id FK
        string name_ar
        string code UK
        bool general
        uuid responsible_employee_id FK
        bool is_active
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    handover_lines {
        uuid id PK
    }
    stock_movements {
        uuid id PK
    }
    store_imports {
        uuid id PK
    }
    store_item_units {
        uuid id PK
    }
    store_items {
        uuid id PK
    }
    custody_records ||--o{ custody_import_dispute_lines : "custody_record_id"
    custody_import_disputes ||--o{ custody_import_dispute_lines : "dispute_id"
    departments |o--o{ custody_import_disputes : "department_id"
    employees |o--o{ custody_import_disputes : "employee_id"
    store_imports ||--o{ custody_import_disputes : "store_import_id"
    handover_lines ||--o{ custody_records : "handover_line_id"
    departments |o--o{ custody_records : "holder_department_id"
    employees |o--o{ custody_records : "holder_employee_id"
    store_items ||--o{ custody_records : "item_id"
    rooms |o--o{ custody_records : "room_id"
    store_item_units |o--o{ custody_records : "unit_id"
    custody_records ||--o{ custody_returns : "custody_record_id"
    stock_movements |o--o{ custody_returns : "stock_movement_id"
    custody_records |o--o{ custody_write_offs : "custody_record_id"
    custody_returns |o--o| custody_write_offs : "custody_return_id"
    store_items ||--o{ custody_write_offs : "item_id"
    stock_movements |o--o{ custody_write_offs : "stock_movement_id"
    departments ||--o| department_custody_followers : "department_id"
    employees ||--o{ department_custody_followers : "employee_id"
    custody_records ||--o{ inventory_count_lines : "custody_record_id"
    inventory_counts ||--o{ inventory_count_lines : "inventory_count_id"
    departments |o--o{ inventory_count_schedules : "department_id"
    rooms |o--o{ inventory_count_schedules : "room_id"
    employees |o--o{ inventory_counts : "counted_by_employee_id"
    departments ||--o{ inventory_counts : "department_id"
    rooms |o--o{ inventory_counts : "room_id"
    inventory_count_schedules |o--o{ inventory_counts : "schedule_id"
    employees |o--o{ inventory_counts : "signed_by_employee_id"
    departments ||--o{ rooms : "department_id"
    employees |o--o{ rooms : "responsible_employee_id"
```

### 2.14 Clearance

Clearance of a terminated employee's obligations and its certificates.

```mermaid
erDiagram
    clearance_certificates {
        uuid id PK
        uuid clearance_id FK
        uuid document_id FK
        uuid issued_by_user_id FK
        uuid supersedes_id FK,UK
    }
    clearance_items {
        uuid id PK
        uuid clearance_id FK
        string kind
        string subject_type
        string status
        uuid resolved_by_user_id FK
    }
    clearances {
        uuid id PK
        uuid employee_id FK
        string status
        uuid completed_by_user_id FK
    }
    employee_documents {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    clearances ||--o{ clearance_certificates : "clearance_id"
    employee_documents ||--o{ clearance_certificates : "document_id"
    clearance_certificates |o--o| clearance_certificates : "supersedes_id"
    clearances ||--o{ clearance_items : "clearance_id"
    employees ||--o{ clearances : "employee_id"
```

### 2.15 Complaints

Confidential complaints; append-only history and access log.

```mermaid
erDiagram
    complaint_access_logs {
        uuid id PK
        uuid complaint_id FK
        uuid user_id FK
        string action
    }
    complaint_assignments {
        uuid id PK
        uuid complaint_id FK
        uuid user_id FK
        uuid assigned_by_user_id FK
        string kind
    }
    complaint_attachments {
        uuid id PK
        uuid complaint_id FK
        uuid message_id FK
        uuid uploaded_by_user_id FK
        string mime_type
    }
    complaint_delegations {
        uuid id PK
        string channel
        uuid delegator_user_id FK
        uuid delegate_user_id FK
        uuid revoked_by_user_id FK
        string kind
        uuid revokes_delegation_id FK,UK
    }
    complaint_disclosures {
        uuid id PK
        uuid complaint_id FK
        uuid employee_id FK
        uuid disclosed_by_user_id FK
    }
    complaint_level_changes {
        uuid id PK
        uuid complaint_id FK
        uuid actor_user_id FK
    }
    complaint_messages {
        uuid id PK
        uuid complaint_id FK
        uuid author_user_id FK
    }
    complaint_parties {
        uuid id PK
        uuid complaint_id FK
        string party_type
        uuid employee_id FK
        uuid department_id FK
    }
    complaints {
        uuid id PK
        string number UK
        uuid complainant_employee_id FK
        uuid submitted_by_user_id FK
        uuid routing_department_id FK
        uuid related_complaint_id FK
        string level
        string channel
        string status
        uuid handler_user_id FK
        uuid escalated_to_user_id FK
        uuid closed_by_user_id FK
        uuid routing_manager_employee_id FK
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    users {
        uuid id PK
    }
    complaints |o--o{ complaint_access_logs : "complaint_id"
    users |o--o{ complaint_access_logs : "user_id"
    complaints ||--o{ complaint_assignments : "complaint_id"
    users ||--o{ complaint_assignments : "user_id"
    complaints ||--o{ complaint_attachments : "complaint_id"
    complaint_messages |o--o{ complaint_attachments : "message_id"
    complaint_delegations |o--o| complaint_delegations : "revokes_delegation_id"
    complaints ||--o{ complaint_disclosures : "complaint_id"
    employees ||--o{ complaint_disclosures : "employee_id"
    complaints ||--o{ complaint_level_changes : "complaint_id"
    complaints ||--o{ complaint_messages : "complaint_id"
    complaints ||--o{ complaint_parties : "complaint_id"
    departments |o--o{ complaint_parties : "department_id"
    employees |o--o{ complaint_parties : "employee_id"
    employees ||--o{ complaints : "complainant_employee_id"
    complaints |o--o{ complaints : "related_complaint_id"
    departments ||--o{ complaints : "routing_department_id"
    employees |o--o{ complaints : "routing_manager_employee_id"
```

### 2.16 Performance

Monthly evaluation cycles, forms, scores and yearly summaries.

```mermaid
erDiagram
    annual_evaluation_summaries {
        uuid id PK
        uuid employee_id FK
        int year
    }
    employee_evaluation_scores {
        uuid id PK
        uuid evaluation_id FK
        uuid criterion_id FK
        int grade
    }
    employee_evaluations {
        uuid id PK
        uuid cycle_id FK
        uuid employee_id FK
        uuid department_id FK
        uuid evaluator_employee_id FK
        bool evaluated_by_administration
        string status
        uuid submitted_by_user_id FK
        bool is_objection
        uuid hr_responded_by_user_id FK
        uuid reopened_by_user_id FK
    }
    evaluation_criteria {
        uuid id PK
        string code UK
        string name_ar
        bool is_active
    }
    performance_cycles {
        uuid id PK
        int year
        int month
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    employees ||--o{ annual_evaluation_summaries : "employee_id"
    evaluation_criteria ||--o{ employee_evaluation_scores : "criterion_id"
    employee_evaluations ||--o{ employee_evaluation_scores : "evaluation_id"
    performance_cycles ||--o{ employee_evaluations : "cycle_id"
    departments ||--o{ employee_evaluations : "department_id"
    employees ||--o{ employee_evaluations : "employee_id"
    employees |o--o{ employee_evaluations : "evaluator_employee_id"
```

### 2.17 DepartmentReports

Department duties per monthly cycle and the monthly department report.

```mermaid
erDiagram
    department_cycles {
        uuid id PK
        uuid cycle_id FK
        uuid department_id FK
        uuid manager_employee_id FK
        bool is_late
    }
    department_reports {
        uuid id PK
        uuid cycle_id FK
        uuid department_id FK
        string status
        uuid submitted_by_user_id FK
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    performance_cycles {
        uuid id PK
    }
    performance_cycles ||--o{ department_cycles : "cycle_id"
    departments ||--o{ department_cycles : "department_id"
    employees |o--o{ department_cycles : "manager_employee_id"
    performance_cycles ||--o{ department_reports : "cycle_id"
    departments ||--o{ department_reports : "department_id"
```

### 2.18 Circulars

Circulars and their frozen recipients.

```mermaid
erDiagram
    circular_recipients {
        uuid id PK
        uuid circular_id FK
        uuid employee_id FK
        uuid department_id FK
    }
    circulars {
        uuid id PK
        string number UK
        uuid author_user_id FK
        string scope
        uuid department_id FK
        bool requires_acknowledgment
        uuid withdrawn_by_user_id FK
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    circulars ||--o{ circular_recipients : "circular_id"
    departments |o--o{ circular_recipients : "department_id"
    employees ||--o{ circular_recipients : "employee_id"
    departments |o--o{ circulars : "department_id"
```

### 2.19 Letters

Letter templates, thank-you letters and warnings.

```mermaid
erDiagram
    letter_templates {
        uuid id PK
        string kind
        string name_ar
        bool is_active
        uuid updated_by_user_id FK
    }
    thank_you_letters {
        uuid id PK
        string number UK
        uuid employee_id FK
        uuid template_id FK
        string status
        uuid drafted_by_user_id FK
        uuid approved_by_user_id FK
        uuid acknowledged_by_user_id FK
        uuid employee_document_id FK
    }
    warnings {
        uuid id PK
        string number UK
        uuid employee_id FK
        string source
        uuid recommended_by_employee_id FK
        uuid created_by_user_id FK
        string status
        uuid recorded_by_user_id FK
        uuid proposed_by_user_id FK
        string decision
        uuid decided_by_user_id FK
        uuid informed_by_user_id FK
        uuid employee_document_id FK
        uuid dismissed_by_user_id FK
    }
    employee_documents {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    employee_documents |o--o{ thank_you_letters : "employee_document_id"
    employees ||--o{ thank_you_letters : "employee_id"
    letter_templates |o--o{ thank_you_letters : "template_id"
    employee_documents |o--o{ warnings : "employee_document_id"
    employees ||--o{ warnings : "employee_id"
    employees |o--o{ warnings : "recommended_by_employee_id"
```

### 2.20 Correspondence

Incoming / outgoing letters register (never deleted).

```mermaid
erDiagram
    correspondence {
        uuid id PK
        string direction
        string number UK
        int year
        bool is_confidential
        string status
        uuid in_reply_to_id FK
        uuid created_by_user_id FK
    }
    correspondence_assignees {
        uuid id PK
        uuid correspondence_id FK
        uuid user_id FK
        uuid assigned_by_user_id FK
        uuid removed_by_user_id FK
    }
    correspondence_attachments {
        uuid id PK
        uuid correspondence_id FK
        uuid uploaded_by_user_id FK
    }
    correspondence_comments {
        uuid id PK
        uuid correspondence_id FK
        uuid author_user_id FK
    }
    correspondence_concerns {
        uuid id PK
        uuid correspondence_id FK
        uuid employee_id FK
    }
    correspondence_status_events {
        uuid id PK
        uuid correspondence_id FK
        string from_status
        string to_status
        uuid actor_user_id FK
    }
    employees {
        uuid id PK
    }
    users {
        uuid id PK
    }
    correspondence |o--o{ correspondence : "in_reply_to_id"
    correspondence ||--o{ correspondence_assignees : "correspondence_id"
    users ||--o{ correspondence_assignees : "user_id"
    correspondence ||--o{ correspondence_attachments : "correspondence_id"
    correspondence ||--o{ correspondence_comments : "correspondence_id"
    correspondence ||--o{ correspondence_concerns : "correspondence_id"
    employees ||--o{ correspondence_concerns : "employee_id"
    correspondence ||--o{ correspondence_status_events : "correspondence_id"
```

### 2.21 Recruitment

Candidates, their notes and stage history.

```mermaid
erDiagram
    candidate_notes {
        uuid id PK
        uuid candidate_id FK
        uuid author_user_id FK
        string kind
    }
    candidate_stage_events {
        uuid id PK
        uuid candidate_id FK
        uuid actor_user_id FK
    }
    candidates {
        uuid id PK
        uuid department_id FK
        uuid job_title_id FK
        string source
        string stage
        uuid converted_employee_id FK,UK
        uuid created_by_user_id FK
    }
    departments {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    job_titles {
        uuid id PK
    }
    candidates ||--o{ candidate_notes : "candidate_id"
    candidates ||--o{ candidate_stage_events : "candidate_id"
    employees |o--o| candidates : "converted_employee_id"
    departments ||--o{ candidates : "department_id"
    job_titles |o--o{ candidates : "job_title_id"
```

### 2.22 Training

Trainings attended by employees.

```mermaid
erDiagram
    trainings {
        uuid id PK
        uuid employee_id FK
        string status
        uuid certificate_document_id FK
        uuid submitted_by_user_id FK
        uuid decided_by_user_id FK
    }
    employee_documents {
        uuid id PK
    }
    employees {
        uuid id PK
    }
    employee_documents |o--o{ trainings : "certificate_document_id"
    employees ||--o{ trainings : "employee_id"
```

### 2.23 Exports

Queued exports.

```mermaid
erDiagram
    exports {
        uuid id PK
        uuid user_id FK
        string list_key
        string format
        string status
    }
    users {
        uuid id PK
    }
    users ||--o{ exports : "user_id"
```

### 2.24 Notifications

In-app notifications and Web Push subscriptions.

```mermaid
erDiagram
    notifications {
        uuid id PK
        string type
        string notifiable_type
    }
    push_subscriptions {
        uuid id PK
        uuid user_id FK
        string endpoint_hash UK
    }
    users {
        uuid id PK
    }
    users ||--o{ push_subscriptions : "user_id"
```

### 2.25 Shared

Audit trail, settings and document number counters.

```mermaid
erDiagram
    audit_logs {
        uuid id PK
        string action
        string subject_type
    }
    document_counters {
        string key PK
    }
    settings {
        string key PK
        uuid updated_by_user_id FK
    }
```

### 2.26 HrImports

Go-live HR imports (V35): an uploaded workbook (employees, opening balances or contracts), its parsed rows with their
preview status, error messages, conflict and the uploader's choice. One row per sheet row (unique `hr_import_id` +
`row`).

```mermaid
erDiagram
    hr_imports {
        uuid id PK
        uuid uploaded_by_user_id FK
        string kind
        string status
        date as_of
    }
    hr_import_rows {
        uuid id PK
        uuid hr_import_id FK
        int row
        string status
        string choice
    }
    users {
        uuid id PK
    }
    users ||--o{ hr_imports : "uploaded_by_user_id"
    hr_imports ||--o{ hr_import_rows : "hr_import_id"
```

### System

Framework and package tables (Laravel cache, queue, sessions, migrations, Sanctum tokens; spatie/laravel-permission
roles and permissions): `migrations`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, `password_reset_tokens`, `personal_access_tokens`, `permissions`, `roles`, `model_has_permissions`, `model_has_roles`, `role_has_permissions`. `model_has_roles` carries triggers that keep
`executive_seats` in sync.

## 3. Database-level rules

- **Append-only** (UPDATE and DELETE refused by triggers, TRUNCATE refused): `audit_logs`, `stock_movements`,
  `leave_balance_entries`, `approval_events`, and every complaint history table (`complaint_access_logs`,
  `complaint_attachments`, `complaint_delegations`, `complaint_disclosures`, `complaint_level_changes`,
  `complaint_messages`, `complaint_parties`). `complaint_assignments` and `complaints` have guard triggers instead
  (no delete; restricted updates; the routing manager is frozen).
- **Never deleted** (DELETE and TRUNCATE refused): `clearances`, `clearance_items`, `clearance_certificates`,
  `correspondence` and its `_assignees`, `_concerns`, `_comments`, `_attachments`, `_status_events` tables.
- **Seat guards:** `users` (an executive seat holder keeps its employee link) and `model_has_roles` (syncs `executive_seats`).
- **Partial unique indexes:** one accrual per employee / type / month and one grant or opening per year
  (`leave_balance_entries`); one active leave day per employee, date and part (`leave_request_days`, hourly excepted);
  device / import punches unique per fingerprint and time (`attendance_punches`); one pending or approved correction
  per employee and day (`fingerprint_corrections`); one active template per kind (`letter_templates`); one pending
  termination request per employee and one pending password reset per user; case-insensitive unique emails
  (`users`, `employees`); one open count per department without a room and per room (`inventory_counts`); one
  current assignment per letter and user (`correspondence_assignees`, while `removed_at` is null).
- CHECK constraints keep stock and balances non-negative and require exactly one target where a row may point at
  one of several (e.g. `schedule_override_targets`).

## 4. All tables

| table | module | purpose |
|---|---|---|
| `administrative_needs` | Requests | Administrative need requests (approval chain) |
| `annual_evaluation_summaries` | Performance | Year-end summary per employee |
| `approval_chain_steps` | Workflow | Steps of an approval chain template |
| `approval_chains` | Workflow | Approval chain template per request type |
| `approval_events` | Workflow | Append-only timeline of a request |
| `approval_instance_steps` | Workflow | Snapshot of each chain step for one request, with approver and decision |
| `approval_instances` | Workflow | One request going through its approval chain |
| `attendance_days` | Attendance | Computed attendance of one employee on one date |
| `attendance_devices` | Attendance | Registered fingerprint devices |
| `attendance_import_batches` | Attendance | Uploaded attendance files and their results |
| `attendance_lateness_warnings` | Attendance | Monthly lateness warnings already sent |
| `attendance_punches` | Attendance | Punches from devices, imports or corrections (voided, never deleted) |
| `audit_logs` | Shared | Append-only audit trail |
| `cache` | System | Laravel cache store |
| `cache_locks` | System | Laravel cache locks |
| `candidate_notes` | Recruitment | Interview / general notes on a candidate |
| `candidate_stage_events` | Recruitment | Stage history of a candidate |
| `candidates` | Recruitment | Job candidates (no system account) |
| `circular_recipients` | Circulars | Recipients of a circular, frozen at publication, with acknowledgment |
| `circulars` | Circulars | Circulars (published, may be withdrawn) |
| `clearance_certificates` | Clearance | Issued clearance certificates |
| `clearance_items` | Clearance | Checklist lines of a clearance |
| `clearances` | Clearance | Clearance of a terminated employee's obligations |
| `complaint_access_logs` | Complaints | Append-only log of every read or action on a complaint |
| `complaint_assignments` | Complaints | Who handled a complaint over time |
| `complaint_attachments` | Complaints | Encrypted files of a complaint |
| `complaint_delegations` | Complaints | Append-only grants and revocations of complaint handling rights |
| `complaint_disclosures` | Complaints | Outcome disclosures to accused people after closing |
| `complaint_level_changes` | Complaints | History of a complaint's level and channel |
| `complaint_messages` | Complaints | Shared / internal messages on a complaint (encrypted) |
| `complaint_parties` | Complaints | Accused parties of a complaint (employee or department) |
| `complaints` | Complaints | Confidential complaints (encrypted content) |
| `contract_renewal_cases` | Contracts | Contract renewal cases: HR recommendation, then the decision |
| `contracts` | Employees | Employment contracts of an employee (never overlapping) |
| `correspondence` | Correspondence | Incoming / outgoing letters register |
| `correspondence_assignees` | Correspondence | Users a letter is assigned to (removal kept as history) |
| `correspondence_attachments` | Correspondence | Files of a letter (private disk) |
| `correspondence_comments` | Correspondence | Comments on a letter |
| `correspondence_concerns` | Correspondence | People a letter concerns (excluded from confidential letters) |
| `correspondence_status_events` | Correspondence | Status history of a letter |
| `custody_import_dispute_lines` | Custody | Custody records covered by a dispute |
| `custody_import_disputes` | Custody | Disputes of custody imported in someone's name |
| `custody_records` | Custody | Items in an employee's or a department's custody (room, condition) |
| `custody_returns` | Custody | Items given back to the store |
| `custody_write_offs` | Custody | Write-offs of custody |
| `delegations` | Workflow | A manager delegates approval steps to an employee for a date range |
| `department_custody_followers` | Custody | A department's custody follow-up person |
| `department_cycles` | DepartmentReports | A department's duties in a monthly cycle |
| `department_reports` | DepartmentReports | Monthly department reports |
| `departments` | Organization | Department tree (parent, manager, code, admin/HR flags) |
| `document_counters` | Shared | Yearly counters for document numbers (PREFIX-YYYY-NNNN) |
| `document_types` | Documents | Catalog of employee document types |
| `employee_documents` | Documents | Files in an employee record (private disk) |
| `employee_evaluation_scores` | Performance | Grade per criterion on an evaluation |
| `employee_evaluations` | Performance | Monthly evaluation form of one employee |
| `employee_job_history` | Employees | Periods of an employee in a department / job title / employment type |
| `employee_leave_entitlements` | Leave | Per-employee entitlement overrides |
| `employee_termination_requests` | Employees | Two-person termination of employees holding protected roles |
| `employees` | Employees | HR record of an employee (personal data, department, job title, status, room) |
| `evaluation_criteria` | Performance | Evaluation criteria |
| `executive_seats` | Identity | The single CEO / Deputy CEO seat holders, kept in sync with role assignments by triggers |
| `exports` | Exports | Requested exports (filters, status, file path; never the data) |
| `failed_jobs` | System | Failed queued jobs |
| `fault_report_status_changes` | Requests | Status history of a fault report |
| `fault_reports` | Requests | Fault / damage reports handled by Administration |
| `fingerprint_corrections` | Attendance | Fingerprint correction requests (missing / wrong punch) |
| `handover_lines` | Store | Lines of a handover (an item quantity or one serial unit) |
| `handovers` | Store | Numbered handover records (store or registration), to an employee or a department / room |
| `holidays` | Calendar | Official full-day holidays (single day or range) |
| `hr_import_rows` | HrImports | Parsed rows of an HR import with their preview status, messages, conflict and choice |
| `hr_imports` | HrImports | Uploaded go-live HR workbooks (employees, opening balances, contracts) and their preview status |
| `inventory_count_lines` | Custody | Expected vs counted quantity per custody record |
| `inventory_count_schedules` | Custody | Periodic count schedules (department or room) |
| `inventory_counts` | Custody | Count sessions of department / room custody (signed by the responsible) |
| `issue_status_changes` | Memos | Status history of an issue |
| `issues` | Memos | Issues tracked from approved problem memos |
| `item_request_lines` | Store | Lines of an item request |
| `item_requests` | Store | Store item requests (approval chain) |
| `job_batches` | System | Queued job batches |
| `job_titles` | Organization | Job title catalog |
| `jobs` | System | Queued jobs |
| `leave_balance_entries` | Leave | Append-only leave balance ledger (credits and adjustments) |
| `leave_entitlement_defaults` | Leave | Default entitlement of a leave type per employment type |
| `leave_request_days` | Leave | Counted days (or minutes) of a leave request |
| `leave_requests` | Leave | Leave and hourly leave requests |
| `leave_types` | Leave | Leave types and their rules |
| `letter_templates` | Letters | HR-editable letter templates (one active per kind) |
| `memos` | Memos | Electronic memos on the approval engine |
| `migrations` | System | Laravel migrations log |
| `model_has_permissions` | System | Spatie direct permissions of a model |
| `model_has_roles` | System | Spatie role assignments (triggers keep the executive seats in sync) |
| `notifications` | Notifications | In-app notifications (Laravel database channel) |
| `password_reset_requests` | Identity | Two-person password resets for accounts without an email address |
| `password_reset_tokens` | System | Laravel password reset tokens |
| `performance_cycles` | Performance | Monthly evaluation cycles |
| `permissions` | System | Spatie permissions |
| `personal_access_tokens` | System | Sanctum access tokens |
| `push_subscriptions` | Notifications | Web Push subscriptions per user / browser |
| `refresh_tokens` | Identity | Rotating refresh tokens (hash only), one family per login |
| `request_attachments` | Requests | Files attached to requests (private disk) |
| `role_has_permissions` | System | Spatie permissions of a role |
| `role_permission_removals` | Identity | Default permissions removed from a role, so the defaults sync never re-adds them (V26) |
| `roles` | System | Spatie roles |
| `rooms` | Custody | Rooms of a department (place for department custody) |
| `schedule_assignments` | Calendar | A schedule assigned to the company, a department or an employee for a date range |
| `schedule_override_targets` | Calendar | Departments / employees an override applies to |
| `schedule_overrides` | Calendar | Temporary date-range schedules (e.g. Ramadan), with second-person approval of changes |
| `sessions` | System | Laravel sessions |
| `settings` | Shared | Key / value system settings |
| `stock_movements` | Store | Append-only stock ledger |
| `store_categories` | Store | Item categories |
| `store_import_rows` | Store | Parsed rows of an import with their preview result and choices |
| `store_imports` | Store | Uploaded store / rooms workbooks and their preview status |
| `store_item_units` | Store | Serial-numbered units of serial-tracked items |
| `store_items` | Store | Catalog items with cached stock balance |
| `thank_you_letters` | Letters | Thank-you letters (CEO approval issues them) |
| `trainings` | Training | Trainings an employee attended, verified by HR |
| `users` | Identity | Login accounts, linked one-to-one to an employee (system accounts may have none) |
| `warnings` | Letters | Warning cases with the employee's response and decision |
| `work_schedule_days` | Calendar | Hours of a schedule version per weekday |
| `work_schedule_versions` | Calendar | Dated versions of a schedule's hours |
| `work_schedules` | Calendar | Named work schedules / shifts |
