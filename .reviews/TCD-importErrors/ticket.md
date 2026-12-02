# TCD-importErrors: import rows needing review, add missing donor, dashboard count

## Jira keys
Data & Imports follow-up requested by the product owner (Tristan); no separate Jira key. The branch predates
its ticket review; this file describes what was built.

## Problem
Quoted request: "when you upload an import and there are items that do not match a donor in the fix there
should be an option to add a person and it should load the new donor information at the bottom of that page if
you choose to skip it should add that row to a table called needs review so that you can still upload the other
items and come back to that one later ... that table should connect to the ... needs review [on Data & Imports]
... and that count should be seen on the dashboard page in that blue box and when you click on that box it takes
you to the bottom of the data and imports page". Also a demo seed failure: reseeding failed when an expense
pointed at a demo campaign.

## Scope
In: Skip sends a row to Needs review (new row status 'review'); rows in review are fixed or force-imported
immediately; Discard drops them; Add this donor form on importFix.php for "No active donor found" rows (needs
donors edit), creates the donor, writes its Donor ID into the row, re-checks or imports; Data & Imports Needs
review lists review rows; dashboard box shows the real count and links to dataImports.php#needs-review;
seed unlinks expenses from demo campaigns.
Out: bulk actions, editing an existing donor from the fix page.

## Approach
sql/migrations/022_import_review.sql (ENUM add), database/dbImports.php, importHandler.php, importFix.php,
importPreview.php, dataImports.php, dashboard.php, css, sql/seed/demo_fish.sql, tests/imports_integration.py
(+ Makefile, ci.yml).

## Acceptance criteria
1. Skip moves a row to Needs review; the rest of the file can still be imported.
2. Needs review on Data & Imports lists skipped rows with Fix / Import anyway (duplicates) / Discard.
3. Fixing a review row imports it immediately; a failed fix keeps it in review.
4. Add donor form prefilled with the row's name/email; invalid input shows errors and keeps the form; success
   links the donor and re-checks/imports.
5. Dashboard box shows the count (only import types the user can work on) and links to #needs-review.
6. make seed-demo succeeds when an expense references a demo campaign.

## Verification plan
make test-imports, make test-auth, make test-exports, make test-deploy, make seed-demo twice.

## Risks
Migration 022 must run on production. Rows in 'review' of a cancelled batch stay visible on purpose.
