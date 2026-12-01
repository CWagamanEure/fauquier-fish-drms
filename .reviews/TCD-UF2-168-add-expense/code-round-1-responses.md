# UF2-168 code review: responses

Run by Claude at the author's request with the review-swarm auditor prompts; not the Workflow tool. See code-approved.json run_note.

## Round 1

No critical: 2 high, 3 medium, 7 low. All high and medium findings were fixed in the commits after the first push, with tests added; lows were fixed where cheap.

- **campaign_id is checked and saved through an (int) cast, so non-numeric input is accepted** (data, low).
- **Nothing stops a double submit from saving two identical expense rows** (data, low).
- **Campaign id is validated with an (int) cast instead of ctype_digit, so malformed ids save against a different campaign** (correctness, medium).
- **Add-expense gate is donations edit only, unlike the codebase's view+edit convention** (correctness, medium).
- **TREASURER_MONEY_PATTERN duplicates DONATION_NUMBER_PATTERN** (correctness, low).
- **Post-save redirect uses PHP's default 302; sibling handlers use an explicit 303** (correctness, low).
- **Save gate checks donations edit only, not view+edit as the documented write contract requires** (verification, high).
- **No committed tests for any UF2-168 acceptance criterion; make test-auth and make test-treasurer not run** (verification, high).
- **sql/README.md still says expenses.category is free text until UF2-168; README test description not updated** (verification, medium).
- **Campaign id is matched after an (int) cast, so '3abc' or '3.9' passes as campaign 3** (verification, low).
- **Amount normalisation strips commas anywhere** (verification, low).
- **Post-merge steps and ticket verification notes** (verification, low).

## Round 2

Approved: 0 critical, 0 high, 0 medium, 3 low. The auditors confirmed every round-1 finding resolved. Remaining notes are about records and edge cases, accepted:

- **Ticket cites migrations 001-020** (data, low). Accepted.
- **Ticket text describes round-1 gate and old base branch** (correctness, low). Accepted.
- **Ticket record out of date after dev merge and fixes** (verification, low). Accepted.
