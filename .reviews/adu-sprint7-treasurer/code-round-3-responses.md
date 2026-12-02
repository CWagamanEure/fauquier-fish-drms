# Responses to round 3 (code)

Round 3 approved (all four auditors, no critical or high; 2 medium and 2 low, the same two issues raised by
correctness and verification). Both are fixed:

- **Treasurer suite's 1902 window collides with the exports suite** (correctness medium, verification medium):
  fixed. Every treasurer fixture date, `RANGE`, the `window_check` query and the expected log strings moved from
  1902 to 1903 (the one 1903 range end became 1904). No other suite uses 1903, and it is outside the exports
  guards (1900-01-01..02 and 1900-12-31..1902-12-31). The docstring now names the exports window, the
  setUpClass error spells out the manual cleanup, and README.md says 1903. Ran locally: treasurer, then exports,
  then treasurer again, all OK.
- **"Migration 019" is ambiguous; no `expenses` row in the schema table** (correctness low, verification low):
  fixed in sql/README.md. The section heading and the dropped-tables row use full filenames, the schema table
  has an `expenses` (019_expenses) row linking to the section, and "Adding a migration" says 019 has two files
  and the next number is 020. The header comment inside `019_expenses.sql` still says "Migration 019": it is
  left unchanged because editing an applied migration changes its checksum and scripts/db-migrate.sh refuses it.
