# UF2-169: Fix: Welcome Charity

Branch `TCD-UF2-169-welcome-name`, by Tristan Chavez-Duran, off `origin/dev` (e920a23).

## Jira keys

UF2-169 (Sprint-7). Jira text: "Sprint 7 task (from the sprint planning sheet)."

## Problem

`dashboard.php` hard-codes "Administrator" and "Welcome back, Charity!" for every user.

## Scope

In: `dashboard.php` reads `$fishnetUser` (set by the layout): first name, else full name, else no name
("Welcome back!"); role via `user_role_label()` from `database/dbUsers.php`. Both escaped with `h()`.
Out: the rest of the dashboard.

## Acceptance criteria

fish.admin sees "Administrator / Welcome back, Dana!", fish.manager "Manager / ... Mia!", fish.viewer "Read only / ... Vic!".

## Verification

`php -l dashboard.php`; logged in as the three users above and checked the welcome row (passed). Verification ran on a local MariaDB 10.11 (casadb + migrations 001-020 + demo seed) with `php -S`; Docker images
could not be pulled, so `make test-*` suites were not run.

## Risks

None known; one extra `require_once` with no queries.

## Review gate

`/review-swarm ticket` and `/review-swarm code` were NOT run: the session that wrote this branch had no Workflow
tool. Run both before pushing (CLAUDE.md); the pre-push hook will block the push until `code-approved.json` exists.
