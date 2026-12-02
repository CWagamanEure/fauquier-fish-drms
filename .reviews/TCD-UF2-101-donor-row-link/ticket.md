# UF2-101: Clicking a donor row should open that donor's profile

Branch `TCD-UF2-101-donor-row-link`, by Tristan Chavez-Duran, off `origin/dev` (e920a23).

## Jira keys

UF2-101 (Donors, Sprint-6). Jira text: "In the donor list, clicking on a donor line should take the user to that
donor's profile."

## Problem

On `donor.php` only the small "Select" link opens a profile; clicking anywhere else on the row does nothing.

## Scope

In: each donor row gets `class="row-link" data-href="donorProfile.php?id=N"` (id cast to int); new
`js/rowLink.js` opens it on click, ignores clicks on links/buttons/inputs and clicks that end a text selection,
opens a new tab on Ctrl/Cmd-click or middle click; `css/donor.css` gives `tr.row-link` a pointer cursor.
"Select" stays as the keyboard and no-JavaScript path. Out: other tables.

## Acceptance criteria

Clicking any cell of a donor row opens that donor's profile; selecting text in a row does not navigate; the
"No donors match" row is not clickable.

## Verification

`php -l donor.php`, `node --check js/rowLink.js`; donor list renders 8 row links with valid profile URLs (200).
Click behaviour itself was not browser-tested here; check it by hand. Verification ran on a local MariaDB 10.11 (casadb + migrations 001-020 + demo seed) with `php -S`; Docker images
could not be pulled, so `make test-*` suites were not run.

## Risks

Small JS file on one page; no server change.

## Review gate

`/review-swarm ticket` and `/review-swarm code` were NOT run: the session that wrote this branch had no Workflow
tool. Run both before pushing (CLAUDE.md); the pre-push hook will block the push until `code-approved.json` exists.
