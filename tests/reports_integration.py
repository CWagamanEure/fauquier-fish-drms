#!/usr/bin/env python3
"""Reports page and dashboard chart: ranges, trends, campaign comparison, and every tab loading."""
import json
import re
import secrets
import subprocess
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from auth_integration import Browser, ROOT, assert_no_php_errors_in  # noqa: E402

FIXTURES_PHP = r"""
require 'database/dbReports.php';
$req = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$con = connect();
$run = function ($sql, $types = '', ...$values) use ($con) {
    $stmt = $con->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    $stmt->close();
    return (int) $con->insert_id;
};
$out = null;
switch ($req['action']) {
    case 'periods':
        $out = report_periods($req['range'], $req['today']);
        break;
    case 'trend':
        $f = report_trend($req['values'], $req['complete']);
        $out = $f ? array_map($f, range(0, count($req['values']))) : null;
        break;
    case 'setup':
        $hash = password_hash($req['password'], PASSWORD_BCRYPT);
        $run('INSERT INTO dbpersons (id, name, first_name, last_name, password, role) VALUES (?, ?, ?, ?, ?, ?)',
             'ssssss', $req['user'], 'Report test', 'Report', 'Test', $hash, 'manager');
        $donor = $run("INSERT INTO donors (donor_type, `first`, `last`, is_active) VALUES ('individual', 'Rep', ?, 1)", 's', $req['marker']);
        $y = (int) date('Y');
        $old = $run("INSERT INTO dbevents (name, startDate, endDate, campaign_type, description) VALUES (?, ?, ?, 'cash', '')",
                    'sss', $req['marker'] . ' Drive ' . ($y - 1), ($y - 1) . '-03-01', ($y - 1) . '-03-31');
        $new = $run("INSERT INTO dbevents (name, startDate, endDate, campaign_type, description) VALUES (?, ?, ?, 'cash', '')",
                    'sss', $req['marker'] . ' Drive ' . $y, "$y-03-01", "$y-03-31");
        $run("INSERT INTO donations (donorID, donation_date, amount, eventID) VALUES (?, ?, 100, ?), (?, ?, 50, ?)",
             'isiisi', $donor, ($y - 1) . '-03-05', $old, $donor, ($y - 1) . '-03-06', $old);
        $run("INSERT INTO donations (donorID, donation_date, amount, eventID) VALUES (?, ?, 300, ?)", 'isi', $donor, "$y-03-05", $new);
        $run("INSERT INTO volunteer_hours (donor_id, campaign_id, activity_date, hours) VALUES (?, ?, ?, 4)", 'iis', $donor, $new, "$y-03-07");
        foreach (['noreports' => ['reports'], 'nodata' => ['donations', 'donors', 'campaigns']] as $suffix => $areas) {
            $run('INSERT INTO dbpersons (id, name, first_name, last_name, password, role) VALUES (?, ?, ?, ?, ?, ?)',
                 'ssssss', $req['user'] . '_' . $suffix, 'Report test', 'Report', 'Test', $hash, 'manager');
            foreach ($areas as $area) {
                $run('INSERT INTO user_permissions (user_id, area, can_view, can_edit, can_delete) VALUES (?, ?, 0, 0, 0)', 'ss', $req['user'] . '_' . $suffix, $area);
            }
        }
        $out = ['donor' => $donor, 'old' => $old, 'new' => $new];
        break;
    case 'status_total':
        $p = report_periods('y3');
        $st = report_donor_status($p);
        $last = count($p['periods']) - 1;
        $con2 = connect();
        $n = $con2->query("SELECT COUNT(DISTINCT donor) FROM (" . REPORT_GIFTS_SQL . ") g WHERE d <= CURDATE()")->fetch_row()[0];
        $out = ['buckets' => array_sum(array_map(fn($k) => $st[$k][$last], array_keys(REPORT_STATUSES))), 'donors' => (int) $n];
        break;
    case 'month_cash':
        $con2 = connect();
        $out = (float) $con2->query("SELECT COALESCE(SUM(amount), 0) FROM donations WHERE DATE_FORMAT(donation_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')")->fetch_row()[0];
        break;
    case 'compare':
        $out = report_campaign_compare((int) $req['id']);
        break;
    case 'teardown':
        $run('DELETE FROM volunteer_hours WHERE donor_id = ?', 'i', $req['donor']);
        $run('DELETE FROM donations WHERE donorID = ?', 'i', $req['donor']);
        $run('DELETE FROM dbevents WHERE id IN (?, ?)', 'ii', $req['old'], $req['new']);
        $run('DELETE FROM donors WHERE id = ?', 'i', $req['donor']);
        foreach (['', '_noreports', '_nodata'] as $suffix) {
            $run('DELETE FROM user_permissions WHERE user_id = ?', 's', $req['user'] . $suffix);
            $run('DELETE FROM dbpersons WHERE id = ?', 's', $req['user'] . $suffix);
        }
        break;
}
$con->close();
echo json_encode($out, JSON_THROW_ON_ERROR);
"""


def fixture(action, **payload):
    result = subprocess.run(["php", "-r", FIXTURES_PHP], input=json.dumps({"action": action, **payload}),
                            text=True, cwd=ROOT, capture_output=True)
    if result.returncode:
        print(result.stdout, result.stderr)
    result.check_returncode()
    return json.loads(result.stdout)


class ReportTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.marker = "Rpt" + secrets.token_hex(4)
        cls.user = "report_test_" + secrets.token_hex(5)
        cls.password = "Rpt9!" + secrets.token_hex(8)
        cls.ids = fixture("setup", user=cls.user, password=cls.password, marker=cls.marker)
        cls.addClassCleanup(fixture, "teardown", user=cls.user, **cls.ids)

    def setUp(self):
        self.browser = self.login(self.user)

    def login(self, user):
        browser = Browser()
        status, _, _ = browser.request("login.php", {"csrf_token": browser.token(), "username": user, "password": self.password})
        self.assertEqual(status, 303)
        return browser

    def get(self, path):
        status, _, body = self.browser.request(path)
        self.assertEqual(status, 200, path)
        assert_no_php_errors_in(self, body)
        return body

    def test_periods(self):
        p = fixture("periods", range="y3", today="2026-06-15")
        self.assertEqual([x["label"] for x in p["periods"]], ["2024", "2025", "2026"])
        self.assertEqual([x["complete"] for x in p["periods"]], [True, True, False])
        self.assertEqual((p["next"], p["by"]), ("2027", "year"))
        p = fixture("periods", range="this_year", today="2026-03-10")
        self.assertEqual([x["key"] for x in p["periods"]], ["2026-01", "2026-02", "2026-03"])
        self.assertEqual(p["periods"][-1]["end"], "2026-04-01")
        p = fixture("periods", range="last_12", today="2026-03-10")
        self.assertEqual((p["periods"][0]["key"], p["periods"][-1]["key"], len(p["periods"])), ("2025-04", "2026-03", 12))
        p = fixture("periods", range="last_year", today="2026-03-10")
        self.assertTrue(all(x["complete"] for x in p["periods"]))
        self.assertEqual(p["periods"][0]["start"], "2025-01-01")

    def test_trend_uses_complete_periods_and_projects_one_ahead(self):
        self.assertEqual(fixture("trend", values=[10, 20, 30, 1], complete=[True, True, True, False]), [10, 20, 30, 40, 50])
        self.assertIsNone(fixture("trend", values=[10, 1], complete=[True, False]))
        self.assertEqual(fixture("trend", values=[30, 10, 0], complete=[True, True, True])[-1], 0)   # never below zero

    def test_campaign_compares_with_last_years_campaign_of_the_same_name(self):
        out = fixture("compare", id=self.ids["new"])
        self.assertEqual(out["this"], {"total": 300, "gifts": 1, "hours": 4})
        self.assertEqual(out["last"], {"total": 150, "gifts": 2, "hours": 0})
        self.assertTrue(out["last_label"].startswith(self.marker))
        self.assertIsNone(fixture("compare", id=self.ids["old"])["last"])
        body = self.get(f"reports.php?tab=campaigns&campaign={self.ids['new']}")
        self.assertIn("+100% from", body)
        self.assertIn('name="campaign"', body)

    def test_campaign_select_only_on_campaigns_tab(self):
        for tab in ("giving", "donors", "volunteers"):
            self.assertNotIn('name="campaign"', self.get(f"reports.php?tab={tab}"))

    def test_every_tab_and_range_loads(self):
        for tab in ("giving", "donors", "campaigns", "volunteers"):
            for rng in ("y10", "y5", "y3", "this_year", "last_year", "last_12"):
                with self.subTest(tab=tab, range=rng):
                    body = self.get(f"reports.php?tab={tab}&range={rng}")
                    self.assertRegex(body, r'Raised</p><p class="num">\$[\d,]+')
                    if tab != "campaigns":
                        self.assertTrue('<svg class="rp-chart"' in body or "Nothing recorded in this range yet." in body)

    def test_dashboard_chart_uses_real_months(self):
        body = self.get("dashboard.php")
        labels = re.findall(r'<span class="x-label">([^<]+)</span>', body)
        self.assertEqual(len(labels), 6)
        self.assertTrue(labels[-1].endswith("*"))   # the current month is marked as partial
        cash = fixture("month_cash")
        self.assertIn(f"{labels[-1]}: cash ${cash:,.0f}", body)
        self.assertIn("More in Reports", body)

    def test_donor_status_groups_cover_every_donor(self):
        out = fixture("status_total")
        self.assertEqual(out["buckets"], out["donors"])

    def test_permission_gates(self):
        status, _, body = self.login(self.user + "_noreports").request("reports.php")
        self.assertEqual(status, 200)
        self.assertIn("Your account cannot view reports.", body)
        self.assertNotIn('<svg class="rp-chart"', body)
        browser = self.login(self.user + "_nodata")
        for tab, text in (("giving", "cannot view donations"), ("donors", "cannot view donors"), ("campaigns", "cannot view campaigns")):
            with self.subTest(tab=tab):
                _, _, body = browser.request(f"reports.php?tab={tab}")
                self.assertIn(text, body)
                self.assertNotIn(self.marker, body)
        _, _, body = browser.request("reports.php?tab=volunteers")
        self.assertIn("names are hidden", body)
        self.assertRegex(body, r'Raised</p><p class="num">&mdash;')
        _, _, body = browser.request("dashboard.php")
        self.assertIn("No access to donations", body)


if __name__ == "__main__":
    unittest.main(verbosity=2)
