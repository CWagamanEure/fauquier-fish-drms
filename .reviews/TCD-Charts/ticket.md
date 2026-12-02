# TCD-Charts: Reports page charts and real dashboard Giving Trends

## Jira keys
Reports page follow-up requested by the product owner (Tristan) from hand-drawn sketches; no separate Jira
key. The branch predates its ticket review; this file describes what was built.

## Problem
Quoted request: "make the chart on the dashboard actually work and reports ... the giving [chart] look like the
first photo [stacked cash / non-cash bars per year with cash and non-cash trend lines; ranges 10 year, 5 year,
3 year, 1 year, this year by month, last year by month, last 12 months; totals, % difference between years,
average] the second photo is what donor table will look like [bars split into new, active, LYBUNT, SYBUNT,
inactive, with trend lines] ... campaign tab will just be a chart that compares the same campaign from last year
as far as total donations volunteer hours ... and amount of donations and then volunteer tab will just be a
simple chart comparing volunteer hours over this selected filter. The all campaigns filter at the top of the
page need to be moved inside the card and only appear when you select the campaigns tab and the information at
the bottom needs to be filled out".

## Scope
In: reports.php four tabs with real data, SVG charts drawn server-side, trend lines (least squares over complete
periods, projected one period ahead), tiles (raised, donors who gave, retention, hours), Download PDF = print,
dashboard Giving Trends from real data (last 3 months beside the same months last year).
Out: saved report exports, per-campaign goals chart.

## Approach
database/dbReports.php (queries), include/reportChart.php (SVG), reports.php, dashboard.php, css/reports.css,
tests/reports_integration.py (+ Makefile, ci.yml). Reports require reports view; dashboard chart requires
donations view. Campaign "same campaign last year" = the campaign whose name minus the year matches and that
started the year before.

## Acceptance criteria
1. Range select has 10/5/3 years, this year, last year, last 12 months; default 3 years.
2. Giving: stacked bars, two trend lines with projection, totals, % change, average.
3. Donors: per-period status breakdown and trends, totals with change.
4. Campaigns: campaign select only on this tab, inside the card; compares total, count and hours with last year.
5. Volunteers: hours chart for the range and top volunteers.
6. Tiles filled for the range. Dashboard chart shows real numbers.

## Verification plan
make test-reports, make test-auth, make test-donations, manual check of every tab and range.

## Risks
Donor status per period runs one query per bar (max 12). Uses only existing tables; no migration.
