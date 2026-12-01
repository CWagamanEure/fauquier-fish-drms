# UF2-170 code review: responses

Run by Claude at the author's request with the review-swarm auditor prompts; not the Workflow tool. See code-approved.json run_note.

## Round 1

No critical: 1 high, 5 medium, 9 low. All high and medium findings were fixed in the commits after the first push, with tests added; lows were fixed where cheap.

- **Apply checks donations edit but not donations view** (security, medium).
- **Apply computes estimated_value in floating point, so half-cent results are off by one cent** (data, medium).
- **A large value times quantity overflows DECIMAL(12,2) and returns a generic 500 instead of a 422** (data, low).
- **The 'N items updated' count is changed rows, not matched rows** (data, low).
- **VALUES() in ON DUPLICATE KEY UPDATE is deprecated on production MySQL 8** (data, low).
- **Value bound as a string is multiplied as DOUBLE, so some per-lb totals are a cent off** (correctness, high).
- **A product too large for DECIMAL(12,2) gives a 500, not a 422** (correctness, medium).
- **The 'items updated' count leaves out gifts that already had the same value** (correctness, low).
- **Apply needs only donations edit, while other donation writes also need view** (correctness, low).
- **Apply rounds half-cent totals down (DOUBLE arithmetic), so some estimated values are a cent short** (verification, medium).
- **No committed tests for any acceptance criterion; make test-* not run** (verification, medium).
- **'N items updated' counts only rows whose value changed** (verification, low).
- **Teammates must run make migrate (or make dev) after merging; without it the whole page shows an error** (verification, low).
- **Permission gate is 'donations', not 'data_import', which differs from the earlier review record** (verification, low).
- **'All items' overwrites values with no confirmation and no way to undo** (verification, low).

## Round 2

Approved: 0 critical, 0 high, 0 medium, 5 low. The auditors confirmed every round-1 finding resolved. Remaining notes are about records and edge cases, accepted:

- **Test restore leaves updated_at changed on seed rows** (data, low). Accepted.
- **Ticket Verification section still describes the round-1 state** (correctness, low). Accepted.
- **Ticket record out of date; no after-merge step** (verification, low). Accepted.
- **Counts criterion not directly tested** (verification, low). Accepted.
- **Ticket gate missing from record** (verification, low). Accepted.
