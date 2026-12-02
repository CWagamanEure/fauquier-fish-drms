# UF2-168: Treasurer: build form to add an expense

Branch `TCD-UF2-168-add-expense`, by Tristan Chavez-Duran, off `origin/adu-sprint7-treasurer` (Joel's UF2-163..167,
which adds the `expenses` table in migration 019). Merge after that branch.

## Jira keys

UF2-168 (Sprint-7). Jira text: "Sprint 7 task (from the sprint planning sheet)."

## Problem

The Treasurer page's "+ Add expense" button goes to `#`, so there is no way to record money out; Money Out, Net and
Entries only change if someone inserts rows by hand.

## Scope

In:
- New `addExpense.php`: date paid (default today, no future dates), paid to, amount, category (fixed list), campaign
  (optional, all campaigns with their fund; none = General Fund), notes. Saves one `expenses` row with `recorded_by`,
  then redirects to `treasurer.php` on the expense's month with "Expense saved."
- `database/dbTreasurer.php`: `TREASURER_EXPENSE_CATEGORIES` (the list Joel's migration left to this ticket),
  `treasurer_expense_campaigns/defaults/from_post/errors`, `treasurer_add_expense` (prepared insert);
  `treasurer_detail()` shows the category label.
- `treasurer.php`: button links to `addExpense.php`, shown only with `fish_can('donations','edit')`; saved notice.
- `tests/auth_integration.py`: `addExpense.php` in the protected page list.

Out: editing or deleting expenses, Download CSV, an expenses permission area.

## Acceptance criteria

- A user with donations edit saves an expense and sees it in the Treasurer log and cards for that month.
- Future or invalid dates, blank payee, amount <= 0 or with 3 decimals, unknown category or campaign, notes > 2000
  characters: 422 with a message, nothing saved.
- Without donations edit: no button; the page says so; POST returns 403. Anonymous: redirect to login. No CSRF: 403.

## Verification (run on a local MariaDB 10.11 with casadb + migrations 001-020 + demo seed, `php -S`)

`php -l` on changed PHP; 019 applied twice; scripted HTTP checks of every criterion above as fish.admin,
fish.staff and fish.viewer (all passed). `make test-auth` and `make test-treasurer` were not run (no Docker images).

## Risks

Migration 019 shares its number with dev's `019_drop_unused_casa_tables.sql`; the runner keys on file name, so both
apply, but Joel should confirm before merging. The fixed category list may need FISH's input.

## Review gate

`/review-swarm ticket` and `/review-swarm code` were NOT run: the session that wrote this branch had no Workflow
tool. Run both before pushing (CLAUDE.md); the pre-push hook will block the push until `code-approved.json` exists.
