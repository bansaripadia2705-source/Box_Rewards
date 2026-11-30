# AI-assisted work log

This log records the main AI-assisted interactions visible in the project
conversation and the checks used to validate the resulting work. It is not a
transcript of private model reasoning.

1. **GitHub upload troubleshooting** — The user asked why all files were not
   visible on GitHub. The assistant inspected Git status and identified that
   project files were staged while `.env` was correctly ignored. The user later
   shared a push failure; the assistant identified the explicit DNS error
   (`Could not resolve host: github.com`) rather than treating it as a commit
   failure.
2. **Project README** — The user asked for a README describing the purpose,
   usage, features, and technology. The assistant updated the README and
   checked project setup and admin-password requirements against the actual
   scripts.
3. **Correction 1: test database description was too broad** — An AI-written
   README sentence said the tests use a temporary SQLite database without
   qualification. Inspection of `tests/run.php` showed that the runner follows
   `DB_DRIVER`; with MySQL it can use a configured `*_test` database and has a
   destructive-test guard. The README was corrected to describe SQLite as the
   default and explain the MySQL guard. The test suite was then run directly.
4. **Correction 2: README commit status became stale** — An earlier assistant
   response said the README edit still needed a commit. A later live Git check
   showed `39cd647 Document Box Rewards project` on both local `main` and
   `origin/main`, with a clean worktree. The current status was corrected using
   `git status` and `git log`; those checks do not establish who created the
   commit or exactly when it was pushed.
5. **Architecture and assumptions** — The user supplied a rubric requiring
   assumptions, an AI log, architecture reasons and a diagram, test evidence,
   safe environment placeholders, and meaningful history. The assistant
   checked the PHP business logic, schemas, environment template, and tests
   before documenting those areas. Implementation details and scope limits
   were recorded instead of assuming external services exist.
6. **Test verification** — The unqualified `php` command was not available in
   the shell. The assistant located XAMPP's PHP executable and ran the existing
   test script with it; the detailed result and environment warning are
   recorded in `TESTS.md`.

The implementation was changed only where needed to correct documentation and
make database credential fields in `.env.example` explicit placeholders.
