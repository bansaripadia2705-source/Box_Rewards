# Test plan and results

## Automated tests

Run the business-logic suite from the repository root:

```powershell
php tests/run.php
```

By default, the runner creates a temporary SQLite database. It covers code
generation and uniqueness, code normalization, HMAC-only storage, redemption,
concurrent redemption, lockouts, daily limits, batch voiding and reversals,
blocked users, reward stock and claim refunds, code lookup, fulfilment,
administrator point adjustments, customer profiles, password changes, VIP
tier calculations, and recent activity.

An HTTP end-to-end test script is also provided as `tests/e2e.sh`. It exercises
login, code batch generation, registration, redemption, CSRF/access controls,
admin pages, customer search, output escaping, security headers, and PHP error
logs. It uses a temporary SQLite database by default; its optional MySQL mode
requires a database name ending in `_test`.

## Recorded result

Executed on **2026-11-30** using `C:\XAMPP\php\php.exe tests/run.php`:

- **47 passed, 0 failed.**
- PHP emitted a startup warning that the local `sqlite3s` extension could not
  be loaded. The tests still completed successfully using the available PDO
  SQLite driver; the warning is from the local PHP configuration and was not
  changed as part of this documentation task.

The test runner was run against its default SQLite path. The MySQL test mode
was not run as part of this check.
