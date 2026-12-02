
# Rappahannock CASA 


## Local development with Docker

Install and start Docker Desktop. Clone this repository into a Docker-shared
folder, such as `~/Projects/fauquier-fish-drms` on macOS. XAMPP and `htdocs`
are not required. From the project folder:

```bash
make dev
```

`make dev` creates `.env` from `.env.example` only if it is missing, builds the
containers, and starts the services in the background. Existing `.env` settings
are preserved. Run `make` to list commands; use `make stop`, `make status`, and
`make logs` to stop services, inspect them, or follow logs. No host PHP, Python,
Poetry, or npm install is needed. The Makefile in `ai-email-gen/` is only for the
optional AI integration, not for starting this application.

Without Make, copy `.env.example` to `.env` once, then run
`docker compose up -d --build --wait --wait-timeout 180`. You can edit `.env`
before the first start to choose local database passwords or change ports.

- Website: http://localhost:8080/
- phpMyAdmin: http://localhost:8081/ (use DB_USER and DB_PASSWORD from .env)
- Assignment login: username `vmsroot`, password `vmsroot`.

The database and application user are created automatically. On the first start,
`sql/casadb.sql` is imported automatically. To start from an existing database,
export it first, save it in `.local/docker-seed/001-fishdb.sql`, and set
`DB_SEED_FILE=./.local/docker-seed/001-fishdb.sql` in `.env` before the first start.
Local exports and `.env` are ignored by Git. Docker and XAMPP databases are
separate copies; subsequent changes do not synchronize.

Database data persists in a Docker volume. `docker compose stop` stops the stack;
`docker compose up -d` starts it again. `docker compose down` also preserves data.
**Do not use `docker compose down -v` unless you intend to delete the database.**
Changing credentials or the seed file after initialization does not update an
existing database volume.

PHP edits appear immediately through the project folder mount. Rebuild after
changing the Dockerfile or Python dependencies. Check status with
`docker compose ps` and troubleshoot with `docker compose logs --tail=100`.
If ports are occupied, change APP_PORT or PHPMYADMIN_PORT in `.env`.

PHP and Python read DB_HOST, DB_NAME, DB_USER and DB_PASSWORD. Without environment
variables they retain the local XAMPP fishdb defaults. Docker sessions use a
separate cookie and storage directory to avoid XAMPP session conflicts.
The Python report/import/export dependencies are installed in the web container.
Optional AI/email integrations still require their own API/SMTP configuration;
no Ollama model server or external account is provisioned by this stack.

This Compose setup is for local development; services bind to localhost only.

## Change review process

Every change goes through the four-auditor review swarm twice, on the ticket draft and on the code,
before it is pushed. `make dev` installs the pre-push hook that guards against pushing unreviewed code;
a human review is the real control. Two GitHub Actions checks report on every pull request: `record`
says whether a review-swarm record is present (advisory since 2026-10-20) and `tests`
(`.github/workflows/ci.yml`) runs the PHP syntax check, `make test-hours`, `make test-campaigns`, `make test-outreach`, `make test-comms`, `make test-exports`, `make test-treasurer`, `make test-reports`, `make test-imports`, `make test-users`, `make test-donations`, `make test-gate`, and `make test-deploy`, so a PR needs no tooling on the author's machine. Read
`docs/process/change-review-process.md` before starting work.

## Database migrations

Schema changes are versioned in `sql/migrations/` and applied by `make migrate`, which
`make dev` runs after the containers are healthy. The compose seed file only runs when the
database volume is first created, so existing local databases get new tables and columns
from migrations, not from re-importing a dump. `make seed-demo` loads optional FISH demo
donors, donations, hours and communications for local page work. See `sql/README.md` for how
to add a migration.
## Data imports

