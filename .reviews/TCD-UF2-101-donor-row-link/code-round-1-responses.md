# UF2-101 code review: responses

Run by Claude at the author's request with the review-swarm auditor prompts; not the Workflow tool. See code-approved.json run_note.

## Round 1

No critical: 1 high, 2 medium, 3 low. All high and medium findings were fixed in the commits after the first push, with tests added; lows were fixed where cheap.

- **Double-click (or triple-click) to copy a name or email navigates away** (correctness, medium).
- **Ctrl-click may select a cell in Firefox instead of opening a new tab** (correctness, low).
- **HTML comment and profile URL repeated for every row** (correctness, low).
- **New <tr class="row-link"> markup breaks the donor integration tests (make test-donors)** (verification, high).
- **Double-clicking to select a word in a row navigates instead of selecting** (verification, medium).
- **Explanatory HTML comment is printed once per donor row** (verification, low).

## Round 2

Approved: 0 critical, 0 high, 2 medium, 4 low. The auditors confirmed every round-1 finding resolved. Remaining notes are about records and edge cases, accepted:

- **250 ms wait shorter than OS double-click interval** (correctness, low). Accepted.
- **Ticket scope no longer describes the code** (correctness, low). Accepted.
- **Shift-click not handled like a link** (correctness, low). Accepted.
- **ticket.md is stale** (verification, medium). Accepted.
- **No ticket-approved.json: ticket gate skipped** (verification, medium). Accepted.
- **Click behaviour verified only by hand, not recorded** (verification, low). Accepted.
