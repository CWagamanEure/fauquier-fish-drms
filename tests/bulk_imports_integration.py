"""End-to-end bulk-import tests against the real PHP handler and database.

Run from the project root with `py tests\\bulk_imports_integration.py` while the
local FISH NET web server and MariaDB database are running. The suite creates
one temporary admin and uniquely marked donors, uploads synthetic CSV/XLSX
files through importHandler.php, checks the real import_batches/import_rows,
imports valid rows, and removes its own records afterward.
"""

import csv
import io
import json
import secrets
import subprocess
import unittest
import urllib.parse
import xml.etree.ElementTree as ET
import zipfile
from pathlib import Path

from auth_integration import Browser, ROOT, assert_no_php_errors_in  # noqa: E402


FIXTURES_PHP = r"""
require 'database/dbinfo.php';
$req = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$con = connect();
$con->set_charset('utf8mb4');
$run = function ($sql, $types = '', ...$values) use ($con) {
    $stmt = $con->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : null;
    $stmt->close();
    return $rows;
};
$out = null;
if ($req['action'] === 'create') {
    $u = $req['user'];
    $hash = password_hash($u['password'], PASSWORD_BCRYPT);
    $run("INSERT INTO dbpersons (id, name, password, first_name, last_name, email, role, status)
          VALUES (?, ?, ?, ?, ?, ?, 'admin', 'active')", 'ssssss',
         $u['id'], $u['name'], $hash, $u['first'], $u['last'], $u['email']);
    $run('INSERT INTO user_permissions (user_id, area, can_view, can_edit, can_delete)
          SELECT ?, area, can_view, can_edit, can_delete FROM role_permission_presets WHERE role = \'admin\'',
         's', $u['id']);

    $m = $req['marker'];
    $run("INSERT INTO donors (donor_type, `first`, `last`, email, street, city, state, zip, notes)
          VALUES ('individual', 'Stored', ?, ?, '1 Existing Road', 'Testville', 'VA', '22401', 'bulk integration fixture')",
         'ss', 'Email' . $m, $m . '-existing-email@example.test');
    $emailId = (int) $con->insert_id;
    $run("INSERT INTO donors (donor_type, `first`, `last`, email, street, city, state, zip, notes)
          VALUES ('individual', 'Avery', ?, NULL, '1 Existing Road', 'Testville', 'VA', '22401', 'bulk integration fixture')",
         's', 'NoEmail' . $m);
    $nameId = (int) $con->insert_id;
    $out = ['email_donor_id' => $emailId, 'name_donor_id' => $nameId];
} elseif ($req['action'] === 'read') {
    $bulk = $req['bulk_id'];
    $batches = $run('SELECT id, import_type, file_name, status, rows_total, rows_added, uploaded_by,
                            bulk_id, source, source_file, ignored_columns
                     FROM import_batches WHERE bulk_id = ? ORDER BY source_file, id', 's', $bulk);
    $rows = $run('SELECT r.id, r.batch_id, r.sheet_row, r.data, r.status, r.problem, r.match_id, r.dup_key,
                         b.import_type, b.source_file, b.source
                  FROM import_rows r JOIN import_batches b ON b.id = r.batch_id
                  WHERE b.bulk_id = ? ORDER BY b.source_file, b.import_type, r.sheet_row', 's', $bulk);
    foreach ($rows as &$row) { $row['data'] = json_decode($row['data'], true) ?: []; }
    unset($row);
    $pattern = '%' . $req['marker'] . '%';
    $donors = $run("SELECT id, donor_type, `first`, `last`, email, street, city, state, zip, notes, is_volunteer AS volunteer
                    FROM donors
                    WHERE COALESCE(email, '') LIKE ? OR COALESCE(`first`, '') LIKE ? OR COALESCE(`last`, '') LIKE ?
                    ORDER BY id", 'sss', $pattern, $pattern, $pattern);
    $donations = $run("SELECT d.id, d.donorID AS donor_id, d.amount, d.donation_date, d.external_source, d.external_id,
                              p.email, p.`first`, p.`last`
                       FROM donations d JOIN donors p ON p.id = d.donorID
                       WHERE COALESCE(p.email, '') LIKE ? OR COALESCE(p.`first`, '') LIKE ? OR COALESCE(p.`last`, '') LIKE ?
                       ORDER BY d.id", 'sss', $pattern, $pattern, $pattern);
    $out = ['batches' => $batches, 'rows' => $rows, 'donors' => $donors, 'donations' => $donations];
} elseif ($req['action'] === 'cleanup') {
    foreach (($req['bulk_ids'] ?? []) as $bulk) {
        $run('DELETE FROM import_batches WHERE bulk_id = ?', 's', $bulk);
    }
    $pattern = '%' . $req['marker'] . '%';
    $run("DELETE FROM donations WHERE donorID IN (
            SELECT id FROM donors WHERE COALESCE(email, '') LIKE ? OR COALESCE(`first`, '') LIKE ? OR COALESCE(`last`, '') LIKE ?
          )", 'sss', $pattern, $pattern, $pattern);
    $run("DELETE FROM donations WHERE external_source = 'Mighty Cause' AND external_id LIKE ?", 's', $req['marker'] . '%');
    $run("DELETE FROM donors WHERE COALESCE(email, '') LIKE ? OR COALESCE(`first`, '') LIKE ? OR COALESCE(`last`, '') LIKE ?",
         'sss', $pattern, $pattern, $pattern);
    $run('DELETE FROM dbpersons WHERE id = ?', 's', $req['user_id']);
    $out = ['cleaned' => true];
}
$con->close();
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
"""


