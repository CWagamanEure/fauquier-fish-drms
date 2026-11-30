# Responses to round 2 (code)

Round 2 approved (all four auditors, no critical, high or medium; 1 low). All round-1 findings were confirmed resolved.

- **Interrupted run leaves 1902 rows that block later runs** (verification low): accepted. It only affects a local
  database after a killed run (CI starts fresh), and the setUpClass message says what is wrong. Manual cleanup:
  delete 1902 expenses, then 1902 donations, then the `dbevents`/`donors` rows whose description/notes are
  'treasurer suite'. An automatic cleanup can come later.

## Changes since the round 2 approval (context for round 3)

- Round 2 approved commit 2b3e388. PR #53 then conflicted with dev, so `origin/dev` (e920a23: PRs #54-#61, the
  UF2-132/135/136/137/139 exports, UF2-157 drop unused CASA tables, UF2-158 legacy page removal, the profile
  redirect fix) was merged in at 238cd89. The only conflict was README.md (both sides appended to the same
  integration-tests paragraph); it was resolved by keeping dev's exports text and appending the treasurer text.
- dev now also has `sql/migrations/019_drop_unused_casa_tables.sql`, so there are two 019 files. They are left as
  they are: sql/README.md says never to renumber a pushed file, scripts/db-migrate.sh tracks by filename, the
  name order applies the drop before 019_expenses.sql, and neither touches the other's tables.
- Run on a local scratch stack (MariaDB + `php -S`, all migrations through both 019 files applied):
  treasurer, exports, donations, donors, users, volunteer_hours, communications and campaigns suites pass.
  outreach has one failure, `test_photo_upload_and_private_download` (a direct uploads/ URL returns 200), which
  is the known `php -S` limitation: the block is Apache .htaccess and this branch does not touch outreach.
  The auth suite was not run locally (Apache-only subtests); CI runs all suites.
