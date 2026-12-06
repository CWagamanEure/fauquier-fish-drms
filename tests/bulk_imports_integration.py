"""Bulk import (importBulk.php) against the real handler and tables, plus the source converters on their own.
Run via `make test-bulk` (or `python3 tests/bulk_imports_integration.py` from the project root) with the local

stack up. Needs migrations 024 and 025 applied. Everything is synthetic: the suite creates two accounts, donors
marked with a per-test random string, uploads CSV / XLSX files built here through importHandler.php, checks the
real import_batches, import_rows, donors and donations, and removes all of it afterwards.

  * ConverterTests   no web server needed: the PHP converters and detectors called directly with fake workbooks.
  * BulkImportTests  the whole flow: upload, preview, review actions, import, re-upload, limits, permissions."""

import csv
import io
import json
import re
import secrets
import subprocess
import sys
import unittest
import zipfile
from collections import Counter
from pathlib import Path
from xml.sax.saxutils import escape

sys.path.insert(0, str(Path(__file__).resolve().parent))
from auth_integration import Browser, ROOT, assert_no_php_errors_in  # noqa: E402

# Column headings exactly as the real dumps have them.
MC_HEADERS = ["Tracking #", "Type", "Date", "Time (Eastern)", "Donor First Name", "Donor Last Name", "Address", "City", "State", "Zip",
              "Country", "Email", "Designation", "Dedication Type", "Dedication Name", "Send Dedication Email", "Dedication Email Address",
              "Dedication Email Message", "Source", "Page Creator", "Donation Site", "Team Name", "Giving Event Name", "Repeats",
              "Payment Method", "Origin", "Amount", "Platform Rate", "Platform Cost", "Processing Rate", "Processing Cost", "Campaign Rate",
              "Campaign Cost", "Fees Covered", "Covered Cost", "Net Cost", "Net Amount", "Refund", "Disbursement Date", "Referral Code",
              "Fully Anonymous", "Publicly Hidden", "Hide Amount", "Associated Groups", "Fundraiser Tracking ID",
              "External Transaction Tracking ID", "Entered At (Eastern)", "Entered By", "Processing Entity Name", "Advisory Institution", "Notes"]
MASTER_DONORS_HEADERS = ["Type of Donor", "Business / Foundation Name", "Donor First Name", "Donor Last Name", "Street Address", "Town", "State",
                         "Zip", "Email", "07/01/2026", "Lifetime Mighty Cause (2020-Dec 2025)", "Volunteer", "Notes"]
MASTER_DONATIONS_HEADERS = ["Source", "EoY Mailing Status", "Column C", "Business / Foundation Name", "Donor First Name", "Donor Last Name",
                            "Street Address", "Town", "State", "Zip", "Email", "Volunteer", "Notes"]
TREASURER_HEADERS = ["Column B", "Date", "Amount", "Name", "Name Address", "Name E-Mail", "Item", "Account"]
BENEVITY_HEADERS = ["Nonprofit Name", "Nonprofit ID", "Disbursement ID", "Disbursement Date", "Bank Date", "Bank Reference ID", "Payment Method",
                    "Disbursement From (Grantor)", "Company Name", "Corporate / Peer Campaign", "Project Name", "Project ID", "Project External ID",
                    "Community Investment Grant Requirements", "Transaction ID", "Donation Date", "Donation Amount", "Match Amount",
                    "Donation Currency", "Foreign Exchange Rate", "Cause Support Fee", "Merchant Fee", "Check Fee", "Fee Comment",
                    "Donation Frequency", "Donation Method", "Donation Type", "Donor First Name", "Donor Last Name", "Donor Email",
                    "Donor Address", "Donor City", "Donor State / Province", "Donor Zip / Postal Code", "Donor Country", "Donor Comment"]


def rowdict(headers, **kw):
    row = {h: "" for h in headers}
    for key, value in kw.items():
        row[key.replace("__", " ").replace("_", " ")] = value   # Donor_First_Name -> "Donor First Name"
    return row


def table(headers, dicts):
    """Heading row plus one list per dict, in heading order."""
    return [list(headers)] + [[d.get(h, "") for h in headers] for d in dicts]


def to_csv(rows, bom=False, quote_all=False):
    out = io.StringIO()
    csv.writer(out, lineterminator="\r\n",
               quoting=csv.QUOTE_ALL if quote_all else csv.QUOTE_MINIMAL).writerows(rows)
    return ("\ufeff" if bom else "").encode("utf-8") + out.getvalue().encode("utf-8")


def col_letter(i):
    s = ""
    i += 1
    while i:
        i, r = divmod(i - 1, 26)
        s = chr(65 + r) + s
    return s


