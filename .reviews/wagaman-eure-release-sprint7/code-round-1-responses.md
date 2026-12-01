# Responses to round 1 (code)

Round 1 approved: no critical findings, 1 high, 5 medium, 7 low.

- The committed record says the drop was applied before it has run (verification high; security, data,
  correctness medium): accepted as an ordering, enforced at the push. The drop runs only after the
  owner confirms it for the four named tables on fresh pre-drop results. The branch is pushed only after
  the post-drop check passes (the four names absent, 18 base tables, the list equal to the pre-drop list
  minus exactly those four). If the drop is not run, the commit is changed to list only
  `019_expenses.sql` and the code gate is run again before any push. The pull request says the line was
  written first and when the drop was verified.
- Evidence and owner handoff live in the pull request (verification; medium): fixed there. The pull
  request carries the times, the statements as run, the before/after output, the captured definitions of
  the four tables and the post-merge steps for the owner.
- Verification steps not run before the gate (verification; medium): stated. Before the gate: 3 (guard,
  exit 0) and 4 (diff limited to the applied list and `.reviews/`), and the read-only half of 1. After
  the gate: the owner's confirmation, 2 and 6. In CI only: 5.
- Destructive step in the owner's signed-in session with no dump (security; low): accepted. Exactly the
  four statements of the migration file are run, with the session database confirmed first.
- Date in the header comment (correctness; low): fixed by check. If the drop runs on another UTC date the
  comment is corrected and the gate re-run.
- Comment does not name the pull request number; header says only the owner edits the file (data,
  correctness, security; low): accepted. The pull request title names both 019 files and says the edit
  was prepared by Claude Code at the owner's request.
- `expenses` verified by hand only, Sprint 7 queries never run on MySQL 8 (data; low): accepted. The
  owner's post-merge smoke test is a required step in the pull request.
- Teammate impact (verification; low): fixed. The pull request says no local action is needed.
