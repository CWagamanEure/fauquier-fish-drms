# Ticket: Record the two 019 migrations as applied on production

Branch: `wagaman-eure-release-sprint7` (off `origin/dev` at 0e490d9, PR targets `dev`)

## Jira keys

None for this change. The migrations belong to UF2-165 (`019_expenses.sql`) and UF2-157
(`019_drop_unused_casa_tables.sql`). Requested directly by the repository owner on 2026-11-30 so the
Sprint 7 release (PR #66, already merged to `main`) can be deployed.

## Problem

`origin/main` and `origin/dev` hold two migrations that `sql/production-applied.txt` does not list:
`019_expenses.sql` and `019_drop_unused_casa_tables.sql`. The deploy of `main` at a407cd9 (run
46433145026, 2026-11-30 13:54 UTC) stopped at the step "Production schema is recorded as current" with
`schema guard: not recorded as applied on production: 019_drop_unused_casa_tables.sql 019_expenses.sql`.
The rsync step was skipped, so the live site still runs the Sprint 5 code (main at b24b56c).

State of the production database (SiteGround, MySQL 8.4.11), checked through phpMyAdmin on 2026-11-30:

- Before, 14:1x UTC: `expenses` did not exist. `dbpersons.id` is `varchar(256) utf8mb4_general_ci` and
  `dbevents.id` is `int`, the types the two foreign keys of `019_expenses.sql` need.
- `019_expenses.sql` was applied at 14:13 UTC (server clock is UTC). The owner asked for it ("do this
  for me in browser", then "ok go" to a plan that named this step); Claude Code ran it in the owner's
  phpMyAdmin session. The statement is the `CREATE TABLE IF NOT EXISTS expenses (...)` of the file,
  unchanged apart from dropping the comments and the leading `SET NAMES utf8mb4`. No port was needed.
- After, read from `information_schema`: `expenses` is InnoDB `utf8mb4_general_ci` with the ten columns
  of the file (types, NULL/NOT NULL and defaults match), `PRIMARY` plus the three indexes,
  `fk_expenses_campaign -> dbevents ON DELETE RESTRICT ON UPDATE CASCADE`,
  `fk_expenses_recorded_by -> dbpersons ON DELETE SET NULL ON UPDATE CASCADE`, and
  `chk_expenses_amount_positive (amount > 0)`. It has 0 rows. The database has 22 base tables.
- `019_drop_unused_casa_tables.sql` is NOT applied yet. `associations`, `reports`, `emails` and `files`
  each have exactly 0 rows (`COUNT(*)`), and the only foreign keys that point at any of them come from
  each other (`associations -> emails`, `associations -> files`, `reports -> files`), which is the order
  the file drops them in.
- No dump was taken before `019_expenses.sql`: it only adds an empty table. No dump is planned before the
  drops either: the four tables are empty and their definitions are in `sql/casadb.sql`.

The live code (b24b56c) still has `search_donors.php`, which joins `associations`. UF2-158 removes that
page in this release. Between the drop and the deploy that page fails on the live site; no other live
page reads the four tables.

## Scope

In:

- Apply `019_drop_unused_casa_tables.sql` (four `DROP TABLE IF EXISTS`, unchanged) on production through
  phpMyAdmin, after the code gate approves and immediately before this branch is pushed.
- `sql/production-applied.txt`: add the two filenames and one header comment line.

Out:

- Any change to the migration files, application code, the deploy scripts or the workflow.
- Renumbering either 019 file (files are never renumbered after a push, `sql/README.md`).
- Merging this pull request, merging `dev` into `main`, and re-running the deploy. The owner does those.

## Approach

Append `019_drop_unused_casa_tables.sql` and `019_expenses.sql` to `sql/production-applied.txt` and add:
`# 019_expenses.sql was applied unchanged on 2026-11-30 14:13 UTC and 019_drop_unused_casa_tables.sql on`
`# 2026-11-30 HH:MM UTC, both through phpMyAdmin.` The drop time is filled in when the drop is run; the
commit that lists the drop file is not pushed before the drop has run and been checked.

## Acceptance criteria

- `sql/production-applied.txt` lists every file in `sql/migrations/` (001-018 and both 019 files).
- `scripts/deploy-schema-guard.sh` exits 0 on this branch.
- On production: `expenses` exists with the shape above; `associations`, `reports`, `emails`, `files` do
  not exist; every other table is still there (22 base tables before the drop, 18 after).
- No other tracked file changes apart from this branch's `.reviews/` records.

## Risks

- The guard trusts this file. The facts above, re-checked before the push, are the evidence.
- `DROP TABLE` cannot be undone. The tables are empty and can be recreated from `sql/casadb.sql`.
- `search_donors.php` fails on the live site from the drop until the deploy publishes the new code.
- Once this is merged and `dev` is merged to `main`, the deploy publishes Sprint 7 (exports, legacy page
  removal, Treasurer page). Those were reviewed in their own pull requests; this ticket does not
  re-review them, and none of that code was run against MySQL 8 here.
- Not tested on a local `mysql:8.0` container: Docker did not respond on the owner's machine. The
  `expenses` statement has already run on production itself; the drops are plain `DROP TABLE IF EXISTS`.

## Verification plan

1. Immediately before the drop: `COUNT(*)` is still 0 for the four tables and no foreign key from any
   other table points at them.
2. After the drop: the four tables are absent from `information_schema.tables`, the base table count is
   18, and `expenses`, `donors`, `donations`, `dbevents`, `dbpersons` are present.
3. `scripts/deploy-schema-guard.sh` exits 0 and prints "every migration is recorded as applied on
   production" on this branch (it fails on `origin/dev`).
4. `git diff origin/dev --stat` shows only `sql/production-applied.txt` and `.reviews/` files.
5. The pull request's checks pass. `make test-deploy` is not run locally (needs GNU rsync or Docker).
6. The login page of the live site answers 200 after the drop.

## Responses to round 1

Round 1 approved: no critical findings, 1 high, 6 medium, 10 low. Nothing above was edited; the changes
are recorded here and they override the text above where they differ.

- No owner handoff or post-deploy check for a release never run on MySQL 8 (verification; high): fixed.
  The pull request carries "Post-merge steps (owner)": merge this pull request, merge `dev` to `main`,
  watch the deploy reach the rsync step, then smoke test the live site signed in: dashboard, donor list,
  Treasurer page with zero expenses, one CSV export, and a 404 from `search_donors.php`. The owner runs
  it. Verification step 6 becomes: after the drop, the login page answers 200 and a signed-in,
  database-backed page (the dashboard or the donor list) loads, checked by the owner or in the owner's
  browser session.
- Owner confirmation of the drop at the time it is run (security, correctness, verification; medium):
  fixed. The code-gate approval does not stand in for it. Immediately before the drop the owner is shown
  the fresh results of step 1 and asked to confirm the drop of the four named tables. If any count is not
  0, or anything outside the four tables depends on them, the drop is not run, the drop file is not
  listed, and the owner is told.
- No export before the drop (security, data, verification; medium/low): fixed without a download.
  `SHOW CREATE TABLE` for the four tables is captured from production before the drop and goes in the
  pull request description; with 0 rows that is everything needed to recreate them.
- Pre-drop check too narrow (data, correctness; medium/low): fixed. Step 1 also confirms the session
  database, and queries `information_schema` views, triggers, routines and events of the production
  schema for the four table names. The full list of base table names is recorded before the drop; the
  list after it must equal it minus exactly the four names.
- Drop is before the push, not immediately before the release merge (data, correctness, verification;
  medium/low): accepted, with a bound. The applied list must not be pushed naming a file that is not
  applied. The drop is run only when the owner is ready to merge through to `main` in the same sitting.
  If the deploy stalls, the four empty tables can be recreated from the captured definitions. Live
  impact, corrected: `search_donors.php` is a legacy page and only its branches that join `associations`
  fail.
- The expenses step ran before the ticket gate (security, verification; low/medium): stated here and in
  the pull request. It was applied on the owner's request before this gate; this review covers it after
  the fact. The drop waits for both gates and the owner's confirmation.
- What the broken search page returns during the window (security; low): accepted, not checked. The
  window is kept short instead.
- Placeholder time and the SQL as run (correctness, verification; low): fixed. The header comment gives
  the date only, so nothing in the reviewed file is filled in after approval; exact times, the statements
  as run for both files and the before/after check output go in the pull request description. No host,
  account, database name or donor rows are included.
- Untracked files in the working tree (verification; low): fixed. Files are staged by explicit path, and
  step 4 is run before the commit and before the push.
