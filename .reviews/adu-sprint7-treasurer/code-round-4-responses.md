# Responses to round 4 (code)

Round 4 approved (all four auditors, no critical, high or medium; 1 low). Both round-3 findings were confirmed
resolved.

- **database/dbTreasurer.php header comment still says "migration 019"** (correctness low): accepted, not fixed
  in this PR. It is a comment only; sql/README.md (the reference for migrations) names the file in full. It will
  be corrected with the next change to that file (UF2-168 adds the expense writes there).