Data & Imports (`dataImports.php`) takes the templates in `templates/` (donors, cash donations, non-cash
donations, volunteer hours, communications) as `.xlsx` or `.csv`, at most 2 MB and 2000 rows.
`importHandler.php` checks every row with the same validate functions as the add pages and stores the
result (migration 018); `importPreview.php` shows what is ready, what has errors and what looks like a
duplicate, and nothing is saved until Import. Problem rows can be fixed on the check page or skipped:
Skip moves a row to Needs review on Data & Imports so the rest of the file can be imported, and the dashboard box
counts those rows and links to them. In Needs review, Fix imports the row as soon as it passes, Import anyway
imports a possible duplicate, and Discard drops the row. An upload where no row passed stays at the check step: open it from Recent imports.
Reading `.xlsx` needs PHP's zip extension (in the Docker image; in XAMPP enable `extension=zip` in
php.ini); CSV works without it. When a gift, hours or communication row's donor is not in
FISH Net yet, its Fix page offers "Add this donor" (needs donors edit), which creates the donor, puts the new
Donor ID in the row and re-checks or imports it.

## Authentication (UF2-2 / UF2-4)

Log in at `login.php` (username first, then password) and sign out with **Log Out** in the
FISH NET top bar. Staff accounts live in `dbpersons`: `role` (admin / manager / staff /
viewer) and `status` (active / inactive) come from migration 001, and `accessLevel`
(1 standard, 2 manager, 3 super-admin) is kept in step with the role for the legacy page gate.
Inactive accounts cannot log in, and every protected request re-reads the account and its
permission rows, so deactivating a user or changing their role or per-area permissions takes
effect on their next request; no session is terminated and no sign-out is needed.

Login matches the HTML-encoded username representation used by registration, so users
enter their original username, including punctuation. The first login step accepts any
username without checking the database, so the page never confirms which accounts exist.

Protected PHP entry points call `require_authentication()` from `include/auth.php` before
producing output or touching data; `include/fishnet-layout.php` does this for every FISH
page. Handlers enforce the same access level as their forms. Every authenticated POST must
carry the form token: forms include it with `auth_csrf_field()`, JavaScript callers send it in
an `X-CSRF-Token` header, and `require_authentication()` rejects anything else with 403.
Deleting users and uploaded documents is POST-only. Login rotates the session ID;
sign-out requires a form token, destroys the session and expires its cookie, and visiting
`logout.php` directly shows a confirmation form. Authentication responses are not cached.
Report, export, import and email handlers release their session locks during long
operations so sign-out completes immediately, and imports save their result only if the
original session is still authenticated when processing finishes (the Data & Imports importer,
`importHandler.php`, keeps its session open while it saves a file's rows, at most 2000, so a sign-out
waits for it). Stored report files, legacy exports, uploaded documents and outreach photos (download.php?type=outreach&id=, communications view) are served through download.php; the Data & Imports CSV exports are generated
and streamed by `exportData.php` and follow each export's own permission (the cash and non-cash exports follow
donations view, the volunteer hours, donor emails and donor list exports follow donors view, so a `viewer` can download the email list and the donor list (contact details, giving status and last gift date, no amounts); the donor totals export needs both donations view and donors view (lifetime cash total, gross before fees, non-cash counts, items and estimated value, volunteer shifts and hours per active donor; a legacy gift with no parsed date counts in the totals but not in First / Last gift); the LYBUNT and SYBUNT contact list follows donors view (active donors whose last gift, cash or non-cash, was 12-24 months ago (LYBUNT) or 24-36 months ago (SYBUNT), rolling from today as on the donor list, so a donor who gave in the last 12 months is not in it; Inactive, Do not contact and deactivated donors are left out; a legacy gift with an unparsed date does not count toward status; no amounts); the tax receipts export also needs both (one row per donor with a cash gift dated in, or an item gift received in, the chosen year: address, main contact, Mail receipts, Do not contact and Active flags, cash count and gross total, a "Gifts with no amount" count for legacy gifts with no amount, which are not in the total, and the year's items; deactivated donors are included and gifts to the anonymous donor are not, so its totals need not match the cash export's; a legacy gift with no parsed date is in no year); the emails export leaves out Do not contact and deactivated donors and shows Email updates as a column without filtering on it; the 'Data imports' permission area governs imports only); direct file URLs are denied by Apache
(`docker/apache.conf` and the `.htaccess` files, which must be preserved on other hosts).
Rebuild the web image with `make dev` after pulling this change. Existing sessions must log
in again.

