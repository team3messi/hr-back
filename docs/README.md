# Documentation index

All project documentation lives in this folder, except `README.md` (setup), `CLAUDE.md` (engineering rules) and
`SECURITY_AUDIT.md` (the security audit) at the repository root.

| Document | For | Read it when |
|---|---|---|
| [`FRONTEND_COVERAGE_CHECKLIST.md`](FRONTEND_COVERAGE_CHECKLIST.md) | Frontend developer | Everything the frontend must handle: linked routes, special responses, screens per role, files, settings |
| [`SYSTEM_TREE.md`](SYSTEM_TREE.md) | Owner, managers | One-page map: modules, features, who uses what, strengths, what's next |
| [`SYSTEM_STUDY.md`](SYSTEM_STUDY.md) | Everyone | You need the roles, modules and business rules from the requirements |
| [`PROGRESS.md`](PROGRESS.md) | Supervisor, owner | You want the phase status, the decisions log and the open questions |
| [`ERD.md`](ERD.md) | Backend developers | You change or read the database (Mermaid diagram, kept in sync with the migrations) |
| [`DEPLOYMENT.md`](DEPLOYMENT.md) | Whoever runs the server | Server setup, backups, keys, workers, monitoring |
| [`FRONTEND_HANDOFF.md`](FRONTEND_HANDOFF.md) | hr-front | **Start here:** what each account type sees and does (generated from the code) |
| [`FRONTEND_GUIDE.md`](FRONTEND_GUIDE.md) | hr-front | Per module: screens, flows, button rules, statuses, gotchas |
| [`FRONTEND_SECURITY_CHANGES.md`](FRONTEND_SECURITY_CHANGES.md) | hr-front | The API changes from the security audit |
| [`API_CHANGELOG.md`](API_CHANGELOG.md) | hr-front | Contract changes, newest first |
| [`openapi.json`](openapi.json) | hr-front, tools | Every endpoint and field (OpenAPI 3.1); refresh with `composer docs:openapi` |
| [`PHASE_10_PLAN.md`](PHASE_10_PLAN.md) | Owner, team | The next phase (frontend integration requests), planned, not built |
| [`../SECURITY_AUDIT.md`](../SECURITY_AUDIT.md) | Owner, auditor | Findings, fixes, decisions and the **mandatory pre-launch checklist** (§7) |
| [`NEXT_STEPS.md`](NEXT_STEPS.md) | Owner, team | Parked work and what waits for the owner |
| [`FRONTEND_REQUESTS_TRIAGE.md`](FRONTEND_REQUESTS_TRIAGE.md) | Owner, hr-front | The frontend's backend requests, triaged |
| [`CLEANUP_REPORT.md`](CLEANUP_REPORT.md) | Owner | The repository cleanup: security scan, classification, leftovers for a later decision |
| [`archive/`](archive/README.md) | History | The plans of phases that are built (kept for their decisions) |

**Rules (CLAUDE.md, A.17):** docs live here; temporary, draft or scratch files are never committed.
