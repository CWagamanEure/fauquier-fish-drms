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
        $out = ['donor' => $donor, 'old' => $old, 'new' => $new];
        break;
    case 'compare':
        $out = report_campaign_compare((int) $req['id']);
        break;
    case 'teardown':
        $run('DELETE FROM volunteer_hours WHERE donor_id = ?', 'i', $req['donor']);
        $run('DELETE FROM donations WHERE donorID = ?', 'i', $req['donor']);
        $run('DELETE FROM dbevents WHERE id IN (?, ?)', 'ii', $req['old'], $req['new']);
        $run('DELETE FROM donors WHERE id = ?', 'i', $req['donor']);
        $run('DELETE FROM dbpersons WHERE id = ?', 's', $req['user']);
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
        self.browser = Browser()
        status, _, _ = self.browser.request("login.php", {"csrf_token": self.browser.token(), "username": self.user,
                                                          "password": self.password})
        self.assertEqual(status, 303)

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
                    self.assertNotIn("&mdash;</p><p class=\"sub\">Last", body)
                    self.assertRegex(body, r'Raised</p><p class="num">\$[\d,]+')
                    if tab != "campaigns":
                        self.assertIn('<svg class="rp-chart"', body)

    def test_dashboard_chart_uses_real_months(self):
        body = self.get("dashboard.php")
        self.assertNotIn("Sept 2025", body)
        labels = re.findall(r'<span class="x-label">([^<]+)</span>', body)
        self.assertEqual(len(labels), 6)
        self.assertIn("More in Reports", body)


if __name__ == "__main__":
    unittest.main(verbosity=2)
