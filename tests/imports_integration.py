#!/usr/bin/env python3
"""Imports: Skip sends a row to Needs review, Add donor on the Fix page, and the dashboard review count."""
import csv
import io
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
require 'database/dbinfo.php';
$req = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$con = connect();
$out = null;
$run = function ($sql, $types = '', ...$values) use ($con) {
    $stmt = $con->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : null;
    $stmt->close();
    return $rows;
};
switch ($req['action']) {
    case 'setup':
        $hash = password_hash($req['password'], PASSWORD_BCRYPT);
        $run('INSERT INTO dbpersons (id, name, first_name, last_name, password, role) VALUES (?, ?, ?, ?, ?, ?)',
             'ssssss', $req['user'], 'Import test', 'Import', 'Test', $hash, 'manager');
        $run("INSERT INTO donors (donor_type, `first`, `last`, email, is_active) VALUES ('individual', 'Known', ?, ?, 1)",
             'ss', $req['marker'], $req['marker'] . '.known@example.com');
        $out = ['known' => (int) $con->insert_id];
        $run('INSERT INTO dbpersons (id, name, first_name, last_name, password, role) VALUES (?, ?, ?, ?, ?, ?)',
             'ssssss', $req['user'] . '_v', 'Import viewer', 'Import', 'Viewer', $hash, 'viewer');
        break;
    case 'row':
        $out = $run('SELECT status, review_kind, problem, data, record_id FROM import_rows WHERE id = ?', 'i', $req['id'])[0];
        break;
    case 'rows':
        $out = $run('SELECT r.id, r.sheet_row, r.status FROM import_rows r JOIN import_batches b ON b.id = r.batch_id
                     WHERE b.file_name = ? ORDER BY r.sheet_row', 's', $req['file']);
        break;
    case 'donors':
        $out = $run('SELECT id, `first`, `last`, email FROM donors WHERE `last` = ? OR `last` LIKE ? ORDER BY id',
                    'ss', $req['marker'], $req['marker'] . '%');
        break;
    case 'gift_donor':
        $out = $run('SELECT donorID FROM donations WHERE id = ?', 'i', $req['id'])[0]['donorID'] ?? null;
        break;
    case 'teardown':
        $like = $req['marker'] . '%';
        $run('DELETE d FROM donations d JOIN donors o ON o.id = d.donorID WHERE o.`last` = ? OR o.`last` LIKE ?', 'ss', $req['marker'], $like);
        $run('DELETE FROM donors WHERE `last` = ? OR `last` LIKE ?', 'ss', $req['marker'], $like);
        $run('DELETE FROM import_batches WHERE file_name LIKE ?', 's', $like);
        $run('DELETE FROM dbpersons WHERE id IN (?, ?)', 'ss', $req['user'], $req['user'] . '_v');
        break;
}
$con->close();
echo json_encode($out, JSON_THROW_ON_ERROR);
"""

CASH_HEADINGS = ["Donation date", "Donor email", "Donor ID", "Donor first name", "Donor last name", "Amount", "Fee",
                 "Payment method", "Platform", "Check number", "Deposit date", "Campaign", "In honor of",
                 "Send receipt", "Reason / notes"]


def fixture(action, **payload):
    result = subprocess.run(["php", "-r", FIXTURES_PHP], input=json.dumps({"action": action, **payload}),
                            text=True, cwd=ROOT, capture_output=True)
    if result.returncode:
        print(result.stdout, result.stderr)
    result.check_returncode()
    return json.loads(result.stdout)


class ImportReviewTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.marker = "Imp" + secrets.token_hex(5)
        cls.user = "import_test_" + secrets.token_hex(5)
        cls.password = "Imp9!" + secrets.token_hex(8)
        cls.ids = fixture("setup", user=cls.user, password=cls.password, marker=cls.marker)
        cls.addClassCleanup(fixture, "teardown", marker=cls.marker, user=cls.user)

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

    def post(self, data, token_from="dataImports.php"):
        status, headers, body = self.browser.request("importHandler.php", {"csrf_token": self.browser.token(token_from), **data})
        assert_no_php_errors_in(self, body)
        self.assertEqual(status, 303, body[:300])
        return headers["Location"]

    def upload(self, rows):
        """Uploads a cash CSV; returns (file name, batch id, rows by sheet row)."""
        name = self.marker + "-" + secrets.token_hex(3) + ".csv"
        out = io.StringIO()
        writer = csv.writer(out)
        writer.writerow(CASH_HEADINGS)
        for r in rows:
            writer.writerow([r.get(h, "") for h in CASH_HEADINGS])
        boundary = "imp" + secrets.token_hex(8)
        parts = []
        for key, value in (("csrf_token", self.browser.token("dataImports.php")), ("action", "upload"), ("type", "cash")):
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n')
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\n'
                     f'Content-Type: text/csv\r\n\r\n{out.getvalue()}\r\n--{boundary}--\r\n')
        status, headers, body = self.browser.request("importHandler.php", "".join(parts).encode(),
                                                     {"Content-Type": "multipart/form-data; boundary=" + boundary})
        self.assertEqual(status, 303, body[:300])
        batch = int(re.search(r"importPreview\.php\?id=(\d+)", headers["Location"]).group(1))
        return name, batch, {r["sheet_row"]: r for r in fixture("rows", file=name)}

    def gift(self, **cells):
        amount = f"{secrets.randbelow(9000) + 100}.{secrets.randbelow(90) + 10}"
        return {"Donation date": "11/15/2026", "Amount": amount, "Payment method": "cash", "Platform": "in_person", **cells}

    def review_count(self):
        body = self.get("dashboard.php")
        self.assertIn('href="dataImports.php#needs-review"', body)
        return int(re.search(r'Imports need review</p>\s*<p class="big">([\d,]+)</p>', body).group(1).replace(",", ""))

    def test_skip_then_import_rest_then_add_donor_from_needs_review(self):
        before = self.review_count()
        unknown_last = self.marker + "New"
        name, batch, rows = self.upload([self.gift(**{"Donor email": self.marker + ".known@example.com"}),
                                         self.gift(**{"Donor first name": "Zed", "Donor last name": unknown_last})])
        good, bad = rows[2]["id"], rows[3]["id"]
        self.assertEqual([rows[2]["status"], rows[3]["status"]], ["ready", "error"])

        # Skip sends the bad row to Needs review; the good row still imports.
        location = self.post({"action": "skip", "row": bad, "back": "preview"}, f"importPreview.php?id={batch}")
        self.assertIn("review=later", location)
        self.assertEqual(fixture("row", id=bad)["status"], "review")
        body = self.get(f"importPreview.php?id={batch}")
        self.assertIn("Skipped for now", body)
        self.post({"action": "import", "batch": batch}, f"importPreview.php?id={batch}")
        self.assertEqual(fixture("row", id=good)["status"], "imported")
        self.assertEqual(fixture("row", id=bad)["status"], "review")

        # It waits on Data & Imports and counts on the dashboard.
        body = self.get("dataImports.php")
        self.assertIn('id="needs-review"', body)
        self.assertIn(f"importFix.php?row={bad}", body)
        self.assertIn('value="discard"', body)
        self.assertEqual(self.review_count(), before + 1)

        # The Fix page offers Add donor, started with the row's name.
        body = self.get(f"importFix.php?row={bad}")
        self.assertIn('id="add-donor"', body)
        self.assertIn('value="Zed"', body)
        self.assertIn(f'value="{unknown_last}"', body)
        self.assertNotIn('form="skipForm"', body)
        location = self.post({"action": "add_donor", "row": bad, "type": "Individual", "first": "Zed", "last": unknown_last,
                              "email": unknown_last.lower() + "@example.com", "state": "VA"}, f"importFix.php?row={bad}")
        self.assertTrue(location.startswith("dataImports.php"), location)
        self.assertIn("review=imported", location)
        row = fixture("row", id=bad)
        self.assertEqual(row["status"], "imported")
        donor = [d for d in fixture("donors", marker=self.marker) if d["last"] == unknown_last]
        self.assertEqual(len(donor), 1)
        self.assertEqual(json.loads(row["data"])["Donor ID"], str(donor[0]["id"]))
        self.assertEqual(fixture("gift_donor", id=row["record_id"]), donor[0]["id"])
        self.assertEqual(self.review_count(), before)

    def test_add_donor_before_import_makes_row_ready(self):
        last = self.marker + "Pre"
        name, batch, rows = self.upload([self.gift(**{"Donor first name": "Amy", "Donor last name": last})])
        row = rows[2]["id"]
        body = self.get(f"importFix.php?row={row}&back=preview")
        self.assertIn('form="skipForm"', body)
        self.assertIn("Add donor &amp; re-check row", body)
        location = self.post({"action": "add_donor", "row": row, "back": "preview", "type": "Individual", "first": "Amy",
                              "last": last}, f"importFix.php?row={row}")
        self.assertIn(f"importPreview.php?id={batch}", location)
        self.assertIn("donor_added=", location)
        self.assertEqual(fixture("row", id=row)["status"], "ready")
        self.post({"action": "import", "batch": batch}, f"importPreview.php?id={batch}")
        self.assertEqual(fixture("row", id=row)["status"], "imported")

    def test_add_donor_errors_keep_the_form(self):
        last = self.marker + "Err"
        _, _, rows = self.upload([self.gift(**{"Donor first name": "Bo", "Donor last name": last})])
        row = rows[2]["id"]
        location = self.post({"action": "add_donor", "row": row, "type": "Individual", "first": "", "last": last,
                              "email": "not-an-email"}, f"importFix.php?row={row}")
        self.assertTrue(location.startswith("importFix.php") and location.endswith("#add-donor"), location)
        body = self.get(location.split("#")[0])
        self.assertIn("First name is required.", body)
        self.assertIn("Enter a valid email address.", body)
        self.assertIn('value="not-an-email"', body)
        self.assertEqual([d for d in fixture("donors", marker=self.marker) if d["last"] == last], [])
        self.assertEqual(fixture("row", id=row)["status"], "error")

    def test_discard_removes_from_needs_review(self):
        _, batch, rows = self.upload([self.gift(**{"Donor first name": "Cy", "Donor last name": self.marker + "Gone"})])
        row = rows[2]["id"]
        self.post({"action": "skip", "row": row, "back": "preview"}, f"importPreview.php?id={batch}")
        before = self.review_count()
        location = self.post({"action": "discard", "row": row})
        self.assertIn("review=skipped", location)
        self.assertEqual(fixture("row", id=row)["status"], "skipped")
        self.assertEqual(self.review_count(), before - 1)
        self.assertNotIn(f"importFix.php?row={row}", self.get("dataImports.php"))

    def test_fixing_a_skipped_row_imports_it(self):
        _, batch, rows = self.upload([self.gift(**{"Donor first name": "Di", "Donor last name": self.marker + "Typo"})])
        row = rows[2]["id"]
        self.post({"action": "skip", "row": row, "back": "preview"}, f"importPreview.php?id={batch}")
        self.assertIn("Save &amp; import", self.get(f"importFix.php?row={row}"))
        cells = {f"cells[{h}]": v for h, v in self.gift(**{"Donor email": self.marker + ".known@example.com"}).items()}
        location = self.post({"action": "fix", "row": row, **cells}, f"importFix.php?row={row}")
        self.assertIn("review=imported", location)
        row_now = fixture("row", id=row)
        self.assertEqual(row_now["status"], "imported")
        self.assertEqual(fixture("gift_donor", id=row_now["record_id"]), self.ids["known"])


    def test_skipped_in_file_duplicate_keeps_import_anyway(self):
        gift = self.gift(**{"Donor email": self.marker + ".known@example.com"})
        _, batch, rows = self.upload([gift, dict(gift)])
        dup = rows[3]["id"]
        self.assertEqual(rows[3]["status"], "duplicate")
        self.post({"action": "skip", "row": dup, "back": "preview"}, f"importPreview.php?id={batch}")
        self.assertEqual(fixture("row", id=dup)["review_kind"], "duplicate")
        self.post({"action": "import", "batch": batch}, f"importPreview.php?id={batch}")
        body = self.get("dataImports.php")
        block = body[body.index(f"importFix.php?row={dup}") - 2000:body.index(f"importFix.php?row={dup}") + 1500]
        self.assertIn("Possible duplicate", block)
        self.assertIn('value="force"', block)
        self.assertIn("review=imported", self.post({"action": "force", "row": dup}))
        self.assertEqual(fixture("row", id=dup)["status"], "imported")

    def test_failed_fix_keeps_row_in_needs_review(self):
        _, batch, rows = self.upload([self.gift(**{"Donor first name": "Ed", "Donor last name": self.marker + "Still"})])
        row = rows[2]["id"]
        self.post({"action": "skip", "row": row, "back": "preview"}, f"importPreview.php?id={batch}")
        cells = {f"cells[{h}]": v for h, v in self.gift(**{"Donor first name": "Ed", "Donor last name": self.marker + "Still"}).items()}
        location = self.post({"action": "fix", "row": row, **cells}, f"importFix.php?row={row}")
        self.assertIn("failed=1", location)
        self.assertEqual(fixture("row", id=row)["status"], "review")
        self.assertEqual(fixture("row", id=row)["review_kind"], "error")

    def test_add_donor_refuses_an_email_already_in_use_and_a_second_submit(self):
        last = self.marker + "Twice"
        _, batch, rows = self.upload([self.gift(**{"Donor first name": "Flo", "Donor last name": last})])
        row = rows[2]["id"]
        self.post({"action": "skip", "row": row, "back": "preview"}, f"importPreview.php?id={batch}")
        location = self.post({"action": "add_donor", "row": row, "type": "Individual", "first": "Flo", "last": last,
                              "email": self.marker + ".known@example.com"}, f"importFix.php?row={row}")
        self.assertIn("donor=failed", location)
        self.assertIn(f"Donor ID {self.ids['known']} already uses this email", self.get(location.split("#")[0]))
        self.assertEqual(fixture("row", id=row)["status"], "review")
        form = {"action": "add_donor", "row": row, "type": "Individual", "first": "Flo", "last": last}
        token = self.browser.token(f"importFix.php?row={row}")
        for _ in range(2):
            self.browser.request("importHandler.php", {"csrf_token": token, **form})
        self.assertEqual(len([d for d in fixture("donors", marker=self.marker) if d["last"] == last]), 1)
        self.assertEqual(fixture("row", id=row)["status"], "imported")

    def test_cancel_reports_rows_kept_in_needs_review(self):
        _, batch, rows = self.upload([self.gift(**{"Donor first name": "Gil", "Donor last name": self.marker + "Wait"})])
        self.post({"action": "skip", "row": rows[2]["id"], "back": "preview"}, f"importPreview.php?id={batch}")
        location = self.post({"action": "cancel", "batch": batch}, f"importPreview.php?id={batch}")
        self.assertIn("waiting=1", location)
        self.assertIn("1 skipped row is still in Needs review", self.get(location))

    def test_dashboard_box_without_import_access(self):
        status, _, body = self.login(self.user + "_v").request("dashboard.php")
        self.assertEqual(status, 200)
        self.assertNotIn("dataImports.php#needs-review", body)
        self.assertIn("No access to imports", body)


if __name__ == "__main__":
    unittest.main(verbosity=2)