def run_fixtures(request):
    result = subprocess.run(
        ["php", "-r", FIXTURES_PHP],
        input=json.dumps(request), text=True, cwd=ROOT, capture_output=True, check=False,
    )
    if result.returncode != 0:
        details = [
            f"Bulk-import test database helper failed during action={request.get('action')!r}.",
            f"PHP exit code: {result.returncode}",
        ]
        if result.stderr.strip():
            details.append("PHP stderr:\\n" + result.stderr.strip())
        if result.stdout.strip():
            details.append("PHP stdout:\\n" + result.stdout.strip())
        raise RuntimeError("\\n\\n".join(details))
    try:
        return json.loads(result.stdout) if result.stdout.strip() else None
    except json.JSONDecodeError as exc:
        raise RuntimeError(
            "Bulk-import test database helper returned invalid JSON. "
            f"PHP stdout: {result.stdout!r}; PHP stderr: {result.stderr!r}"
        ) from exc


def make_csv(headers, rows):
    stream = io.StringIO(newline="")
    writer = csv.writer(stream, lineterminator="\r\n")
    writer.writerow(headers)
    writer.writerows(rows)
    return stream.getvalue().encode("utf-8-sig")


def make_xlsx(sheets):
    """Build a tiny valid XLSX using inline strings, avoiding a test dependency on openpyxl."""
    main_ns = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
    rel_ns = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
    pkg_ns = "http://schemas.openxmlformats.org/package/2006/relationships"
    ET.register_namespace("", main_ns)
    ET.register_namespace("r", rel_ns)
    output = io.BytesIO()
    with zipfile.ZipFile(output, "w", zipfile.ZIP_DEFLATED) as archive:
        workbook = ET.Element(f"{{{main_ns}}}workbook")
        sheet_nodes = ET.SubElement(workbook, f"{{{main_ns}}}sheets")
        relationships = ET.Element(f"{{{pkg_ns}}}Relationships")
        for index, (name, rows) in enumerate(sheets, start=1):
            ET.SubElement(sheet_nodes, f"{{{main_ns}}}sheet", {
                "name": name, "sheetId": str(index), f"{{{rel_ns}}}id": f"rId{index}"
            })
            ET.SubElement(relationships, f"{{{pkg_ns}}}Relationship", {
                "Id": f"rId{index}", "Type": rel_ns + "/worksheet",
                "Target": f"worksheets/sheet{index}.xml"
            })
            sheet_data = ET.Element(f"{{{main_ns}}}worksheet")
            data = ET.SubElement(sheet_data, f"{{{main_ns}}}sheetData")
            for row_number, values in enumerate(rows, start=1):
                row_node = ET.SubElement(data, f"{{{main_ns}}}row", {"r": str(row_number)})
                for col_number, value in enumerate(values, start=1):
                    if value is None or value == "":
                        continue
                    n = col_number
                    letters = ""
                    while n:
                        n, remainder = divmod(n - 1, 26)
                        letters = chr(65 + remainder) + letters
                    cell = ET.SubElement(row_node, f"{{{main_ns}}}c", {
                        "r": f"{letters}{row_number}", "t": "inlineStr"
                    })
                    inline = ET.SubElement(cell, f"{{{main_ns}}}is")
                    text = ET.SubElement(inline, f"{{{main_ns}}}t")
                    text.text = str(value)
            archive.writestr(f"xl/worksheets/sheet{index}.xml", ET.tostring(sheet_data, encoding="utf-8", xml_declaration=True))
        archive.writestr("xl/workbook.xml", ET.tostring(workbook, encoding="utf-8", xml_declaration=True))
        archive.writestr("xl/_rels/workbook.xml.rels", ET.tostring(relationships, encoding="utf-8", xml_declaration=True))
        archive.writestr("[Content_Types].xml", '''<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
</Types>''')
    return output.getvalue()


