# TCD-itemValue-fix: item values by fiscal year, auto-filled estimated value

## Jira keys
Follow-up to UF2-170 (Item values). Requested directly by the product owner (Tristan); no separate Jira key.
This branch predates its ticket review; the ticket gate is skipped and this file describes what was built.

## Problem
Item values had one rate per category for all donations. Rates must differ by fiscal year: "2024-2018 can be
one rate but 2025 and 2026 need to be their own years where the user can set their own rate and need to have a
button to add a new year." Also: "I want the item value to be applied first unless the user says otherwise"
(new non-cash donations fill their estimated value from the rate, and the user can type over it).

## Scope
In: fiscal year = calendar year; oldest year tab = "2024 and earlier"; 2025 and 2026 own tabs; "+ Add <next year>"
up to next calendar year; Apply only changes gifts received in the selected year's range; addDonation.php
fills Estimated value from the rate for the gift's category and year until the user types a value.
Out: deleting years, per-year category lists, back-filling existing gifts automatically.

## Approach
- sql/migrations/021_item_value_years.sql: item_value_years, item_value_year_rates; old values copied to 2024-2026.
- database/dbItemValues.php: year list, ranges, list/apply per year, add year, all rates for the form.
- itemValues.php + css: year tabs, add-year button, year-scoped Apply.
- addDonation.php + js/addDonation.js + css/donation.css: ITEM_RATES JSON and client-side fill.
- tests/donations_integration.py: year isolation, add year, gates.

## Acceptance criteria
1. Tabs "2024 and earlier", 2025, 2026 and "+ Add 2027"; each year keeps its own rate per category.
2. Apply on a year changes only gifts received in that year (oldest tab: everything through Dec 31 2024).
3. Add year adds max+1, refuses past next calendar year (422), requires donations edit.
4. Viewer cannot Apply or add a year.
5. Add donation fills Estimated value = rate x quantity (per item) or x pounds (per lb) for the gift's year and
   category; a typed value is never overwritten; no rate leaves the field blank; edit mode keeps stored values.

## Verification plan
make test-donations, make test-auth, make test-deploy; manual check of itemValues.php and addDonation.php.

## Risks
Migration 021 must run on SiteGround with 020. Another branch adds 022; numbering does not collide.
