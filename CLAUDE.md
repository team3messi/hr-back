# CLAUDE.md

Tool settings for AI coding assistants working in this repository. All engineering rules are in
[`CONTRIBUTING.md`](CONTRIBUTING.md); business rules in [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md); owner
decisions in [`docs/DECISIONS.md`](docs/DECISIONS.md).

- **Gate before every push:** `composer check` (Pint → Larastan level 8 → Pest). Use
  `php artisan test --parallel --processes=4` if PostgreSQL runs out of lock memory.
- **Security specs:** `composer test:security` (the `security-spec` group); never edit `tests/Security/` assertions.
- **Database:** PostgreSQL in Podman (`hr-postgres`); tests use `hr_test`. For parallel runs use a separate database
  `DB_DATABASE=hr_test_<n>` and fake disk `TEST_TOKEN=<n>` (ParaTest's process label, not a credential).
- **OpenAPI:** regenerate with `composer docs:openapi` after any API change.
- **Git:** commit to `main`, push only when the gate is green; in the root repo pull first and move only the `hr-back`
  pointer; never modify `hr-front`.
- **Never commit** `.env`, credentials or temporary files.
- Ask the owner before deciding any business rule that isn't in `docs/DECISIONS.md` or `docs/REQUIREMENTS.md`.