Every signed-in account also has per-area permissions (`user_permissions`, seeded from its role's
preset and editable per user on the Manage Users pages): the donor pages let a `viewer` read but not add
or edit donors, and `staff`, `manager` and `admin` edit them. Donors cannot be deactivated from the UI (the
action was removed); donors deactivated earlier stay hidden from the list. The donation pages
(`donations.php`, `addDonation.php`, `viewDonation.php`) need the `donations` area: a `viewer` sees the list
and each gift read-only, and `staff`, `manager` and `admin` also record and edit gifts (which also needs
`donors` view, to pick the donor); without `donations` view the donor profile hides its Cash and Non-cash
tabs. Volunteer hours (`addHours.php`, `hours.php`, the profile's Volunteer tab) use the `donors` area:
logging and editing hours needs `donors` view and edit (`staff`, `manager`, `admin`), deleting an entry also
needs `donors` delete (`manager`, `admin`), and a `viewer` sees each entry read-only. Logging a one-on-one
communication (`addCommunication.php`, the profile's and dashboard's "+ Log communication") needs
`communications` view and edit plus `donors` view (`staff`, `manager`, `admin`); a `viewer` sees the form
read-only, and without `communications` view the donor profile hides its Communications tab rows. Accounts without rows
fall back to their role's preset. Manage Users (`manageUsers.php`, `addUser.php`, `editUser.php`,
`userPassword.php`) needs the `users` area: `manager` sees the list read-only, `admin` adds accounts, edits
names, email, role and per-area boxes, sets passwords, and deactivates or reactivates (an inactive account
cannot sign in and its open session ends on its next request; its records are kept). Changing the role
resets the boxes to that role's preset. Only an admin manages admin accounts, nobody deactivates their own,
and the last active administrator (`vmsroot` not counted) cannot be demoted or deactivated. 
Outreach posts (the Outreach tab of `communications.php`, `viewCommunication.php`, and the Outreach choice on
`addCommunication.php`) use the same area: viewing needs `communications` view; logging needs `communications`
edit plus `donors` view; updating a post's results or photo needs `communications` edit; deleting a post needs
`communications` delete (`manager`, `admin`). Photos are up to 5 MB, so PHP's `upload_max_filesize` and
`post_max_size` must allow that on every host.

