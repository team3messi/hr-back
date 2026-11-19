# Entity Relationship Diagram

> Kept in sync with `database/migrations`. Every migration change updates this file in the same commit.

**Status:** Phase 1 tables. All primary keys are UUID v7 (`HasUuids`), except Spatie's `roles` / `permissions`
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