def to_xlsx(sheets):
    """{sheet name: rows} -> .xlsx bytes. A cell that is None is left out (a heading with no name)."""
    names = list(sheets)
    parts = {}
    parts["[Content_Types].xml"] = (
        '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        '<Default Extension="xml" ContentType="application/xml"/>'
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        + "".join(f'<Override PartName="/xl/worksheets/sheet{i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                  for i in range(len(names))) + "</Types>")
    parts["_rels/.rels"] = ('<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>')
    parts["xl/workbook.xml"] = (
        '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
        + "".join(f'<sheet name="{escape(n)}" sheetId="{i + 1}" r:id="rId{i + 1}"/>' for i, n in enumerate(names)) + "</sheets></workbook>")
    parts["xl/_rels/workbook.xml.rels"] = (
        '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        + "".join(f'<Relationship Id="rId{i + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet{i + 1}.xml"/>'
                  for i in range(len(names))) + "</Relationships>")
    for i, n in enumerate(names):
        rows_xml = ""
        for r, cells in enumerate(sheets[n], 1):
            cx = ""
            for c, value in enumerate(cells):
                if value is None or value == "":
                    continue
                cx += f'<c r="{col_letter(c)}{r}" t="inlineStr"><is><t>{escape(str(value))}</t></is></c>'
            rows_xml += f'<row r="{r}">{cx}</row>'
        parts[f"xl/worksheets/sheet{i + 1}.xml"] = ('<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                                                     f"<sheetData>{rows_xml}</sheetData></worksheet>")
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        for name, content in parts.items():
            z.writestr(name, content)
    return buf.getvalue()


def multipart(pairs, files=()):
    """multipart/form-data body from (name, value) pairs and [(field, filename, bytes, content type)]."""
    boundary = "bulk-" + secrets.token_hex(12)
    body = b""
    for name, value in pairs:
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
    for field, filename, content, ctype in files:
        body += (f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\n'
                 f"Content-Type: {ctype}\r\n\r\n").encode() + content + b"\r\n"
    body += f"--{boundary}--\r\n".encode()
    return body, {"Content-Type": "multipart/form-data; boundary=" + boundary}


CSV, XLSX = "text/csv", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"

# ---------------------------------------------------------------------------------------------------------------
# Database fixtures (mirrors the other suites: PHP over STDIN, JSON back)
# ---------------------------------------------------------------------------------------------------------------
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
$like = isset($req['marker']) ? '%' . $req['marker'] . '%' : '%';
$donorSql = "SELECT id FROM donors WHERE email LIKE ? OR `first` LIKE ? OR `last` LIKE ? OR COALESCE(org_name, '') LIKE ?";
$out = null;
switch ($req['action']) {
    case 'user_create':
        $u = $req['user'];
        $hash = password_hash($u['password'], PASSWORD_BCRYPT);
        $run('INSERT INTO dbpersons (id, name, first_name, last_name, password, role, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
             'sssssss', $u['id'], $u['name'], $u['first'], $u['last'], $hash, $u['role'], 'active');
        break;
    case 'user_delete':
        $run('DELETE FROM user_permissions WHERE user_id = ?', 's', $req['id']);
        $run('DELETE FROM dbpersons WHERE id = ?', 's', $req['id']);
        break;
    case 'seed':   // donors that already exist, for the matching rules
        $m = $req['marker'];
        foreach ($req['donors'] as $d) {
            $run("INSERT INTO donors (donor_type, `first`, `last`, email, street, city, state, zip, notes)
                  VALUES ('individual', ?, ?, ?, ?, ?, ?, ?, 'bulk suite')", 'sssssss',
                 $d['first'], $d['last'], $d['email'], $d['street'], $d['city'], $d['state'], $d['zip']);
        }
        break;
    case 'snapshot':
        $m = $like;
        $bulk = implode(',', $req['bulks']);
        $batchIds = implode(',', $req['batches']);
        $out = ['donors' => $run("SELECT id, donor_type, `first`, `last`, org_name, email, street, city, state, zip, notes, is_volunteer, email_updates,
                                         do_not_contact, preferred_contact, donor_since FROM donors
                                  WHERE email LIKE ? OR `first` LIKE ? OR `last` LIKE ? OR COALESCE(org_name, '') LIKE ? ORDER BY id", 'ssss', $m, $m, $m, $m),
                'gifts' => $run("SELECT id, donorID, amount, fee, payment_method, platform, reason, external_source, external_id, in_honor_of,
                                        honoree_name, donation_date FROM donations
                                 WHERE external_id LIKE ? OR donorID IN ($donorSql) ORDER BY id", 'sssss', $m, $m, $m, $m, $m),
                'batches' => $run('SELECT id, import_type, status, rows_total, rows_added, bulk_id, source, source_file, ignored_columns FROM import_batches
                                   WHERE FIND_IN_SET(bulk_id, ?) OR FIND_IN_SET(id, ?) ORDER BY id', 'ss', $bulk, $batchIds)];
        $ids = implode(',', array_column($out['batches'], 'id'));
        $out['rows'] = $run('SELECT id, batch_id, sheet_row, status, problem, match_id, data FROM import_rows WHERE FIND_IN_SET(batch_id, ?) ORDER BY batch_id, sheet_row', 's', $ids);
        break;
    case 'cleanup':
        $m = $like;
        $run("DELETE FROM donations WHERE external_id LIKE ? OR donorID IN ($donorSql)", 'sssss', $m, $m, $m, $m, $m);
        $run("DELETE FROM donors WHERE email LIKE ? OR `first` LIKE ? OR `last` LIKE ? OR COALESCE(org_name, '') LIKE ?", 'ssss', $m, $m, $m, $m);
        $run('DELETE FROM import_batches WHERE FIND_IN_SET(bulk_id, ?) OR FIND_IN_SET(id, ?)', 'ss', implode(',', $req['bulks']), implode(',', $req['batches']));
        break;
    case 'migrations_ready':
        $cols = array_column($run("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                   AND ((TABLE_NAME = 'import_batches' AND COLUMN_NAME IN ('bulk_id','source','source_file','ignored_columns'))
                                     OR (TABLE_NAME = 'donations' AND COLUMN_NAME IN ('external_source','external_id')))"), 'COLUMN_NAME');
        $out = count($cols) === 6;
        break;
}
$con->close();
echo json_encode($out, JSON_THROW_ON_ERROR);
"""

# The converters need no database: only the pure helpers of dbImports.php and the source files.
UNIT_PHP = r"""
require 'database/dbImports.php';
require 'include/importSources.php';
$in = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$result = eval('return (function ($in) { ' . $in['code'] . ' })($in);');
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
"""


def fixture(action, **payload):
    payload.setdefault("bulks", [])
    payload.setdefault("batches", [])
    result = subprocess.run(["php", "-r", FIXTURES_PHP], input=json.dumps({"action": action, **payload}),
                            text=True, check=True, cwd=ROOT, capture_output=True)
    return json.loads(result.stdout)


def php(code, **inputs):
    result = subprocess.run(["php", "-r", UNIT_PHP], input=json.dumps({"code": code, **inputs}),
                            text=True, cwd=ROOT, capture_output=True)
    if result.returncode:
        raise AssertionError("PHP failed:\n" + result.stdout + result.stderr)
    return json.loads(result.stdout)


def workbook(sheets, file="test.xlsx"):
    """{name: (headings, [row lists])} -> the workbook array the sources receive (sheet rows numbered from 2)."""
    out = {}
    for name, (headers, rows) in sheets.items():
        out[name] = {"headers": list(headers),
                     "rows": {str(i + 2): {h: str(v) for h, v in zip(headers, list(r) + [""] * (len(headers) - len(r)))} for i, r in enumerate(rows)}}
    return {"file": file, "sheets": out}


# ---------------------------------------------------------------------------------------------------------------
# Converters on their own
# ---------------------------------------------------------------------------------------------------------------
class ConverterTests(unittest.TestCase):
    def convert(self, fn, wb):
        return php("return " + fn + "($in['wb']);", wb=wb)

    def test_each_source_detects_only_its_own_headings(self):
        cases = {
            "mightycause_donations": workbook({"Sheet1": (MC_HEADERS, [])}),
            "mightycause_donors": workbook({"Donors": (MASTER_DONORS_HEADERS, [])}),
            "treasurer": workbook({"Sheet1": (TREASURER_HEADERS, [])}),
            "benevity": workbook({"Sheet1": (BENEVITY_HEADERS, [])}),
        }
        for want, wb in cases.items():
            with self.subTest(source=want):
                source, error = php("[$s, $e] = import_detect_source($in['wb']); return [$s['key'] ?? null, $e];", wb=wb)
                self.assertEqual((source, error), (want, None))
        source, error = php("[$s, $e] = import_detect_source($in['wb']); return [$s['key'] ?? null, $e];",
                            wb=workbook({"Sheet1": (["Name", "Total"], [["a", "1"]])}))
        self.assertIsNone(source)
        self.assertIn("not recognized", error)

    def test_two_matching_sources_are_refused(self):
        code = ("foreach (['stub_a', 'stub_b'] as $k) { import_source_register(['key' => $k, 'label' => $k, 'detect' => function ($w) { return 60; },"
                " 'convert' => function ($w) { return ['rows' => []]; }]); }"
                " [$s, $e] = import_detect_source($in['wb']); return [$s['key'] ?? null, $e];")
        source, error = php(code, wb=workbook({"Sheet1": (["Anything"], [["x"]])}))
        self.assertIsNone(source)
        self.assertIn("more than one site", error)

    def test_mighty_cause_donations(self):
        rows = [
            rowdict(MC_HEADERS, Tracking__=None) if False else rowdict(MC_HEADERS),
        ]
        rows = [
            {**rowdict(MC_HEADERS), "Tracking #": "1001", "Type": "Online", "Date": "03/04/2025", "Donor First Name": "Ann", "Donor Last Name": "Lee",
             "Address": "1 A St", "City": "Warrenton", "State": "VA", "Zip": "2109", "Email": "ann@x.test", "Payment Method": "Credit Card",
             "Amount": "25", "Net Cost": "0", "Giving Event Name": "Spring Drive", "Source": "Campaign Page", "Donation Site": "Mightycause",
             "Repeats": "monthly", "Origin": "Desktop Website Cart"},
            {**rowdict(MC_HEADERS), "Tracking #": "1002", "Type": "Offline", "Date": "03/05/2025", "Donor First Name": "Anonymous", "Email": "Anonymous",
             "Zip": "22554", "Payment Method": "PayPal", "Amount": "10", "Fully Anonymous": "Yes"},
            {**rowdict(MC_HEADERS), "Tracking #": "1003", "Date": "03/06/2025", "Donor First Name": "Gone", "Donor Last Name": "Refund", "Amount": "50",
             "Refund": "5.00"},
            {**rowdict(MC_HEADERS), "Tracking #": "1004", "Date": "03/07/2025", "Donor First Name": "Bo", "Donor Last Name": "Ma", "Email": "BO@x.test",
             "Payment Method": "DAF", "Amount": "100", "Net Cost": "1.25", "Dedication Type": "In memory of", "Dedication Name": "Pat Doe"},
        ]
        out = self.convert("mcd_convert", workbook({"Sheet1": (MC_HEADERS, [[r[h] for h in MC_HEADERS] for r in rows])}))
        cash, donors = out["rows"]["cash"], out["rows"]["donors"]
        self.assertEqual(sorted(map(int, cash)), [2, 3, 5])                      # the refunded row (4) is dropped
        a, b, c = cash["2"], cash["3"], cash["5"]
        self.assertEqual((a["Fee"], a["Payment method"], a["Platform"], a["Campaign"], a["Source"], a["Source ID"]),
                         ("", "card", "mighty_cause", "Spring Drive", "Mighty Cause", "1001"))
        self.assertIn("Repeats: monthly", a["Reason / notes"])
        self.assertIn("Source: Campaign Page", a["Reason / notes"])
        self.assertEqual((b["Donor email"], b["Donor first name"], b["Platform"], b["Payment method"]), ("", "", "in_person", "online"))
        self.assertIn("Anonymous gift, ZIP 22554", b["Reason / notes"])
        self.assertEqual((c["Fee"], c["Payment method"], c["In honor of"], c["Donor email"]), ("1.25", "other", "In memory of Pat Doe", "bo@x.test"))
        self.assertEqual(sorted(map(int, donors)), [2, 5])                       # anonymous and refunded rows make no donor
        self.assertEqual((donors["2"]["ZIP"], donors["2"]["Donor since"]), ("02109", "03/04/2025"))
        self.assertTrue(any("refund" in m for m in out["messages"]))
        self.assertTrue(any("anonymous" in m for m in out["messages"]))
        self.assertIn("Platform Rate", out["ignored"])
        self.assertNotIn("Amount", out["ignored"])

    def test_treasurer(self):
        gift = lambda date, amount, name, addr="", email="", item="PUBLIC/PRIVATE:Pantry Programs", acct="Public/Private Donations": \
            ["", date, amount, name, addr, email, item, acct]
        rows = [
            ["Business", "", "", "", "", "", "", ""],
            gift("07/01/2025", "100.00", "Acme Widgets", "5 Main Street Warrenton, VA 20186", "info@acme.test"),
            ["Total Business", "", "", "", "", "", "", ""],
            ["Individual", "", "", "", "", "", "", ""],
            gift("07/02/2025", "30.00", "Doe, Jane Q", "321 Walker Drive, #301 Warrenton, VA 20186", "", "PUBLIC/PRIVATE:Seniors"),
            gift("07/02/2025", "30.00", "Doe, Jane Q", "321 Walker Drive, #301 Warrenton, VA 20186", "", "PUBLIC/PRIVATE:Seniors"),
            ["Foundation", "", "", "", "", "", "", ""],
            gift("07/03/2025", "500", "Mighty Cause (not a) Foundation", "", "", "", "Foundation Funding"),
            gift("07/04/2025", "250", "Some Family Foundation", "returned, not delivable, don't send", "", "", "Foundation Funding"),
        ]
        out = self.convert("trs_convert", workbook({"Sheet1": (TREASURER_HEADERS, rows)}))
        cash, donors = out["rows"]["cash"], out["rows"]["donors"]
        self.assertEqual(sorted(map(int, cash)), [3, 6, 7, 10])                  # group, total and Mighty Cause lines are not gifts
        acme = donors["3"]
        self.assertEqual((acme["Donor type"], acme["Organization name"], acme["Street"], acme["City"], acme["State"], acme["ZIP"]),
                         ("organization", "Acme Widgets", "5 Main Street", "Warrenton", "VA", "20186"))
        self.assertEqual(cash["3"]["Donor organization"], "Acme Widgets")
        jane = donors["6"]
        self.assertEqual((jane["Donor type"], jane["First name"], jane["Middle name"], jane["Last name"], jane["Street"], jane["Donor since"]),
                         ("individual", "Jane", "Q", "Doe", "321 Walker Drive #301", "07/02/2025"))
        self.assertEqual(donors["10"]["Donor type"], "foundation")
        self.assertIn("Address on file: returned", donors["10"]["Notes"])
        self.assertEqual((donors["10"]["Street"], donors["10"]["City"]), ("", ""))
        self.assertIn("Program: Seniors", cash["6"]["Reason / notes"])
        self.assertIn("Fund: Public/Private Donations", cash["6"]["Reason / notes"])
        ids = [cash["6"]["Source ID"], cash["7"]["Source ID"]]
        self.assertNotEqual(ids[0], ids[1])                                      # identical gifts on one day each get a number
        self.assertEqual((ids[0].rsplit("-", 1)[0] == ids[1].rsplit("-", 1)[0], ids[0][-2:], ids[1][-2:]), (True, "-1", "-2"))
        self.assertEqual((cash["3"]["Payment method"], cash["3"]["Platform"], cash["3"]["Source"]), ("other", "other", "Treasurer"))
        self.assertTrue(any("Mighty Cause" in m for m in out["messages"]))
        self.assertTrue(any("could not be split" in m for m in out["messages"]))

    def test_treasurer_address_parser(self):
        cases = {
            "6509 Rockbridge Street Warrenton, VA 20187": ("6509 Rockbridge Street", "Warrenton", "VA", "20187", ""),
            "PO Box 338 The Plains, VA 20198": ("PO Box 338", "The Plains", "VA", "20198", ""),
            "5500 Cherokee Avenue #550 Alexandria, VA 22312": ("5500 Cherokee Avenue #550", "Alexandria", "VA", "22312", ""),
            "321 Walker Drive, #301 Warrenton, VA 20186": ("321 Walker Drive #301", "Warrenton", "VA", "20186", ""),
            "Charity Lodge No. 27 5532 Snow Mountain Road Broad Run, VA 20137": ("5532 Snow Mountain Road", "Broad Run", "VA", "20137",
                                                                                "Address line: Charity Lodge No. 27"),
            "Donor Advised Fund PO Box 770001 Boston, MA 02205": ("PO Box 770001", "Boston", "MA", "02205", "Address line: Donor Advised Fund"),
            "returned, not delivable, don't send": ("", "", "", "", "returned, not delivable, don't send"),
            "": ("", "", "", "", ""),
        }
        got = php("return array_map('trs_parse_address', $in['addrs']);", addrs=list(cases))
        for (raw, want), parsed in zip(cases.items(), got):
            with self.subTest(address=raw):
                self.assertEqual((parsed["street"], parsed["city"], parsed["state"], parsed["zip"], parsed["note"]), want)

    def test_master_donor_database(self):
        donors_rows = [
            ["Foundation Grantor", "Big Foundation", "", "", "", "", "", "", "", "", "", "", ""],
            ["Business Staff", "Acme", "Sam", "Lee", "7 B St", "Town", "VA", "2109", "sam@x.test", "", "", "", ""],
            ["Individual (*keep private*)", "", "Pat", "Quiet", "", "", "", "", "pat@x.test", "", "", "", ""],
            ["Individual", "Facebook/Meta Donation", "", "", "", "", "", "", "", "", "", "", ""],
            ["Church", "First Baptist", "Rev", "Moss", "", "", "", "", "", "", "", "", ""],
            ["Individual", "", "Gone", "Bounce", "", "", "", "", "gone@x.test", "", "", "", ""],
            ["Individual", "", "Una", "Sub", "", "", "", "", "sub@x.test", "", "", "", ""],
            ["Individual", "", "Eve", "Ok", "", "", "", "", "eve@x.test", "", "", "", ""],
            ["BB&SS DONORS", "", "Ben", "Buddy", "", "", "", "", "", "", "", "", ""],
            [""] * 13,
        ]
        donations_rows = [["Elaine", "Postcard", "Individual", "", "Eve", "Ok", "", "", "", "", "eve@x.test", "1", "tracker note"]]
        wb = workbook({
            "Donations": (MASTER_DONATIONS_HEADERS, donations_rows),              # listed first on purpose: Donors is processed first
            "Donors": (MASTER_DONORS_HEADERS, donors_rows),
            "Bad Emails": (["gone@x.test", "bad email"], [["sub@x.test", "unsubscribe"]]),
            "Mailing Costs": (["Item", "Cost"], [["stamps", "10"]]),
        })
        out = self.convert("mdb_convert", wb)
        d = out["rows"]["donors"]
        self.assertEqual(sorted(map(int, d)), list(range(2, 11)))               # the blank row (11) is skipped, the Donations row merges
        self.assertEqual(d["2"]["Donor type"], "foundation")
        self.assertEqual((d["3"]["Donor type"], d["3"]["ZIP"]), ("individual", "02109"))
        self.assertIn("Affiliation: Acme", d["3"]["Notes"])
        self.assertEqual((d["4"]["Do not contact"], d["4"]["Email updates"]), ("Yes", "No"))
        self.assertEqual((d["5"]["Donor type"], d["5"]["Organization name"], d["5"]["First name"]), ("organization", "Facebook/Meta Donation", ""))
        self.assertEqual((d["6"]["Donor type"], d["6"]["Organization contact"]), ("organization", "Rev Moss"))
        self.assertEqual(d["7"]["Email"], "")
        self.assertIn("Email bounced: gone@x.test", d["7"]["Notes"])
        self.assertIn("Email unsubscribed", d["8"]["Notes"])
        self.assertEqual(d["8"]["Email updates"], "No")
        eve = d["9"]
        self.assertEqual((eve["Email updates"], eve["Volunteer"], eve["Preferred contact"]), ("Yes", "Yes", "mail"))
        self.assertIn("tracker note", eve["Notes"])
        self.assertIn("Source: Elaine", eve["Notes"])
        self.assertEqual(d["10"]["Donor type"], "individual")
        self.assertTrue(any("Skipped sheet" in m and "Mailing Costs" in m for m in out["messages"]))
        self.assertIn("monthly totals", out["ignored"])
        self.assertIn("Lifetime Mighty Cause (2020-Dec 2025)", out["ignored"])

    def test_master_donor_types(self):
        cases = {"Individual": ("individual", False, False), "Individual (*keep private*)": ("individual", False, True),
                 "Foundation Grantor": ("foundation", False, False), "Donor Advised Fund": ("foundation", False, False), "Trust": ("foundation", False, False),
                 "Business": ("organization", False, False), "Buisness": ("organization", False, False), "Church": ("organization", False, False),
                 "Nonprofit Org 501(c)": ("organization", False, False), "Government Agency": ("organization", False, False),
                 "Clubs & Groups": ("organization", False, False), "School or Youth Group": ("organization", False, False),
                 "Civic Group": ("organization", False, False), "Employer Matching Funds": ("organization", False, False),
                 "Business Staff": ("individual", False, False), "Board Member": ("individual", False, False),
                 "Volunteer Staff (Current)": ("individual", True, False), "Volunteer (Former)": ("individual", False, False),
                 "BB&SS DONORS": ("individual", False, False), "Organization Member": ("individual", False, False),
                 "Individual & QCD Donor": ("individual", False, False), "Something New": ("", False, False)}
        got = php("return array_map('mdb_type', $in['types']);", types=list(cases))
        for (raw, want), result in zip(cases.items(), got):
            with self.subTest(type=raw):
                self.assertEqual(tuple(result), want)

    def test_benevity(self):
        def row(**kw):
            return rowdict(BENEVITY_HEADERS, Disbursement_Date="2025-04-01T00:00:00Z", Payment_Method="EFT",
                          Donation_Currency="USD", **kw)
        rows = [
            row(Transaction_ID="T1", Donation_Date="2025-03-04T16:25:06Z", Donation_Amount="10", Match_Amount="0", Cause_Support_Fee="0.29",
                Donation_Type="User Donation", Donor_First_Name="Bea", Donor_Last_Name="Giver", Donor_Email="bea@x.test", Company_Name="Company A"),
            row(Transaction_ID="T2", Donation_Date="2025-03-05T10:00:00Z", Donation_Amount="25", Donation_Type="User Donation", Company_Name="Company B",
                Donor_First_Name="Not shared by donor", Donor_Last_Name="Not shared by donor", Donor_Email="Not shared by donor"),
            row(Transaction_ID="T3", Donation_Date="2025-03-06T10:00:00Z", Donation_Amount="0", Match_Amount="250", Donation_Type="Match",
                Company_Name="Micron Technology Foundation, Inc", Donor_First_Name="Bea", Donor_Last_Name="Giver", Donor_Email="bea@x.test"),
            row(Transaction_ID="T4", Donation_Date="2025-03-07T10:00:00Z", Donation_Amount="120", Match_Amount="120", Donation_Type="Match",
                Company_Name="Dominion Energy"),
            row(Transaction_ID="T5", Donation_Date="2025-03-08T10:00:00Z", Donation_Amount="1250", Match_Amount="1250", Donation_Type="User Portfolio Donation",
                Donor_First_Name="Cy", Donor_Last_Name="Giver", Donor_Email="cy@x.test", Donor_Comment="In honor of Pat Doe"),
            row(Transaction_ID="T6", Donation_Date="2025-03-09T10:00:00Z", Donation_Amount="500", Donation_Type="Corporate Donation", Company_Name="Starbucks",
                Community_Investment_Grant_Requirements="GRANT via Grants by Benevity :: Project name: May PowerPacks :: Reference #: 2026030018 :: Notes:"),
            row(Transaction_ID="T7", Donation_Date="2025-03-10T10:00:00Z", Donation_Amount="0", Match_Amount="0", Donation_Type="User Donation"),
        ]
        out = self.convert("ben_convert", workbook({"Sheet1": (BENEVITY_HEADERS, [[r[h] for h in BENEVITY_HEADERS] for r in rows])}))
        cash, donors = out["rows"]["cash"], out["rows"]["donors"]
        self.assertEqual(sorted(map(int, cash)), [2, 3, 4, 5, 6, 7])             # the zero-amount row (8) is dropped
        g = cash["2"]
        self.assertEqual((g["Amount"], g["Fee"], g["Payment method"], g["Platform"], g["Donation date"], g["Source ID"], g["Donor first name"], g["Donor email"]),
                         ("10.00", "0.29", "online", "benevity", "2025-03-04", "T1", "Bea", "bea@x.test"))
        self.assertIn("Company: Company A", g["Reason / notes"])
        anon = cash["3"]
        self.assertEqual((anon["Donor email"], anon["Donor first name"], anon["Donor organization"]), ("", "", ""))
        self.assertIn("Company: Company B", anon["Reason / notes"])
        match = cash["4"]                                                         # donation 0, match 250: the match is the gift
        self.assertEqual((match["Amount"], match["Donor organization"], match["Source ID"]), ("250.00", "Micron Technology Foundation, Inc", "T3-M"))
        self.assertIn("Matching gift for a donation by Bea Giver", match["Reason / notes"])
        self.assertEqual((cash["5"]["Amount"], cash["5"]["Donor organization"]), ("120.00", "Dominion Energy"))   # donation 120, match 120: once
        portfolio = cash["6"]
        self.assertEqual((portfolio["Amount"], portfolio["In honor of"]), ("1250.00", "In honor of Pat Doe"))
        self.assertIn("Match listed on this row: 1250.00", portfolio["Reason / notes"])                         # not imported twice
        corporate = cash["7"]
        self.assertEqual((corporate["Amount"], corporate["Donor organization"]), ("500.00", "Starbucks"))
        self.assertIn("Grant: May PowerPacks (ref 2026030018)", corporate["Reason / notes"])
        self.assertEqual(sorted(map(int, donors)), [2, 4, 5, 6, 7])
        self.assertEqual((donors["4"]["Donor type"], donors["5"]["Donor type"], donors["2"]["Donor type"]), ("foundation", "organization", "individual"))
        self.assertTrue(any("no amount" in m for m in out["messages"]))
        self.assertTrue(any("match amount" in m for m in out["messages"]))
        self.assertTrue(any("anonymous donor" in m for m in out["messages"]))


# ---------------------------------------------------------------------------------------------------------------
# The whole flow
# ---------------------------------------------------------------------------------------------------------------
class BulkImportTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not fixture("migrations_ready"):
            raise AssertionError("run make migrate first: migrations 024 and 025 are needed")
        prefix = "bulk_test_" + secrets.token_hex(5)
        cls.users = {role: {"id": f"{prefix}_{role}", "name": f"Bulk test {role}", "first": "Bulk", "last": role.capitalize(),
                            "password": "Blk9!" + secrets.token_hex(8), "role": role} for role in ("admin", "viewer")}
        for user in cls.users.values():
            fixture("user_create", user=user)
            cls.addClassCleanup(fixture, "user_delete", id=user["id"])

    def setUp(self):
        self.marker = "bulk" + secrets.token_hex(5)
        self.bulks, self.batch_ids = [], []
        self.addCleanup(lambda: fixture("cleanup", marker=self.marker, bulks=self.bulks, batches=self.batch_ids))
        self.admin = self.login("admin")

    # ---- helpers ----

    def login(self, role):
        browser = Browser()
        user = self.users[role]
        status, _, _ = browser.request("login.php", {"csrf_token": browser.token(), "username": user["id"], "password": user["password"]})
        self.assertEqual(status, 303, role)
        return browser

    def post_files(self, files, browser=None, action="bulk_upload", extra=()):
        browser = browser or self.admin
        pairs = [("csrf_token", browser.token("dataImports.php")), ("action", action), *extra]
        body, headers = multipart(pairs, files)
        status, response_headers, text = browser.request("importHandler.php", body, headers)
        assert_no_php_errors_in(self, text)
        return status, response_headers, text

    def upload(self, *files):
        """Uploads (filename, bytes) pairs in bulk mode; returns the bulk id and the preview page."""
        status, headers, _ = self.post_files([("files[]", n, c, XLSX if n.endswith(".xlsx") else CSV) for n, c in files])
        self.assertEqual(status, 303)
        match = re.fullmatch(r"importBulk\.php\?bulk=([a-f0-9]{16})", headers["Location"])
        self.assertIsNotNone(match, headers["Location"])
        bulk = match.group(1)
        self.bulks.append(bulk)
        return bulk, self.page(bulk)

    def page(self, bulk, browser=None):
        status, _, body = (browser or self.admin).request(f"importBulk.php?bulk={bulk}")
        self.assertEqual(status, 200)
        assert_no_php_errors_in(self, body)
        return body

    def act(self, action, bulk, file="", browser=None):
        browser = browser or self.admin
        data = {"csrf_token": browser.token("dataImports.php"), "action": action, "bulk": bulk}
        if file:
            data["file"] = file
        status, headers, body = browser.request("importHandler.php", data)
        assert_no_php_errors_in(self, body)
        return status, headers

    def row_action(self, action, row_id, bulk=None, back="bulk"):
        data = {"csrf_token": self.admin.token("dataImports.php"), "action": action, "row": str(row_id)}
        if back:
            data["back"] = back
        status, headers, body = self.admin.request("importHandler.php", data)
        assert_no_php_errors_in(self, body)
        return status, headers

    def snap(self):
        return fixture("snapshot", marker=self.marker, bulks=self.bulks, batches=self.batch_ids)

    @staticmethod
    def batch(snap, file, kind):
        found = [b for b in snap["batches"] if b["source_file"] == file and b["import_type"] == kind]
        assert len(found) == 1, (file, kind, [(b["source_file"], b["import_type"]) for b in snap["batches"]])
        return found[0]

    @staticmethod
    def states(snap, batch):
        return dict(Counter(r["status"] for r in snap["rows"] if r["batch_id"] == batch["id"]))

    @staticmethod
    def rows_of(snap, batch):
        return [r for r in snap["rows"] if r["batch_id"] == batch["id"]]

    def donor(self, snap, **match):
        found = [d for d in snap["donors"] if all(d[k] == v for k, v in match.items())]
        self.assertEqual(len(found), 1, (match, [(d["first"], d["last"], d["email"]) for d in snap["donors"]]))
        return found[0]

    def seed_donors(self):
        m = self.marker
        fixture("seed", marker=m, donors=[
            {"first": "Stored", "last": "Match" + m, "email": f"{m}-stored@example.test", "street": "10 Stored Road", "city": "Warrenton", "state": "VA", "zip": "20186"},
            {"first": "Avery", "last": "Solo" + m, "email": "", "street": "1 Old Road", "city": "Warrenton", "state": "VA", "zip": "20186"},
        ])

    # ---- file builders (every name, email and id carries the marker so cleanup finds them) ----

    def mc_file(self, name="mc.csv"):
        m = self.marker
        base = {"Donor First Name": "Mighty", "Donor Last Name": "Cause" + m, "Address": "22 Main Street", "City": "Warrenton", "State": "VA",
                "Zip": "20186", "Email": f"{m}-mc@example.test", "Type": "Online", "Payment Method": "Credit Card", "Date": "01/15/2025"}
        rows = [
            rowdict(MC_HEADERS, **{**base, "Tracking #": f"MC-{m}-001", "Amount": "25", "Platform Rate": "2.9"}),
            rowdict(MC_HEADERS, **{**base, "Tracking #": f"MC-{m}-002", "Amount": "10", "Payment Method": "PayPal"}),
            rowdict(MC_HEADERS, **{**base, "Tracking #": f"MC-{m}-002", "Amount": "99"}),                       # the same id twice
            rowdict(MC_HEADERS, **{**base, "Tracking #": f"MC-{m}-003", "Date": "not-a-date", "Amount": "5"}),   # an error row
            rowdict(MC_HEADERS, **{**base, "Tracking #": f"MC-{m}-004", "Amount": "7", "Refund": "7"}),          # refunded: dropped
        ]
        return name, to_csv(table(MC_HEADERS, rows), bom=True)

    def master_file(self, name="master.xlsx"):
        m = self.marker
        rows = [
            {"Type of Donor": "Individual", "Donor First Name": "Stored", "Donor Last Name": "Match" + m, "Street Address": "10 Stored Road", "Town": "Warrenton",
             "State": "VA", "Zip": "20186", "Email": f"{m}-stored@example.test"},                                        # exactly the donor that exists
            {"Type of Donor": "Individual", "Donor First Name": "Changed", "Donor Last Name": "Name" + m, "Email": f"{m}-stored@example.test"},   # same email, other name
            {"Type of Donor": "Individual", "Donor First Name": "Fresh", "Donor Last Name": "New" + m, "Email": f"{m}-fresh@example.test",
             "Lifetime Mighty Cause (2020-Dec 2025)": "500"},
            {"Type of Donor": "Church", "Business / Foundation Name": f"First Church {m}", "Donor First Name": "Rev", "Donor Last Name": "Moss"},
            {"Type of Donor": "Individual", "Donor First Name": "Bo", "Donor Last Name": "Bounce" + m, "Email": f"{m}-bad@example.test"},
            {"Type of Donor": "Individual", "Donor First Name": "Avery", "Donor Last Name": "Solo" + m, "Street Address": "2 New Road", "Town": "Warrenton",
             "State": "VA", "Zip": "20186"},                                                                           # same name, other street
        ]
        donations = [{"Source": "Elaine", "Column C": "Individual", "Donor First Name": "Fresh", "Donor Last Name": "New" + m, "Email": f"{m}-fresh@example.test",
                      "Volunteer": "1", "Notes": "tracker note"}]
        return name, to_xlsx({
            "Donors": table(MASTER_DONORS_HEADERS, [{**rowdict(MASTER_DONORS_HEADERS), **r} for r in rows]),
            "Donations": table(MASTER_DONATIONS_HEADERS, [{**rowdict(MASTER_DONATIONS_HEADERS), **r} for r in donations]),
            "Bad Emails": [[f"{m}-bad@example.test", "bad email"], [f"{m}-other@example.test", "unsubscribe"]],
            "Mailing Costs": [["Item", "Cost"], ["stamps", "10"]],
        })

    def treasurer_file(self, name="treasurer.xlsx"):
        m = self.marker
        gift = lambda date, amount, who, addr="", email="": [None, None, None, date, amount, who, addr, email, "PUBLIC/PRIVATE:Pantry Programs", "Public/Private Donations"]
        return name, to_xlsx({"Sheet1": [
            [None, None, None, "Date", "Amount", "Name", "Name Address", "Name E-Mail", "Item", "Account"],     # columns A to C have no heading
            [None, "Individual"],
            gift("07/19/2025", "30.00", f"Treasurer{m}, Taylor Q", "12 Sample Street Warrenton, VA 20186"),
            gift("07/20/2025", "45.50", f"Treasurer{m}, Taylor Q", "12 Sample Street Warrenton, VA 20186"),
            [None, "Total Individual"],
            [None, "Business"],
            gift("07/21/2025", "500", "Mighty Cause (not a) Foundation"),                                            # a deposit of gifts that come by another dump
            gift("07/22/2025", "200", f"Acme Pantry Supplies {m}", "PO Box 338 The Plains, VA 20198", f"{m}-acme@example.test"),
        ]})

    def benevity_file(self, name="benevity.xlsx"):
        m = self.marker
        def row(**kw):
            return rowdict(BENEVITY_HEADERS, Disbursement_Date="2025-04-01T00:00:00Z", Payment_Method="EFT",
                           Donation_Currency="USD", **kw)
        rows = [
            row(Transaction_ID=f"BEN-{m}-1", Donation_Date="2025-03-04T16:25:06Z", Donation_Amount="10", Match_Amount="0", Cause_Support_Fee="0.29", Donation_Type="User Donation",
                Donor_First_Name="Bea", Donor_Last_Name="Giver" + m, Donor_Email=f"{m}-bea@example.test", Company_Name="Company A"),
            row(Transaction_ID=f"BEN-{m}-2", Donation_Date="2025-03-05T10:00:00Z", Donation_Amount="25", Donation_Type="User Donation", Company_Name="Company B",
                Donor_First_Name="Not shared by donor", Donor_Last_Name="Not shared by donor", Donor_Email="Not shared by donor"),
            row(Transaction_ID=f"BEN-{m}-3", Donation_Date="2025-03-06T10:00:00Z", Donation_Amount="0", Match_Amount="250", Donation_Type="Match",
                Company_Name=f"Match Foundation {m}, Inc", Donor_First_Name="Bea", Donor_Last_Name="Giver" + m, Donor_Email=f"{m}-bea@example.test"),
            row(Transaction_ID=f"BEN-{m}-4", Donation_Date="2025-03-07T10:00:00Z", Donation_Amount="1250", Match_Amount="1250", Donation_Type="User Portfolio Donation",
                Donor_First_Name="Cy", Donor_Last_Name="Giver" + m, Donor_Email=f"{m}-cy@example.test"),
            row(Transaction_ID=f"BEN-{m}-5", Donation_Date="2025-03-08T10:00:00Z", Donation_Amount="0", Match_Amount="0", Donation_Type="User Donation"),
        ]
        return name, to_xlsx({"Sheet1": table(BENEVITY_HEADERS, rows)})

    # ---- the flow ----

    def test_four_sources_one_unrecognized_upload_and_import(self):
        m = self.marker
        self.seed_donors()
        bulk, page = self.upload(self.mc_file(), self.master_file(), self.treasurer_file(), self.benevity_file(), ("junk.csv", to_csv([["Name", "Total"], ["a", "1"]])))
        snap = self.snap()

        # Each file was detected on its own; the unrecognized one wrote nothing and says why.
        self.assertEqual({b["source_file"]: b["source"] for b in snap["batches"]},
                         {"mc.csv": "mightycause_donations", "master.xlsx": "mightycause_donors", "treasurer.xlsx": "treasurer", "benevity.xlsx": "benevity"})
        self.assertNotIn("junk.csv", {b["source_file"] for b in snap["batches"]})
        self.assertIn("junk.csv", page)
        self.assertIn("was not recognized", page)
        self.assertIn("Platform Rate", page)                                       # yellow banner: columns that were not imported
        self.assertIn("were not imported", page)
        self.assertIn("refund", page)
        self.assertIn("Mighty Cause or Benevity", page)
        self.assertIn("ready to import", page)                                     # green banner after the check
        self.assertEqual([g for g in snap["gifts"] if g["external_source"]], [])   # nothing is saved before Import

        mc_donors, mc_cash = self.batch(snap, "mc.csv", "donors"), self.batch(snap, "mc.csv", "cash")
        self.assertEqual((mc_donors["rows_total"], self.states(snap, mc_donors)), (1, {"ready": 1}))
        self.assertEqual((mc_cash["rows_total"], self.states(snap, mc_cash)), (4, {"ready": 3, "error": 1}))   # the refund row is not a row
        master = self.batch(snap, "master.xlsx", "donors")
        self.assertEqual(self.states(snap, master), {"skipped": 1, "duplicate": 2, "ready": 3})
        self.assertEqual(self.states(snap, self.batch(snap, "treasurer.xlsx", "donors")), {"ready": 2})
        self.assertEqual(self.states(snap, self.batch(snap, "treasurer.xlsx", "cash")), {"ready": 3})           # gifts of people created in the same file
        self.assertEqual(self.states(snap, self.batch(snap, "benevity.xlsx", "donors")), {"ready": 3})
        self.assertEqual(self.states(snap, self.batch(snap, "benevity.xlsx", "cash")), {"ready": 4})

        status, headers = self.act("bulk_import", bulk)
        self.assertEqual((status, headers["Location"]), (303, f"importBulk.php?bulk={bulk}&done=imported"))
        done = self.page(bulk, self.admin)
        self.assertIn("Imported", done)
        snap = self.snap()
        self.assertEqual({b["status"] for b in snap["batches"]}, {"imported"})
        self.assertEqual(self.states(snap, self.batch(snap, "mc.csv", "cash")), {"imported": 2, "duplicate": 1, "error": 1})
        self.assertEqual(self.states(snap, self.batch(snap, "mc.csv", "donors")), {"imported": 1})
        self.assertEqual(self.states(snap, self.batch(snap, "treasurer.xlsx", "cash")), {"imported": 3})
        self.assertEqual(self.states(snap, self.batch(snap, "benevity.xlsx", "cash")), {"imported": 4})

        # What landed in the real tables.
        mc = self.donor(snap, email=f"{m}-mc@example.test")
        mc_gifts = sorted((g["external_id"], g["amount"]) for g in snap["gifts"] if g["donorID"] == mc["id"])
        self.assertEqual(mc_gifts, [(f"MC-{m}-001", "25.00"), (f"MC-{m}-002", "10.00")])
        self.assertEqual({g["platform"] for g in snap["gifts"] if g["donorID"] == mc["id"]}, {"mighty_cause"})
        fresh = self.donor(snap, email=f"{m}-fresh@example.test")
        self.assertEqual((fresh["is_volunteer"], fresh["email_updates"], fresh["do_not_contact"]), (1, 1, 0))   # merged from the Donations sheet
        bounced = self.donor(snap, last="Bounce" + m)
        self.assertIsNone(bounced["email"])
        self.assertIn("Email bounced", bounced["notes"])
        church = self.donor(snap, org_name=f"First Church {m}")
        self.assertEqual(church["donor_type"], "organization")
        self.assertEqual(len([d for d in snap["donors"] if d["last"] == "Name" + m]), 0)     # the same-email conflict was not imported
        self.assertEqual(len([d for d in snap["donors"] if d["last"] == "Match" + m]), 1)    # nor was the exact match added again
        taylor = self.donor(snap, last="Treasurer" + m)
        self.assertEqual((taylor["first"], taylor["street"], taylor["city"], taylor["zip"]), ("Taylor", "12 Sample Street", "Warrenton", "20186"))
        self.assertEqual(sorted(g["amount"] for g in snap["gifts"] if g["donorID"] == taylor["id"]), ["30.00", "45.50"])
        self.assertEqual({g["external_source"] for g in snap["gifts"] if g["donorID"] == taylor["id"]}, {"Treasurer"})
        acme = self.donor(snap, org_name=f"Acme Pantry Supplies {m}")
        self.assertEqual([g["amount"] for g in snap["gifts"] if g["donorID"] == acme["id"]], ["200.00"])
        self.assertFalse([g for g in snap["gifts"] if g["amount"] == "500.00"])                # the Mighty Cause deposit line
        by_id = {g["external_id"]: g for g in snap["gifts"]}
        self.assertEqual(by_id[f"BEN-{m}-1"]["fee"], "0.29")
        self.assertEqual(by_id[f"BEN-{m}-2"]["donorID"], 999)                                  # not shared: the anonymous donor
        match_gift = by_id[f"BEN-{m}-3-M"]
        self.assertEqual(match_gift["amount"], "250.00")
        self.assertEqual(self.donor(snap, org_name=f"Match Foundation {m}, Inc")["donor_type"], "foundation")
        self.assertEqual(match_gift["donorID"], self.donor(snap, org_name=f"Match Foundation {m}, Inc")["id"])
        self.assertIn("Match listed on this row", by_id[f"BEN-{m}-4"]["reason"])
        self.assertEqual(by_id[f"BEN-{m}-4"]["amount"], "1250.00")

    def test_reupload_skips_what_is_already_in(self):
        bulk, _ = self.upload(self.mc_file())
        self.act("bulk_import", bulk)
        again, page = self.upload(self.mc_file())
        snap = self.snap()
        donors = [b for b in snap["batches"] if b["bulk_id"] == again and b["import_type"] == "donors"][0]
        cash = [b for b in snap["batches"] if b["bulk_id"] == again and b["import_type"] == "cash"][0]
        self.assertEqual(self.states(snap, donors), {"skipped": 1})                    # the donor is already there
        self.assertEqual(self.states(snap, cash), {"duplicate": 3, "error": 1})        # same Tracking # -> same gift
        self.assertTrue(any("Already in FISH Net" in (r["problem"] or "") for r in self.rows_of(snap, donors)))
        self.act("bulk_import", again)
        snap = self.snap()
        self.assertEqual(len([g for g in snap["gifts"] if g["external_id"] == f"MC-{self.marker}-001"]), 1)

    def test_bom_with_every_cell_quoted_is_read(self):
        name, _ = self.mc_file()
        m = self.marker
        base = {"Donor First Name": "Quoted", "Donor Last Name": "Bom" + m, "Email": f"{m}-qb@example.test",
                "Type": "Online", "Payment Method": "Credit Card", "Date": "01/15/2025"}
        row = rowdict(MC_HEADERS, **{**base, "Tracking #": f"MC-{m}-QB", "Amount": "5"})
        bulk, page = self.upload((name, to_csv(table(MC_HEADERS, [row]), bom=True, quote_all=True)))
        self.assertIn("ready to import", page)
        self.assertNotIn("No rows could be read", page)

    def test_nothing_is_saved_until_import_and_cancel_drops_it(self):
        bulk, _ = self.upload(self.mc_file())
        snap = self.snap()
        self.assertEqual([d for d in snap["donors"] if d["email"] == f"{self.marker}-mc@example.test"], [])
        status, headers = self.act("bulk_cancel", bulk)
        self.assertEqual((status, headers["Location"]), (303, f"importBulk.php?bulk={bulk}&done=cancelled"))
        snap = self.snap()
        self.assertEqual({b["status"] for b in snap["batches"]}, {"cancelled"})
        self.assertEqual([d for d in snap["donors"] if d["email"] == f"{self.marker}-mc@example.test"], [])
        self.assertEqual([g for g in snap["gifts"] if g["external_source"]], [])

    def test_import_one_file_of_two(self):
        bulk, _ = self.upload(self.treasurer_file(), self.benevity_file())
        self.act("bulk_import", bulk, file="treasurer.xlsx")
        snap = self.snap()
        self.assertEqual({b["status"] for b in snap["batches"] if b["source_file"] == "treasurer.xlsx"}, {"imported"})
        self.assertEqual({b["status"] for b in snap["batches"] if b["source_file"] == "benevity.xlsx"}, {"checked"})
        self.assertTrue([g for g in snap["gifts"] if g["external_source"] == "Treasurer"])
        self.assertFalse([g for g in snap["gifts"] if g["external_source"] == "Benevity"])

    def test_review_actions_come_back_to_the_bulk_page(self):
        self.seed_donors()
        bulk, _ = self.upload(self.master_file())
        snap = self.snap()
        rows = self.rows_of(snap, self.batch(snap, "master.xlsx", "donors"))
        changed = [r for r in rows if "Name" + self.marker in r["data"]][0]
        solo = [r for r in rows if "New Road" in r["data"]][0]
        self.assertEqual((changed["status"], solo["status"]), ("duplicate", "duplicate"))
        self.assertIn("differ", changed["problem"])
        self.assertTrue(changed["match_id"] and solo["match_id"])

        status, _, body = self.admin.request(f"importFix.php?row={changed['id']}&back=bulk")
        self.assertEqual(status, 200)
        self.assertIn('name="back" value="bulk"', body)
        self.assertIn(f"importBulk.php?bulk={bulk}", body)

        status, headers = self.row_action("skip", changed["id"])
        self.assertEqual((status, headers["Location"]), (303, f"importBulk.php?bulk={bulk}&review=later"))
        status, headers = self.row_action("force", solo["id"])                         # Import anyway
        self.assertEqual(status, 303)
        self.assertTrue(headers["Location"].startswith(f"importBulk.php?bulk={bulk}"))
        snap = self.snap()
        states = {r["id"]: r["status"] for r in snap["rows"]}
        self.assertEqual((states[changed["id"]], states[solo["id"]]), ("review", "ready"))
        self.act("bulk_import", bulk)
        snap = self.snap()
        solos = [d for d in snap["donors"] if d["last"] == "Solo" + self.marker]
        self.assertEqual(sorted(d["street"] for d in solos), ["1 Old Road", "2 New Road"])    # a second Avery Solo, because we said so
        self.assertEqual([d for d in snap["donors"] if d["last"] == "Name" + self.marker], [])

    def test_unrecognized_empty_and_wrong_files_each_say_why(self):
        bulk, page = self.upload(("junk.csv", to_csv([["Name", "Total"], ["a", "1"]])), ("notes.txt", b"hello"),
                                 ("empty.csv", to_csv([["Tracking #", "Platform Rate"]])), ("broken.xlsx", b"not a zip file"))
        self.assertIn("was not recognized", page)
        self.assertIn("Upload a .csv or .xlsx file.", page)
        self.assertIn("no rows to import", page)
        self.assertIn("broken.xlsx", page)
        self.assertEqual(self.snap()["batches"], [])

    def test_one_bad_file_does_not_stop_the_others(self):
        bulk, page = self.upload(("junk.csv", to_csv([["Name"], ["a"]])), self.mc_file(), ("notes.txt", b"hello"))
        snap = self.snap()
        self.assertEqual({b["source_file"] for b in snap["batches"]}, {"mc.csv"})
        self.assertIn("junk.csv", page)
        self.assertIn("notes.txt", page)
        self.assertIn("ready to import", page)

    def test_two_files_with_one_name_are_told_apart(self):
        bulk, _ = self.upload(self.treasurer_file("same.xlsx"), self.treasurer_file("same.xlsx"))
        names = {b["source_file"] for b in self.snap()["batches"]}
        self.assertEqual(names, {"same.xlsx", "same.xlsx (2)"})

    def test_upload_limits(self):
        status, headers, _ = self.post_files([])
        self.assertEqual((status, headers["Location"]), (303, "dataImports.php?import_error=nofile"))
        files = [("files[]", f"f{i}.csv", to_csv([["a"], ["b"]]), CSV) for i in range(11)]
        status, headers, _ = self.post_files(files)
        self.assertEqual((status, headers["Location"]), (303, "dataImports.php?import_error=bulk_count"))
        _, page = self.admin.request("dataImports.php?import_error=bulk_count")[1:]
        self.assertIn("at most 10 files", page)
        big = ("files[]", "big.csv", b"a,b\r\n" + b"x," * 8 * 1024 * 1024, CSV)           # about 16 MB, over the 15 MB limit
        status, headers, _ = self.post_files([big])
        if headers["Location"].startswith("dataImports.php?import_error=nofile"):
            self.skipTest("PHP's post_max_size / upload_max_filesize are below the bulk limits here; raise them (php.ini)")
        match = re.fullmatch(r"importBulk\.php\?bulk=([a-f0-9]{16})", headers["Location"])
        self.assertIsNotNone(match, headers["Location"])
        self.bulks.append(match.group(1))
        self.assertIn("too big", self.page(match.group(1)))

    def test_access_and_tokens(self):
        status, headers, body = Browser().request("importBulk.php?bulk=0123456789abcdef")
        self.assertEqual((status, headers["Location"], body), (303, "/login.php", ""))
        body, headers = multipart([("action", "bulk_upload")])
        self.assertEqual(self.admin.request("importHandler.php", body, headers)[0], 403)          # no form token
        self.assertEqual(self.admin.request("importBulk.php?bulk=zzz")[0], 303)                  # not a bulk id
        status, headers, _ = self.admin.request("importBulk.php?bulk=0123456789abcdef")
        self.assertEqual((status, headers["Location"]), (303, "dataImports.php"))                # an id that matches nothing
        viewer = self.login("viewer")                                                            # no data import permission
        status, _, body = viewer.request("importBulk.php?bulk=0123456789abcdef")
        self.assertEqual(status, 403)
        self.assertIn("do not have access", body)
        status, _, _ = self.post_files([("files[]", "a.csv", to_csv([["a"], ["b"]]), CSV)], browser=viewer)
        self.assertEqual(status, 403)
        self.assertEqual(self.snap()["batches"], [])
        status, _, _ = self.admin.request("importHandler.php", {"csrf_token": self.admin.token("dataImports.php"), "action": "bulk_import", "bulk": "0123456789abcdef"})
        self.assertEqual(status, 303)                                                            # nothing to import is not an error

    def test_page_offers_both_modes_and_links_bulk_batches(self):
        _, _, page = self.admin.request("dataImports.php")
        for needed in ('id="modeSingle"', 'id="modeBulk"', 'name="files[]"', 'value="bulk_upload"', 'name="type"', 'multiple'):
            self.assertIn(needed, page)
        bulk, _ = self.upload(self.mc_file())
        _, _, page = self.admin.request("dataImports.php")
        self.assertIn(f"importBulk.php?bulk={bulk}", page)                                      # Recent imports opens the bulk page

    def test_single_template_import_is_unchanged(self):
        m = self.marker
        rows = [["Donor type", "First name", "Last name", "Email"], ["individual", "Single", "Only" + m, f"{m}-single@example.test"]]
        body, headers = multipart([("csrf_token", self.admin.token("dataImports.php")), ("action", "upload"), ("type", "donors")],
                                  [("file", "single.csv", to_csv(rows), CSV)])
        status, response_headers, text = self.admin.request("importHandler.php", body, headers)
        assert_no_php_errors_in(self, text)
        match = re.fullmatch(r"importPreview\.php\?id=(\d+)", response_headers["Location"])
        self.assertEqual(status, 303)
        self.assertIsNotNone(match, response_headers["Location"])
        batch_id = int(match.group(1))
        self.batch_ids.append(batch_id)
        self.assertEqual(self.admin.request(response_headers["Location"])[0], 200)
        snap = self.snap()
        [batch] = snap["batches"]
        self.assertEqual((batch["import_type"], batch["status"], batch["bulk_id"], batch["source"]), ("donors", "checked", None, None))
        self.assertEqual(self.states(snap, batch), {"ready": 1})
        status, headers, _ = self.admin.request("importHandler.php", {"csrf_token": self.admin.token("dataImports.php"), "action": "import", "batch": str(batch_id)})
        self.assertEqual((status, headers["Location"]), (303, f"importPreview.php?id={batch_id}&done=1"))
        self.assertEqual(self.donor(self.snap(), last="Only" + m)["email"], f"{m}-single@example.test")

    def test_source_id_is_stored_only_when_given(self):
        # A single-template cash row with no Source ID keeps both columns empty; the unique key ignores blanks.
        m = self.marker
        self.seed_donors()
        heads = ["Donation date", "Donor email", "Amount", "Payment method", "Platform"]
        rows = [heads, ["01/15/2025", f"{m}-stored@example.test", "20", "cash", "in_person"], ["01/16/2025", f"{m}-stored@example.test", "21", "cash", "in_person"]]
        body, headers = multipart([("csrf_token", self.admin.token("dataImports.php")), ("action", "upload"), ("type", "cash")], [("file", "cash.csv", to_csv(rows), CSV)])
        status, response_headers, _ = self.admin.request("importHandler.php", body, headers)
        batch_id = int(re.search(r"id=(\d+)", response_headers["Location"]).group(1))
        self.batch_ids.append(batch_id)
        self.admin.request("importHandler.php", {"csrf_token": self.admin.token("dataImports.php"), "action": "import", "batch": str(batch_id)})
        gifts = [g for g in self.snap()["gifts"] if g["amount"] in ("20.00", "21.00")]
        self.assertEqual(len(gifts), 2)
        self.assertEqual({(g["external_source"], g["external_id"]) for g in gifts}, {(None, None)})


if __name__ == "__main__":
    unittest.main(verbosity=2)

