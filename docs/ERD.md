# Entity Relationship Diagram

> Kept in sync with `database/migrations`. Every migration change updates this file in the same commit.

**Status (Phase 0):** only Laravel framework tables exist. Business tables start in Phase 1.

## Business tables

None yet. Planned for Phase 1: departments (hierarchy), employees, roles & permissions, documents,
work calendar (weekend days, official holidays), settings, audit log.

> **Phase 1 note:** the default `users` table uses an auto-increment `bigint` id. Phase 1 will redesign it to use
> UUID v7 primary keys, matching the domain identifiers (CLAUDE.md, section C, rule 8).

## Framework tables

```mermaid
erDiagram
    users {
        bigint id PK
        string name
        string email UK
        timestamp email_verified_at "nullable"
        string password
        string remember_token "nullable"
        timestamp created_at
        timestamp updated_at
    }

    sessions {
        string id PK
        bigint user_id FK "nullable, indexed"
        string ip_address "nullable"
        text user_agent "nullable"
        longtext payload
        int last_activity "indexed"
    }

    password_reset_tokens {
        string email PK
        string token
        timestamp created_at "nullable"
    }

    personal_access_tokens {
        bigint id PK
        string tokenable_type "morph"
        bigint tokenable_id "morph"
        text name
        string token UK
        text abilities "nullable"
        timestamp last_used_at "nullable"
        timestamp expires_at "nullable, indexed"
        timestamp created_at
        timestamp updated_at
    }

    users ||--o{ sessions : "has"
    users ||--o{ personal_access_tokens : "tokenable (Sanctum)"
```

Infrastructure-only tables (no relationships): `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`.
