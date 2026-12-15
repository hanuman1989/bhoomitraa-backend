# Claude Code Prompt — Fix the 263 Known Backend Test Failures

**Repo:** `bhoomitraa-backend` · **Date:** 15 December 2026

## 1. Goal

The full test suite has a known baseline: **263 failed, 26 skipped**, all in 13 known test files. About 135 of the failures are in `CropActivityTemplate` tests. These failures existed before the soil feature removal (committed in `6c474d1`).

Make the suite fully green **without weakening any test and without changing app behaviour I have not approved**.

## 2. Rules

1. **Protect the database first.** Before running anything, confirm from `phpunit.xml`, `.env.testing` and the test traits (`RefreshDatabase`, `DatabaseMigrations`, `DatabaseTransactions`) which database the tests use. Tests must **never** run against the development database. If they could, stop and report it.
2. **Diagnose before fixing.** Classify each cause as one of these:
   - **Stale test:** the code changed on purpose and the test still expects the old behaviour. Show the commit that changed it.
   - **Real bug:** the test is right and the app code is wrong.
   - **Harness or environment:** factories, seeders, fixtures, test database engine (SQLite vs MariaDB, for example JSON, spatial or collation differences), time zone, locale, config, cache, queue or file storage fakes, CRLF on this Windows checkout.
   - **Schema mismatch:** the test expects a column, table or index that the migrations do not create, or the reverse.
3. **Never weaken a test.** Do not delete assertions or loosen them (for example `assertJson` → `assertOk`, exact → partial match). Do not add `markTestSkipped`, `markTestIncomplete` or `@group` exclusions, and do not delete tests or test files. If a test checks something that changed on purpose, rewrite it so it checks the current intended behaviour at the same strength.
4. **App code changes need my OK.** For a real bug, describe it in Step 0: what an admin or farmer would see, and the smallest fix. Then wait.
5. **Protected: database and migrations.** No new, edited or deleted migration, and no table or column change. A schema mismatch is reported, never fixed by a migration, without my OK. Never run `migrate:fresh`, `migrate:refresh` or `migrate:reset` against the development database.
6. **No new packages.** No change to `composer.json`, config files or `.env*`, unless the cause is there; if so, report it first.
7. **Stay in scope.** Only failing tests and, after approval, their causes. No refactoring, renaming or reformatting of unrelated code.
8. **Translations:** if a fix changes user-facing text, change `lang/en` and `lang/hi` together and keep the same key set.
9. Keep code clean and readable. Follow each test file's existing style. No commented-out code.
10. **Do not commit.**

## 3. Step 0: diagnose (no code changes)

1. **Save the current state** to the scratchpad: `git status`, `git diff --stat` and the full `git diff`. Compare against it after the fixes. Only approved files may differ.
2. **Confirm the test database setup** (rule 1).
3. **Run the full suite** and save the output. Confirm the baseline: 263 failed, 26 skipped, in 13 files.
4. **Post a file table:** test file · failures · skips · what it tests.
5. **Post one row per cause,** listing every test that cause covers:

| # | Test file · tests covered | Error (short) | Cause, with file:line and the commit | Kind | Proposed fix | Changes app code? | Changes a migration or schema? |
|---|---|---|---|---|---|---|---|

6. Try each proposed fix on copies in the scratchpad if possible, and report whether they pass there.
7. **Real bugs,** in plain words: what the user sees, and the smallest fix.
8. **The 26 skips:** the reason for each group (for example a MariaDB-only test or a missing binary). Say which are expected and which hide a problem. Do not change them in this task unless I approve.
9. **Order of work:** with 263 failures, propose an order. Start with shared causes that fix many tests at once, for example a factory or a harness problem.
10. **Open questions.**

**Wait for my OK.**

## 4. After my OK

- Apply only the approved fixes, in the approved order.
- Run the full suite. Target: **0 failed**. The total test count must stay the same as the baseline unless I approve a change; skips stay the same unless approved.
- Run `php artisan route:list` (no route changes expected) and Pint or the existing code-style check on the changed files only.
- Run the en/hi parity check if any lang file changed.
- Compare with the saved Step 0 diff.

## 5. Final report

- Each cause, with its kind, the fix and the changed files.
- Each rewritten assertion as **old versus new**, so its strength can be checked.
- App code changes, with the reason and the behaviour before and after.
- Test counts before and after: passed, failed, skipped and total.
- Confirmation that no migration, table, config, `composer.*` or `.env*` file changed.
- **A suggested commit split:** test-only fixes in one commit, approved app code fixes in a separate commit.
