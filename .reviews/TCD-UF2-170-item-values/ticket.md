# UF2-170: Check whether item values connect

Branch `TCD-UF2-170-item-values`, by Tristan Chavez-Duran, off `origin/dev` (e920a23).

## Jira keys

UF2-170 (Sprint-7). Jira text: "Sprint 7 task (from the sprint planning sheet)."

## Problem

`itemValues.php` (TCD-smallchange) is front end only: forms post to `#`, counts and current values show dashes.

## Scope

In:
- Migration `020_non_cash_category_values.sql`: one row per category key with `value`, `per` ('item'/'lb'),
  `updated_by`, `updated_at`. Idempotent; documented in `sql/README.md`.
- `database/dbItemValues.php`: `item_values_list()` (gift count, blank-value count and saved value per category),
  `item_values_read_post()` (category from DONATION_CATEGORY_LABELS, money pattern, per, scope),
  `item_values_apply()` (one transaction: save the value, then set `estimated_value = ROUND(value x quantity|weight_lbs, 2)`
  for the category, all gifts or only blank ones; per lb skips gifts with no weight and reports how many).
- `itemValues.php`: view needs `fish_can('donations','view')`, Apply needs `'edit'` (403 otherwise); POST/redirect/GET
  with a result message; "Only blank ones" is now the default scope so values staff typed are not overwritten by accident.
Out: "Add a category" (categories are the ENUM on `non_cash_donations.category`, used by add/edit donation, imports
and exports; adding one needs a categories table). The form is shown disabled with "coming soon".

## Acceptance criteria

Counts and current values match the database; Apply per item / per lb writes the right totals; "Only blank ones"
leaves filled values alone; bad category/value/per/scope: 422, nothing changed; read-only users see "View only" and
get 403 on POST; no CSRF: 403; anonymous: redirect.

## Verification

`php -l`; migrations 001-020 applied and replayed with no errors; scripted HTTP checks of every criterion as
fish.admin and fish.viewer (all passed, e.g. 240 items x $2.50 = $600.00; 190 lb x $1.25 = $237.50; 1 of 4
clothing gifts skipped for no weight). Verification ran on a local MariaDB 10.11 (casadb + migrations 001-020 + demo seed) with `php -S`; Docker images
could not be pulled, so `make test-*` suites were not run.

## Risks

"All items" overwrites estimated values staff entered by hand (by design, now not the default). Production runs
MySQL 8: the repository owner ports and applies 020 per `sql/README.md` before `main` deploys.

## Review gate

`/review-swarm ticket` and `/review-swarm code` were NOT run: the session that wrote this branch had no Workflow
tool. Run both before pushing (CLAUDE.md); the pre-push hook will block the push until `code-approved.json` exists.
