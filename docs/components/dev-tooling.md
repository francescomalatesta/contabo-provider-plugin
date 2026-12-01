---
covers:
  - scripts/
  - tests/Support/
  - .github/workflows/
---
# Development tooling

## Purpose

The plugin can only run inside Vito, so its checks run in a Vito checkout pinned in `scripts/env.sh` (`VITO_REF`), in the git-ignored `.vito/`.

## Entry points

- `scripts/setup.sh`: clone Vito at `VITO_REF`, install its dependencies, prepare the test database and key, copy the plugin in.
- `scripts/test.sh`, `scripts/lint.sh [--fix]`: Pest, Pint and PHPStan with Vito's own configuration.
- `scripts/release-check.sh`: builds the archive GitHub serves for a release and installs it with Vito's plugin actions.
- `scripts/probe.php`: read-only facts from a real account, run with `php artisan tinker` in a Vito instance.
- `tests/Support/ContaboFake.php`: route-based fake of the Contabo API and a record of the calls made.
- `.github/workflows/ci.yml`: setup, lint and tests on PHP 8.4.

## Invariants and pitfalls

- `scripts/sync.sh` copies the plugin into Vito before every run (a symlink would make Vito's tools recurse into `.vito/`).
- Vito needs PHP 8.4. Without it locally, set `PHP_RUN` to a PHP 8.4 runner that also has `ssh-keygen` (see `scripts/env.sh`).
- Tests use Vito's SQLite test database (`storage/database-test.sqlite`), never a development database.