def multipart(fields, files):
    boundary = "----fishnet-bulk-test-" + secrets.token_hex(12)
    chunks = []
    for name, value in fields:
        chunks.extend([
            f"--{boundary}\r\n".encode(),
            f'Content-Disposition: form-data; name="{name}"\r\n\r\n'.encode(),
            str(value).encode("utf-8"), b"\r\n",
        ])
    for name, filename, content, content_type in files:
        chunks.extend([
            f"--{boundary}\r\n".encode(),
            f'Content-Disposition: form-data; name="{name}"; filename="{filename}"\r\n'.encode(),
            f"Content-Type: {content_type}\r\n\r\n".encode(),
            content, b"\r\n",
        ])
    chunks.append(f"--{boundary}--\r\n".encode())
    return b"".join(chunks), {"Content-Type": f"multipart/form-data; boundary={boundary}"}


def status_counts(rows):
    counts = {}
    for row in rows:
        counts[row["status"]] = counts.get(row["status"], 0) + 1
    return counts


class BulkImportIntegrationTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.marker = "bulk" + secrets.token_hex(6)
        cls.username = "bulk_test_" + secrets.token_hex(6)
        cls.password = "BulkImport9!" + secrets.token_hex(10)
        cls.bulk_ids = []
        cls.user = {
            "id": cls.username, "name": "Bulk Import Test", "first": "Bulk", "last": "Tester",
            "email": cls.username + "@example.test", "password": cls.password,
        }
        run_fixtures({"action": "create", "user": cls.user, "marker": cls.marker})
        cls.addClassCleanup(run_fixtures, {
            "action": "cleanup", "user_id": cls.username, "marker": cls.marker, "bulk_ids": cls.bulk_ids,
        })

    def setUp(self):
        self.browser = Browser()
        status, _, body = self.browser.request("login.php", {
            "csrf_token": self.browser.token("login.php"),
            "username": self.username,
            "password": self.password,
        })
        self.assertEqual(status, 303, body)

    def upload(self, files):
        token = self.browser.token("dataImports.php")
        payload, headers = multipart(
            [("action", "bulk_upload"), ("csrf_token", token)],
            [("files[]", name, content, mime) for name, content, mime in files],
        )
        status, response_headers, body = self.browser.request("importHandler.php", payload, headers=headers)
        self.assertEqual(status, 303, body)
        location = response_headers.get("Location", "")
        self.assertIn("importBulk.php?bulk=", location)
        bulk_id = urllib.parse.parse_qs(urllib.parse.urlparse(location).query)["bulk"][0]
        self.assertRegex(bulk_id, r"^[a-f0-9]{16}$")
        self.bulk_ids.append(bulk_id)
        page_status, _, page = self.browser.request(location.lstrip("/"))
        self.assertEqual(page_status, 200)
        assert_no_php_errors_in(self, page)
        return bulk_id, page

    def read(self, bulk_id):
        return run_fixtures({"action": "read", "bulk_id": bulk_id, "marker": self.marker})

    def post_bulk_action(self, bulk_id, action):
        token = self.browser.token(f"importBulk.php?bulk={bulk_id}")
        status, headers, body = self.browser.request("importHandler.php", {
            "action": action, "bulk": bulk_id, "csrf_token": token,
        })
        self.assertEqual(status, 303, body)
        self.assertIn("importBulk.php?bulk=", headers.get("Location", ""))
        page_status, _, page = self.browser.request(headers["Location"].lstrip("/"))
        self.assertEqual(page_status, 200)
        assert_no_php_errors_in(self, page)
        return page

    def make_fixtures(self):
        m = self.marker
        mc_headers = [
            "Tracking #", "Type", "Date", "Donor First Name", "Donor Last Name", "Address", "City", "State", "Zip",
            "Email", "Dedication Type", "Dedication Name", "Source", "Donation Site", "Repeats", "Payment Method",
            "Amount", "Net Cost", "Fully Anonymous", "Giving Event Name", "Refund", "Platform Rate",
            "Fundraiser Tracking ID", "Net Amount", "Internal Export Note",
        ]

        def mc_row(tracking, date, amount, refund=""):
            return [tracking, "Online", date, "Mighty", "Cause" + m, "22 Main Street", "Warrenton", "VA", "20186",
                    m + "-mighty@example.test", "", "", "FISH", "Example", "Once", "Credit Card", amount,
                    "1.00", "No", "", refund, "2.9%", "", amount, "ignore me"]

        mighty_csv = make_csv(mc_headers, [
            mc_row("MC-" + m + "-001", "11/01/2026", "50.00"),
            mc_row("MC-" + m + "-002", "11/03/2026", "25.00"),
            mc_row("MC-" + m + "-002", "11/04/2026", "99.00"),  # same external tracking number
            mc_row("MC-" + m + "-003", "not-a-date", "10.00"),  # invalid date stays in review
            mc_row("MC-" + m + "-004", "11/05/2026", "15.00", "Refunded"),  # refunded gifts are dropped
        ])

        treasurer_rows = [
            [None, None, None, "Date", "Amount", "Name", "Name Address", "Name E-Mail", "Item", "Account"],
            [None, "Individual", None, None, None, None, None, None, None, None],
            [None, None, None, "07/19/2026", "30.00", "Treasurer" + m + ", Taylor Q.",
             "12 Sample Street Testville, VA 22401-1234", "", "PUBLIC: Pantry", "General Fund"],
            [None, "Total Individual", None, None, "30.00", None, None, None, None, None],
            [None, "Individual", None, None, None, None, None, None, None, None],
            [None, None, None, "07/20/2026", "40.00", "Treasurer" + m + ", Taylor Q.",
             "12 Sample Street Testville, VA 22401-1234", "", "PUBLIC: Pantry", "General Fund"],
        ]
        treasurer_xlsx = make_xlsx([("July Report", treasurer_rows)])

        master_headers = [
            "Type of Donor", "Business / Foundation Name", "Donor First Name", "Donor Last Name", "Street Address",
            "Town", "State", "Zip", "Email", "Volunteer", "Notes", "Source", "EoY Mailing Status",
        ]
        master_rows = [
            master_headers,
            ["Individual", "", "Changed", "Person" + m, "2 Different Road", "Testville", "VA", "22401",
             m + "-existing-email@example.test", "No", "email duplicate fixture", "Test", ""],
            ["Individual", "", "Avery", "NoEmail" + m, "99 New Road", "Testville", "VA", "22402",
             "", "No", "name duplicate fixture", "Test", ""],
            ["Individual", "", "Morgan", "Master" + m, "15 New Road", "Testville", "VA", "22401",
             m + "-master@example.test", "No", "new master donor", "Test", ""],
            ["Individual", "", "Bounced", "Email" + m, "16 New Road", "Testville", "VA", "22401",
             "bounced_" + m + "@example.test", "No", "", "Test", ""],
        ]
        donations_rows = [master_headers, [
            "Individual", "", "Morgan", "Master" + m, "15 New Road", "Testville", "VA", "22401",
            m + "-master@example.test", "Yes", "additional worksheet note", "Test", "",
        ]]
        bad_email_rows = [["bounced_" + m + "@example.test", "Bounced"], ["", "Bounced"]]
        other_rows = [["Unrelated column"], ["ignored value"]]
        master_xlsx = make_xlsx([
            ("Donors", master_rows), ("Donations", donations_rows),
            ("Bad Emails", bad_email_rows), ("Mailing Costs", other_rows),
        ])

        return [
            ("mighty_" + m + ".csv", mighty_csv, "text/csv"),
            ("treasurer_" + m + ".xlsx", treasurer_xlsx,
             "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"),
            ("master_" + m + ".xlsx", master_xlsx,
             "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"),
        ]

    def test_csv_xlsx_multi_source_batches_partial_import_and_reimport(self):
        files = self.make_fixtures()
        bulk_id, page = self.upload(files)
        self.assertIn("Mighty Cause donations", page)
        self.assertIn("Treasurer", page)
        self.assertIn("Master Donor Database", page)
        self.assertIn("Internal Export Note", page)

        snapshot = self.read(bulk_id)
        batches = snapshot["batches"]
        self.assertEqual(len(batches), 5, batches)
        self.assertEqual({b["bulk_id"] for b in batches}, {bulk_id})
        self.assertEqual({b["uploaded_by"] for b in batches}, {self.username})
        by_source_type = {(b["source"], b["import_type"]): b for b in batches}
        self.assertEqual(set(by_source_type), {
            ("mightycause_donations", "donors"), ("mightycause_donations", "cash"),
            ("treasurer", "donors"), ("treasurer", "cash"), ("mightycause_donors", "donors"),
        })
        self.assertEqual(by_source_type[("mightycause_donations", "donors")]["rows_total"], 1)
        self.assertEqual(by_source_type[("mightycause_donations", "cash")]["rows_total"], 4)
        self.assertEqual(by_source_type[("treasurer", "donors")]["rows_total"], 1)
        self.assertEqual(by_source_type[("treasurer", "cash")]["rows_total"], 2)
        self.assertEqual(by_source_type[("mightycause_donors", "donors")]["rows_total"], 4)

        rows_by = {}
        for row in snapshot["rows"]:
            rows_by.setdefault((row["source"], row["import_type"]), []).append(row)
        self.assertEqual(status_counts(rows_by[("mightycause_donations", "donors")]), {"ready": 1})
        self.assertEqual(status_counts(rows_by[("treasurer", "donors")]), {"ready": 1})
        self.assertEqual(status_counts(rows_by[("treasurer", "cash")]), {"ready": 2})
        mc_cash = rows_by[("mightycause_donations", "cash")]
        self.assertEqual(status_counts(mc_cash), {"ready": 3, "error": 1}, mc_cash)
        self.assertTrue(any("valid date" in (r["problem"] or "").lower() for r in mc_cash if r["status"] == "error"))
        master_donors = rows_by[("mightycause_donors", "donors")]
        self.assertEqual(status_counts(master_donors), {"ready": 2, "duplicate": 2}, master_donors)
        duplicate_rows = [r for r in master_donors if r["status"] == "duplicate"]
        self.assertEqual(len({r["match_id"] for r in duplicate_rows}), 2, duplicate_rows)
        bounced = next(r for r in master_donors if r["data"]["First name"] == "Bounced")
        self.assertEqual(bounced["data"]["Email"], "")
        self.assertIn("bounced", bounced["data"]["Notes"].lower())
        master_new = next(r for r in master_donors if r["data"]["First name"] == "Morgan")
        self.assertEqual(master_new["data"]["Volunteer"], "Yes", master_new["data"])

        treasurer_donor = rows_by[("treasurer", "donors")][0]["data"]
        self.assertEqual((treasurer_donor["First name"], treasurer_donor["Middle name"], treasurer_donor["Last name"]),
                         ("Taylor", "Q", "Treasurer" + self.marker))
        self.assertEqual((treasurer_donor["Street"], treasurer_donor["City"], treasurer_donor["State"], treasurer_donor["ZIP"]),
                         ("12 Sample Street", "Testville", "VA", "22401-1234"))

        # The upload only checks and stores rows. It must not create donors or gifts yet.
        self.assertEqual(snapshot["donations"], [])
        self.assertEqual(len([d for d in snapshot["donors"] if d["email"] and self.marker in d["email"]]), 1)

        imported_page = self.post_bulk_action(bulk_id, "bulk_import")
        self.assertIn("Imported", imported_page)
        after = self.read(bulk_id)
        self.assertTrue(all(b["status"] == "imported" for b in after["batches"]), after["batches"])
        after_rows = {}
        for row in after["rows"]:
            after_rows.setdefault((row["source"], row["import_type"]), []).append(row)
        self.assertEqual(status_counts(after_rows[("mightycause_donations", "cash")]),
                         {"imported": 2, "duplicate": 1, "error": 1})
        self.assertEqual(status_counts(after_rows[("mightycause_donors", "donors")]),
                         {"imported": 2, "duplicate": 2})
        self.assertEqual(status_counts(after_rows[("treasurer", "cash")]), {"imported": 2})
        self.assertEqual(status_counts(after_rows[("treasurer", "donors")]), {"imported": 1})
        self.assertEqual(status_counts(after_rows[("mightycause_donations", "donors")]), {"imported": 1})

        gifts = after["donations"]
        self.assertEqual(len(gifts), 4, gifts)
        mighty_gifts = [g for g in gifts if g["external_source"] == "Mighty Cause"]
        treasurer_gifts = [g for g in gifts if g["external_source"] == "Treasurer"]
        self.assertEqual(len(mighty_gifts), 2, mighty_gifts)
        self.assertEqual(len(treasurer_gifts), 2, treasurer_gifts)
        self.assertEqual({g["external_id"] for g in mighty_gifts}, {
            "MC-" + self.marker + "-001", "MC-" + self.marker + "-002"
        })
        self.assertTrue(all(g["donor_id"] for g in gifts))
        stored_treasurer = next(d for d in after["donors"] if d["last"] == "Treasurer" + self.marker)
        self.assertEqual((stored_treasurer["street"], stored_treasurer["city"], stored_treasurer["state"], stored_treasurer["zip"]),
                         ("12 Sample Street", "Testville", "VA", "22401-1234"))
        stored_master = next(d for d in after["donors"] if d["email"] == self.marker + "-master@example.test")
        self.assertEqual(stored_master["volunteer"], 1)
        stored_bounced = next(
            d for d in after["donors"]
            if d["first"] == "Bounced" and d["last"] == "Email" + self.marker
        )
        self.assertIn(stored_bounced["email"], (None, ""))
        self.assertIn("bounced", stored_bounced["notes"].lower())

        # Re-uploading the exact Mighty Cause dump must not create another donor or gift.
        second_bulk, second_page = self.upload([files[0]])
        self.assertIn("Mighty Cause donations", second_page)
        repeated = self.read(second_bulk)
        repeated_by = {(b["source"], b["import_type"]): b for b in repeated["batches"]}
        repeated_rows = {}
        for row in repeated["rows"]:
            repeated_rows.setdefault((row["source"], row["import_type"]), []).append(row)
        self.assertEqual(status_counts(repeated_rows[("mightycause_donations", "donors")]), {"skipped": 1})
        self.assertEqual(status_counts(repeated_rows[("mightycause_donations", "cash")]),
                         {"duplicate": 3, "error": 1})
        self.post_bulk_action(second_bulk, "bulk_cancel")
        cancelled = self.read(second_bulk)
        self.assertTrue(all(b["status"] == "cancelled" for b in cancelled["batches"]), cancelled["batches"])
        final = self.read(bulk_id)
        self.assertEqual(len(final["donations"]), 4)


if __name__ == "__main__":
    unittest.main(verbosity=2)
