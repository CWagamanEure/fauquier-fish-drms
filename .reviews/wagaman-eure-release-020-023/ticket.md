# Ticket: Record migrations 020 to 023 as applied on production

Branch: `wagaman-eure-release-020-023` (off `origin/dev` at 0eea5ab, PR targets `dev`)

## Jira keys

None for this change. `020_non_cash_category_values.sql` belongs to UF2-170; 021 to 023 follow from the item
values and data imports work already merged. Requested by the repository owner on 2026-12-02 so that
`main`, which already contains all of `dev` (PR #74), can be deployed.

## Problem

`sql/production-applied.txt` does not list `020_non_cash_category_values.sql`, `021_item_value_years.sql`,
`022_import_review.sql` and `023_import_review_kind.sql`. The deploys of `main` for PR #72 (run 46812985494)
and PR #74 (run 46816771027, 2026-12-02 05:23 UTC) failed; the log of the second names these four files at
the schema guard. The live site still runs the release deployed on 2026-11-30 (PR #68).

State of the production database (SiteGround, MySQL 8), through the owner's phpMyAdmin session on 2026-12-02:

- Before: `information_schema.columns` had none of the three new tables and no `import_rows.review_kind`.
- A manual SiteGround backup, `before-migrations-020-023`, was created and reported complete first.
- The four migrations were then applied once, in order, by Claude Code at the owner's request. The SQL is the
  four files with comments removed and one port: `ADD COLUMN IF NOT EXISTS` in 023 became `ADD COLUMN`, because
  MySQL 8 has no `IF NOT EXISTS` there. The editor contents were compared by SHA-256 with the prepared file.
- After, from one read-only query: 16 columns across the three new tables plus `import_rows.status` and
  `review_kind`; `status` includes `review`; `review_kind` is `enum('error','duplicate')`; `item_value_years`
  holds 2024, 2025, 2026; the four new foreign keys exist.
- The same statements (with comments) ran without error beforehand on a throwaway `mysql:8.0` container
  holding only `dbpersons`, `import_batches` and `import_rows`, not a copy of production.

The production step ran before this ticket; this review covers it after the fact.

## Scope

In: `sql/production-applied.txt`, the four filenames and a short header comment.

Out: migration files, application code, deploy scripts, the workflow, and any further production change.

## Approach

Append the four filenames in order and add a header comment giving the date, that they were applied through
phpMyAdmin, and the one port in 023. The SQL as run goes in the pull request description.

## Acceptance criteria

- `sql/production-applied.txt` lists every file in `sql/migrations/`.
- `scripts/deploy-schema-guard.sh` exits 0 on this branch (it fails on `origin/dev`).
- No other tracked file changes apart from this branch's `.reviews/` records.

## Risks

- The guard trusts this file. The production checks above are the evidence.
- Merging this and then `dev` to `main` publishes everything merged since 2026-11-30 (item values by year,
  import review, report charts, legacy page removal). This ticket does not re-review that code, and it was not
  run against MySQL 8 here.
- The live code works with the new schema by inspection: its only `INSERT INTO import_rows` names its columns
  and `review_kind` is nullable. No signed-in page was loaded after the change.

## Verification plan

1. `scripts/deploy-schema-guard.sh` exits 0 on this branch.
2. `git diff origin/dev --stat` shows only `sql/production-applied.txt` and `.reviews/` files.
3. The live `login.php` still answers 200 after the schema change.
4. The pull request's checks pass.
5. After the release merge (owner): the deploy finishes the rsync step, then signed in on the live site check
   the dashboard, donor list, item values page, Data & Imports, and the Reports charts.

## Responses to round 1

Round 1 approved: no critical or high findings, 3 medium, 4 low. Nothing above was edited; the changes are
recorded here and they override the text above where they differ.

- Release verification stops at rsync (security; medium): fixed. Step 5 requires the whole deploy run to finish
  green, including "Private paths are not served (after)". If that probe fails it is treated as an exposure and
  fixed at once.
- Live check does not touch the database (verification; medium): partly fixed. `login.php` is kept only as a
  check that the site is up. Signed-in pages (dashboard, Data & Imports) are checked after the deploy, in the
  owner's browser session if it is signed in, otherwise by the owner. Accepted for the time before the deploy: the
  schema change is additive and the live code names its columns.
- Smoke test never writes (verification; medium): accepted as an owner step. The pull request lists it: upload a
  small CSV with one bad row, Skip it, see it in Needs review, discard it. It writes to production, so it is not
  run without the owner. "Apply" on real item values is not used as a test.
- Three branches have no code approval record (security; low): stated. `TCD-Charts`, `TCD-importErrors` and
  `TCD-itemValue-fix` have a `ticket.md` and no `code-approved.json`. They are already merged to `dev` and `main`;
  the pull request says so.
- Header comment leaves out who applied the migrations (security; low): fixed in the comment.
- Post-merge steps (verification; low): fixed. The pull request carries them, and says teammates need nothing for
  this change and `make migrate` if their local database is behind.
- CHECK constraints not read back, SQL not a criterion (verification; low): the pull request must contain the SQL
  as run and the check output, without host, account or database names. The constraints and primary keys were not
  read back; the three tables were absent before and each was created by one statement that includes them.
