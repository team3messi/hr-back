# Security policy

## Reporting a vulnerability

Please report security issues **privately**, never in a public issue, pull request or chat channel.

- Send the report to the repository owners of `team3messi/HR` through GitHub's private vulnerability reporting
  ("Security" tab → "Report a vulnerability"), or directly to the project owner.
- Include: the affected endpoint or file, the account type used, the steps to reproduce, what you could see or change,
  and any request / response examples (with real personal data removed).
- Do not access, change or keep data that isn't yours beyond what is needed to show the problem, and do not test
  against the production system without permission.

We acknowledge a report within 3 working days, share the assessment, and tell you when the fix is deployed.

## Supported versions

Only the current `main` branch is supported.

## How security is handled

Every sensitive module is specified by an independent security review with exploit tests before it is built
(`tests/Security/`), and re-verified with bypass attempts afterwards; see [`CONTRIBUTING.md`](CONTRIBUTING.md) §5. The
review record and the mandatory pre-launch checklist are in
[`docs/security/audit-2026-11.md`](docs/security/audit-2026-11.md).