With `make dev` running, `make test-auth` runs `tests/auth_integration.py` against the real
PHP/MariaDB stack. It creates uniquely named temporary accounts and files and removes them
afterwards, covering anonymous access, credential validation, registration-to-login, legacy
account migration, role-appropriate navigation, private downloads, session rotation, form
tokens, Unicode boundaries, concurrent sign-out and session reuse after logout, and that every PHP
entry point is listed as protected or explicitly unguarded. `make test-donors`
(after `make seed-demo`) runs `tests/donors_integration.py`: the donor list, profile tabs, add and edit
against the real tables (and that a stray deactivate request changes nothing), plus the per-role write gate
and the `donor_contacts` constraints, backfill and demo contacts (UF2-129). `make test-users` (after
`make seed-demo`) runs `tests/users_integration.py`: the Manage Users list, add, edit, permissions, role
change, deactivate, reactivate, password change and the admin protections; it prints each write's elapsed
time and asserts the Jira limits only when `USERS_TIMING_STRICT=1` (the Make target sets it from the
environment, CI leaves it unset). `make test-donations` (after `make seed-demo`) runs
`tests/donations_integration.py`: the donations list and tiles, adding, viewing and editing cash and non-cash
gifts (including legacy rows with missing fields), validation, the campaign figures on the form, the donor
profile shortcuts and the permission gates, on donors, campaigns and gifts it creates and removes itself; it
asserts the Jira save-to-display limits only when `DONATIONS_TIMING_STRICT=1`. `make test-hours` (after
`make seed-demo`) runs `tests/volunteer_hours_integration.py`: logging hours (including hours from the
shift times and the same shift for several volunteers), validation, viewing and editing an entry with its
change history, delete, the profile's Volunteer tab and the permission gates, on donors, campaigns and
entries it creates and removes itself. `make test-comms` (after `make seed-demo`) runs
`tests/communications_integration.py`: the one-on-one form's donor search (preselect, re-render, no donor names without donors view), person
contacted and campaign lists,
saving (including "Someone else" and the follow-up rules), validation, the profile's Communications tab and
the permission gates, on donors, campaigns and users it creates and removes itself. `make test-exports` (after
`make seed-demo`) runs `tests/exports_integration.py`: the cash (UF2-133) and non-cash (UF2-134) donations
CSVs, the volunteer hours CSV (UF2-138), the donor emails CSV (UF2-132), the donor list CSV (UF2-136), the donor
totals CSV (UF2-135), the tax receipts CSV (UF2-137) and the LYBUNT and SYBUNT contact list (UF2-139) from Data & Imports: date ranges, columns, formula escaping, error redirects, the emails export's
opt-out rules and permission gates, on gifts and hours entries dated in 1901 (one on 1900-12-31; setup refuses to run if anything it did not make is dated 1900-12-31..1902-12-31 or 1900-01-01..02), six donors with gifts dated 6, 18 or
30 months ago (for giving status and the LYBUNT and SYBUNT list, including a Do not contact, a deactivated and an organization donor), and donors that it creates and removes itself. `make test-reports` runs `tests/reports_integration.py`: the Reports date ranges, trend lines, donor status groups, the same-campaign-last-year comparison, every tab and range, the permission gates and the dashboard Giving Trends chart, on a donor, campaigns and users it creates and removes itself. `make test-imports` runs `tests/imports_integration.py`: Skip to Needs review, importing the rest, Fix and Import anyway from Needs review, Discard, Add this donor (prefill, errors, duplicate email, double submit) and the dashboard count, on CSV uploads and donors it creates and removes itself. `make test-treasurer` (after
`make seed-demo`) runs `tests/treasurer_integration.py`: the Treasurer log of cash donations and expenses, the
Money in / Money out / Net / Entries cards, the fund and show filters, date fallback, the year chart and the
permission gate, plus the add-expense form (UF2-168: saving, validation, the view+edit gate and the form token), on donors, campaigns, gifts and expenses dated in 1903 (or today, asserted as a change) that it
creates and removes itself. Run them only against a local development database.
`make test-outreach` runs `tests/outreach_integration.py` (outreach posts: channels with one link each, posted-by, active campaigns, photo upload, replace and remove with its private download, the list's search, filters, sorting and date range, updating results, and delete).

## Purpose
This project is the result of a semester's worth of collaboration among UMW students. The goal of the project was to create a web application that better suits the needs of Rappahannock CASA, specifically as a system to manage their donors. 

## Authors
In Fall 2025, the Fredericksburg SCPA Volunteer Management Web Application code was adapted to develop the Rappahannock CASA Web Application. Numerous existing database tables were retained with modifications or renamed, while new tables were introduced as needed. Certain files and functionalities from the original system were integrated, while additional features were designed specifically for the Rappahannock CASA Web Application. The team responsible for these updates and enhancements included Garrett Mckenzie, Ethan Bostick, Joshua Byrne, Max Redman, Carter Walker, and James Heathcock.

## User Types


## Features


## Design Documentation
Several types of diagrams describing the design of CASA, including sequence diagrams and use case diagrams, are available. Please contact Dr. Polack for access.

## "localhost" Installation


## Reset root user credentials


## Platform


### SiteGround Dashboard


### Localhost to Siteground

A push to `main` deploys the site to SiteGround through `.github/workflows/deploy.yml` (once the owner has
enabled it). The database is not deployed. Setup, the migration release rule and the limits are in
`docs/deploy-siteground.md`; `make test-deploy` (on a Mac `make test-deploy-docker`) tests the deploy script.

### Clearing the SiteGround cache
#### Chrome


#### Safari

# TODO just tailwind?
### External Libraries and APIs


# TODO make sure we didn't already fix any of these, add any new
### Potential Improvements


## License
The project remains under the [GNU General Public License v3.0](https://www.gnu.org/licenses/gpl.txt).

## Acknowledgements
Thank you to Dr. Polack and Fredericksburg SPCA for the opportunity to work on this project.
