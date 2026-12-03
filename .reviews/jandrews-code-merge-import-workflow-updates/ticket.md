# Merge bulk-import workflow updates

## Jira keys

None provided.

## Problem

The user asked to “compare some changes I made separately from the zip I will give you now against the more current codebase in order to seamlessly merge the changes without losing the improvements or the many bugfixes or smaller changes made on the other side.”

The ZIP contains updates to the import pages and data layer, including bulk-upload actions and a Mighty Cause donation converter. Those actions depend on supporting readers, source converters, bulk persistence, and schema changes that are not present in the current branch. The current branch has subsequent import-review behavior that must remain intact.

## Scope (in and out)

**In**

- Integrate the complete bulk-import implementation from `origin/Andrews-bulk-imports` that is needed by the supplied ZIP, including the bulk reader and persistence layer, import page/handler integration, source detection/conversion, and migrations.
- Use the ZIP versions of its changed files as the source for the latest updates, merging them with current-branch changes rather than replacing newer behavior.
- Preserve the current import workflow’s Needs review, add-donor, discard, duplicate, permission, and export behavior.
- Add or adapt focused automated coverage for supported source conversion, bulk processing, and the existing import-review workflow.

**Out**

- Changes to unrelated donor, campaign, outreach, export, or chart functionality.
- Introducing Composer/PHPUnit or Playwright infrastructure solely to carry unrelated tests from the source branch.
- Changing donor or donation business rules beyond what is required for importing these source files.

## Approach

- Compare the supplied ZIP against the current files and the complete source-branch implementation before integrating; retain current-branch behavior when both sides changed the same code.
- Integrate the required import files: `dataImports.php`, `importHandler.php`, `importPreview.php`, `importFix.php`, `database/dbImports.php`, `database/dbImportsBulk.php`, `include/importReader.php`, `include/importBulkReader.php`, `include/importSources.php`, `include/importSources/*.php`, `importBulk.php`, `css/imports.css`, and `js/dataImports.js`.
- Add the required import schema changes as new migrations `sql/migrations/024_bulk_import.sql` and `025_donation_external_id.sql`; current migrations already occupy 019 through 023. Update `sql/README.md` and production migration tracking documentation as required. Keep applied migrations unchanged.
- Reuse existing import permission, CSRF, validation, and prepared-statement helpers; confirm imports continue to use existing donor, donation, hours, and communication write paths.
- Extend the import integration tests with cases for bulk upload and the source-specific conversions, while retaining the existing import-review coverage.

## Acceptance criteria

- A user with the required import permission can upload supported CSV/XLSX files in bulk; each file is detected and checked independently and can be previewed, imported, or cancelled without affecting another file’s results.
- Supported source files convert into the existing import row formats, and checked rows use the existing validation, duplicate handling, and review flow.
- Re-importing a source gift with the same external identifier does not create a second donation; anonymous gifts do not disclose donor details or match on ZIP.
- Single-template imports, existing export options, and current Needs review/add-donor/discard behavior continue to work.
- Every import POST remains CSRF-protected and permission-checked, all touched SQL uses prepared statements, and new migrations apply safely on MariaDB 10.11.
- Focused import integration tests and the documented authentication and review-gate tests pass.

## Verification plan

- `make migrate`
- `make test-auth`
- `make test-imports`
- Run the bulk-import integration tests against the local Docker stack (add a focused Make target if needed).
- `make test-gate`
- PHP syntax-check every changed PHP file and run the existing JavaScript syntax check for `js/dataImports.js`.

## Risks

- The ZIP omits helper files required by its new bulk actions; implementing only its listed files would leave a broken workflow.
- The source branch predates current import-review behavior, so wholesale replacement could regress concurrent-row handling, review status, add-donor behavior, or permissions.
- New migrations must use the next available sequence numbers (024 and 025) and work on databases where migrations 022 and 023 are already applied.
- Imported external identifiers and anonymous donor data require careful validation to avoid duplicate gifts or exposing anonymous donor details.
