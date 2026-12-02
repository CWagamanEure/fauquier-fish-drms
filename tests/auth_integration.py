"""Run via `make test-auth` against the local Docker app and database."""

import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import unittest
import urllib.error
import urllib.parse
import urllib.request


ROOT = Path(__file__).resolve().parent.parent
BASE_URL = os.environ.get("FISH_TEST_BASE_URL", "http://127.0.0.1")

# List the application entry points explicitly so accidentally removing a guard
# does not also remove its regression coverage. Authenticated writes are limited
# to temporary accounts owned by this suite.
PROTECTED_PAGES = """
dashboard.php dataImports.php itemValues.php treasurer.php addExpense.php reports.php importHandler.php importPreview.php importFix.php donor.php donorProfile.php updateDonor.php
addDonor.php
download.php
addCampaign.php campaign.php campaigns.php addDonation.php donations.php viewDonation.php
addHours.php hours.php
communications.php addCommunication.php viewCommunication.php
exportData.php
addUser.php editUser.php manageUsers.php userPassword.php
ai-email-gen/index.php importBulk.php
""".split()
PROTECTED_APIS = """
ai-email-gen/send_email.php donorLookup.php
""".split()
# Entry points that deliberately have no login guard. Every other PHP file in the
# scanned directories must be in one of the two lists above, so a new page that
# forgets include/fishnet-layout.php fails test_every_entry_point_is_listed.
KNOWN_UNGUARDED = """
login.php logout.php index.php
""".split()
# login.php/logout.php: the login flow itself. index.php: only redirects the site root to dashboard.php,
# which carries the login guard (the old CASA home page was removed with the CASA cleanup).
# Old-app pages removed by UF2-158 and by the CASA cleanup: the dashboard must not link them and they must be gone.
REMOVED_NAV = ("viewAllEvents.php", "calendar.php", "searchindex.php", "donationAddEdit.php")
REMOVED_CASA_PAGES = ("ReportGeneration.php", "VolunteerRegister.php", "changePassword.php", "emailgen.php",
                      "export.php", "import.php", "viewProfile.php", "resources.php", "uploadResources.php",
                      "viewResources.php", "deleteResources.php", "resetPassword.php", "registrationForm.php",
                      "toggleLock.php", "send_email.php", "insertAdmin.php", "header.php", "footer.php",
                      "python/ImportHandler.php", "python/ExportHandler.php", "reportGeneration/formHandler.php",
                      "reportGeneration/reports/delHandler.php")
# Directories scanned for entry points. include/, database/, tests/ and sql/ hold no entry points.
ENTRY_POINT_GLOBS = ("*.php", "python/*.php", "reportGeneration/**/*.php", "ai-email-gen/*.php")
GUARD_MARKER = re.compile(r"fishnet-layout\.php|require_authentication\(")

FIXTURES_PHP = r"""
require 'database/dbinfo.php';
$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$con = connect();
$con->begin_transaction();
$rows = [];
foreach ($request['users'] as $user) {
    if ($request['action'] === 'create') {
        $stmt = $con->prepare('INSERT INTO dbpersons (id, name, password, accessLevel) VALUES (?, ?, ?, ?)');
        $hash = password_hash($user['password'], PASSWORD_BCRYPT);
        $stmt->bind_param('sssi', $user['id'], $user['name'], $hash, $user['level']);
    } elseif ($request['action'] === 'read') {
        $stmt = $con->prepare('SELECT id, accessLevel, role, status, (SELECT COUNT(*) FROM user_permissions WHERE user_id = dbpersons.id) AS permission_rows FROM dbpersons WHERE id = ?');
        $stmt->bind_param('s', $user['id']);
    } elseif ($request['action'] === 'status') {
        $stmt = $con->prepare('UPDATE dbpersons SET status = ? WHERE id = ?');
        $stmt->bind_param('ss', $user['status'], $user['id']);
    } else {
        $stmt = $con->prepare('DELETE FROM dbpersons WHERE id = ?');
        $stmt->bind_param('s', $user['id']);
    }
    $stmt->execute();
    if ($request['action'] === 'read') {
        $rows[] = $stmt->get_result()->fetch_assoc();
    }
    $stmt->close();
}
$con->commit();
$con->close();
if ($request['action'] === 'read') {
    echo json_encode($rows, JSON_THROW_ON_ERROR);
}
"""


PHP_ERROR = re.compile(r"(?:<b>)?(Fatal error|Warning|Notice|Deprecated)(?:</b>)?:")


def assert_no_php_errors_in(test, body):
    """Apache renders PHP diagnostics as <b>Warning</b>: ..., so match both the plain and HTML forms."""
    match = PHP_ERROR.search(body)
    test.assertIsNone(match, body[max(0, (match.start() if match else 0) - 80):(match.end() if match else 0) + 200])


def stored_username(username):
    # Existing PHP registration uses htmlspecialchars's HTML 4 apostrophe entity.
    return html.escape(username.strip(), quote=True).replace('&#x27;', '&#039;')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Browser:
    def __init__(self, base_url=BASE_URL):
        self.base_url = base_url
        self.cookies = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            NoRedirect(), urllib.request.HTTPCookieProcessor(self.cookies)
        )

    def request(self, path, data=None, headers=None, method=None):
        payload = data if isinstance(data, bytes) else (
            urllib.parse.urlencode(data).encode() if data is not None else None
        )
        request = urllib.request.Request(
            self.base_url + "/" + path, data=payload, headers=headers or {}, method=method
        )
        try:
            response = self.opener.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.headers, response.read().decode()

    def cookie_header(self):
        return "; ".join(f"{cookie.name}={cookie.value}" for cookie in self.cookies)

    def token(self, path="login.php"):
        status, _, body = self.request(path)
        assert status == 200, (path, status)
        token = re.search(r'name="csrf_token" value="([a-f0-9]{64})"', body)
        assert token, f"No form token at {path}"
        return token.group(1)


class AuthenticationTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        prefix = "auth_test_" + secrets.token_hex(8)
        cls.users = {
            level: {
                "id": f"{prefix}_{level}",
                "name": f"Authentication test level {level}",
                "password": " spaces & ' " + secrets.token_hex(12) + " ",
                "level": level,
            }
            for level in (-1, 0, 1, 2, 3, 4, None)
        }
        for user in cls.users.values():
            user["username"] = user["id"]
        cls.users[0]["username"] += "界" * 100
        cls.users[0]["id"] = cls.users[0]["username"]
        cls.users[1]["username"] += "'&<test>"
        cls.users[1]["id"] = stored_username(cls.users[1]["username"])
        cls.run_fixtures("create")
        cls.addClassCleanup(cls.run_fixtures, "delete")
        cls.downloads = {}
        for kind, directory, extension in (
            ("resources", "uploads", "pdf"),
            ("reports", "reportGeneration/reports", "pdf"),
            ("exports", "python/exports", "xlsx"),
        ):
            path = ROOT / directory / f"{prefix}.{extension}"
            with path.open("xb") as fixture:
                fixture.write(b"Private authentication test document")
            cls.addClassCleanup(path.unlink, missing_ok=True)
            cls.downloads[kind] = (path.name, f"{directory}/{path.name}")

    @classmethod
    def run_fixtures(cls, action, users=None):
        result = subprocess.run(
            ["php", "-r", FIXTURES_PHP],
            input=json.dumps({"action": action, "users": list(cls.users.values()) if users is None else users}),
            text=True, check=True, cwd=ROOT, capture_output=True,
        )
        return json.loads(result.stdout) if action == "read" else None

    def setUp(self):
        self.browser = Browser()

    def login(self, level=3, browser=None):
        browser = browser or self.browser
        user = self.users[level]
        return browser.request("login.php", {
            "csrf_token": browser.token(),
            "username": "  " + user["username"].upper() + "  ",
            "password": user["password"],
        })

    def assert_no_php_errors(self, body):
        assert_no_php_errors_in(self, body)

    def test_anonymous_pages_and_mutation_handlers_require_login(self):
        for method in ("GET", "POST"):
            for path in PROTECTED_PAGES:
                with self.subTest(method=method, path=path):
                    status, headers, body = self.browser.request(path, method=method)
                    self.assertEqual(status, 303)
                    self.assertEqual(headers["Location"], "/login.php")
                    self.assertEqual(body, "")
                    self.assertIn("no-store", headers["Cache-Control"])

    def test_every_entry_point_is_listed(self):
        # Runs inside the web container over the bind-mounted tree (ROOT), so untracked
        # local .php files are scanned too; CI checks out tracked files only.
        found = sorted(
            path.relative_to(ROOT).as_posix()
            for pattern in ENTRY_POINT_GLOBS
            for path in ROOT.glob(pattern)
        )
        listed = set(PROTECTED_PAGES) | set(PROTECTED_APIS) | set(KNOWN_UNGUARDED)
        self.assertEqual(
            [path for path in found if path not in listed], [],
            "PHP entry points missing from PROTECTED_PAGES, PROTECTED_APIS or KNOWN_UNGUARDED",
        )
        self.assertEqual(
            sorted(set(listed) - set(found)), [],
            "listed files that no longer exist in the tree",
        )
        for path in found:
            source = (ROOT / path).read_text(errors="ignore")
            with self.subTest(path=path):
                if path in KNOWN_UNGUARDED:
                    self.assertIsNone(GUARD_MARKER.search(source),
                                      "guarded page listed in KNOWN_UNGUARDED; move it to a protected list")
                if re.search(r"""method\s*=\s*["']post""", source, re.I):
                    self.assertTrue("auth_csrf_field(" in source, "POST form without auth_csrf_field()")

    def test_anonymous_api_calls_return_401_without_data(self):
        for path in PROTECTED_APIS:
            for method in ("GET", "POST"):
                with self.subTest(path=path, method=method):
                    status, headers, body = self.browser.request(path, method=method)
                    self.assertEqual(status, 401)
                    self.assertEqual(headers["Content-Type"], "application/json")
                    self.assertEqual(json.loads(body), {
                        "success": False, "error": "Please log in to continue."
                    })

    def test_removed_casa_pages_are_gone_and_root_redirects(self):
        """CASA cleanup: the old pages answer 404 even when signed in, and / sends you to the FISH dashboard."""
        for browser in (self.browser, None):
            if browser is None:
                browser = Browser()
                self.assertEqual(self.login(3, browser)[0], 303)
            for path in REMOVED_CASA_PAGES:
                with self.subTest(path=path, signed_in=browser is not self.browser):
                    # Apache denies the whole reportGeneration/reports folder, so a removed file there answers 403.
                    gone = (403, 404) if path.startswith("reportGeneration/reports/") else (404,)
                    self.assertIn(browser.request(path)[0], gone)
        status, headers, _ = Browser().request("index.php")
        self.assertEqual((status, headers["Location"]), (302, "dashboard.php"))
        status, headers, _ = Browser().request("")
        self.assertEqual((status, headers["Location"]), (302, "dashboard.php"))

    def test_login_cookie_and_csrf_protection(self):
        status, headers, _ = self.browser.request("login.php")
        self.assertEqual(status, 200)
        self.assertIn("HttpOnly", headers["Set-Cookie"])
        self.assertIn("SameSite=Lax", headers["Set-Cookie"])
        self.assertIn("no-store", headers["Cache-Control"])
        user = self.users[3]
        status, _, body = self.browser.request("login.php", {
            "username": user["id"], "password": user["password"],
        })
        self.assertEqual(status, 200)
        self.assertIn("Your login form has expired", body)
        self.assertEqual(self.browser.request("dashboard.php")[0], 303)

    def test_invalid_credentials_and_malformed_inputs_fail_cleanly(self):
        token = self.browser.token()
        cases = [
            {}, {"username": "", "password": ""},
            {"username": "nobody", "password": "incorrect"},
            {"username": self.users[3]["id"], "password": "incorrect"},
            {"username": "' OR 1=1 -- ", "password": "incorrect"},
            {"username[]": "array", "password": "incorrect"},
            {"username": self.users[3]["id"], "password[]": "array"},
        ]
        for values in cases:
            with self.subTest(fields=list(values)):
                status, _, body = self.browser.request("login.php", {
                    **values, "csrf_token": token,
                })
                self.assertEqual(status, 200)
                self.assertIn("Unable to log in with that username and password.", body)
                self.assert_no_php_errors(body)
                self.assertEqual(self.browser.request("dashboard.php")[0], 303)

    def test_access_level_derives_from_role(self):
        # Fixtures only set accessLevel; migration 001's trigger derives role and status from it:
        # 2/3 mean manager/admin, 0 or less means an inactive account, anything else is staff.
        for level, expected in ((4, ("staff", "active", 1)), (None, ("staff", "active", 1)),
                                (-1, ("staff", "inactive", 0)), (2, ("manager", "active", 2)),
                                (3, ("admin", "active", 3))):
            with self.subTest(level=level):
                row = self.run_fixtures("read", [self.users[level]])[0]
                self.assertEqual((row["role"], row["status"], row["accessLevel"]), expected)
        for level in (4, None):
            with self.subTest(login=level):
                browser = Browser()
                self.assertEqual(self.login(level, browser)[0], 303)
                self.assertEqual(browser.request("dashboard.php")[0], 200)
        status, _, body = self.login(-1, Browser())
        self.assertEqual(status, 200)
        self.assertIn("Unable to log in", body)

    def test_inactive_accounts_cannot_log_in_and_lose_live_sessions(self):
        user = self.users[0]   # legacy level 0: created inactive by migration 001's trigger
        row = self.run_fixtures("read", [user])[0]
        self.assertEqual((row["status"], row["accessLevel"]), ("inactive", 0))
        status, _, body = self.login(0)
        self.assertEqual(status, 200)
        self.assertIn("Unable to log in", body)

        self.run_fixtures("status", [{"id": user["id"], "status": "active"}])
        self.addCleanup(self.run_fixtures, "status", [{"id": user["id"], "status": "inactive"}])
        self.assertEqual(self.run_fixtures("read", [user])[0]["accessLevel"], 1)
        self.assertEqual(self.login(0)[0], 303)
        status, _, body = self.browser.request("dashboard.php")
        self.assertEqual(status, 200)
        self.assertIn(html.escape(user["name"], quote=True), body)
        self.assert_no_php_errors(body)

        # Deactivation takes effect on the next request, not only at the next login.
        self.run_fixtures("status", [{"id": user["id"], "status": "inactive"}])
        status, headers, _ = self.browser.request("dashboard.php")
        self.assertEqual((status, headers["Location"]), (303, "/login.php"))
        status, _, body = self.login(0)
        self.assertEqual(status, 200)
        self.assertIn("Unable to log in", body)

    def test_posts_without_form_token_are_rejected(self):
        self.assertEqual(self.login()[0], 303)
        for path in ("addCampaign.php", "addDonation.php", "addDonor.php", "addExpense.php", "itemValues.php",
                     "exportData.php"):
            with self.subTest(path=path):
                status, _, body = self.browser.request(path, {"id": "1", "export": "donor"})
                self.assertEqual(status, 403)
                self.assertIn("form has expired", body)
    def test_unusual_usernames_can_log_in(self):
        """Usernames with HTML-special characters and long multi-byte names log in, reach the dashboard and log out.

        These used to be created through the CASA self-registration page; accounts now come from Manage Users,
        so the fixture stores them the way registration did (stored_username) and only the login is exercised."""
        prefix = "auth_unusual_" + secrets.token_hex(8)
        cases = [(prefix + suffix, " " + (prefix + suffix).upper() + " ")
                 for suffix in ("plain", "amp&test", "quote'\"<test>\\", "literal&amp;test")]
        cases += [(name, name) for name in (prefix + "界" * (256 - len(prefix)), prefix + "界" * (251 - len(prefix)) + "&")]
        for username, typed in cases:
            with self.subTest(stored_characters=len(stored_username(username))):
                account = {"id": stored_username(username), "name": "Temporary Unusual", "level": 1,
                           "password": "Unusual9!" + secrets.token_hex(10)}
                self.run_fixtures("create", [account])
                self.addCleanup(self.run_fixtures, "delete", [account])
                user = Browser()
                status, _, body = user.request("login.php", {
                    "csrf_token": user.token(), "username": typed, "password": account["password"],
                })
                self.assertEqual(status, 303, body[:300])
                status, _, body = user.request("dashboard.php")
                self.assertEqual(status, 200)
                self.assertIn("Temporary Unusual", body)
                self.assert_no_php_errors(body)
                self.assertEqual(user.request("logout.php", {"csrf_token": user.token("logout.php")})[0], 303)
                self.assertEqual(user.request("dashboard.php")[0], 303)

    def test_standard_user_keeps_role_and_literal_credentials(self):
        status, headers, _ = self.login(1)
        self.assertEqual(status, 303)
        self.assertEqual(headers["Location"], "dashboard.php")
        status, _, body = self.browser.request("dashboard.php")
        self.assertEqual(status, 200)
        self.assertIn(self.users[1]["name"], body)
        self.assertNotIn("Add Users", body)
        self.assert_no_php_errors(body)
        # No token on this POST: it shows refusal, not which check refused.
        self.assertEqual(self.browser.request("addUser.php", method="POST")[0], 403)

    def test_manager_is_not_promoted_to_super_admin(self):
        self.assertEqual(self.login(2)[0], 303)
        status, _, dashboard = self.browser.request("dashboard.php")
        self.assertEqual(status, 200)
        self.assert_no_php_errors(dashboard)
        for removed in REMOVED_NAV + REMOVED_CASA_PAGES:
            self.assertNotIn(removed, dashboard)
        self.assertEqual(self.run_fixtures("read", [self.users[2]])[0]["accessLevel"], 2)

    def test_super_admin_can_open_protected_pages(self):
        self.assertEqual(self.login()[0], 303)
        status, _, dashboard = self.browser.request("dashboard.php")
        self.assertEqual(status, 200)
        for removed in REMOVED_NAV + REMOVED_CASA_PAGES:
            self.assertNotIn(removed, dashboard)
        for path in ("manageUsers.php", "addUser.php", "treasurer.php", "itemValues.php", "dataImports.php"):
            with self.subTest(path=path):
                status, _, body = self.browser.request(path)
                self.assertEqual(status, 200)
                self.assert_no_php_errors(body)

    def test_login_rotates_session_and_does_not_accept_old_cookie(self):
        self.browser.token()
        old_cookie = self.browser.cookie_header()
        self.assertEqual(self.login()[0], 303)
        self.assertNotEqual(self.browser.cookie_header(), old_cookie)
        replay = Browser()
        self.assertEqual(replay.request("dashboard.php", headers={"Cookie": old_cookie})[0], 303)
        self.assertEqual(self.browser.request("login.php")[0], 302)

    def test_sessions_from_legacy_login_must_reauthenticate(self):
        result = subprocess.run(["php", "-r", """
            require 'include/auth.php';
            $_SESSION = ['logged_in' => true, '_id' => 'ordinary-user', 'access_level' => 3];
            echo auth_is_logged_in() ? 'authenticated' : 'unauthenticated';
        """], check=True, capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(result.stdout, "unauthenticated")

    def test_documents_require_authentication_including_direct_file_urls(self):
        for kind, (name, direct_path) in self.downloads.items():
            with self.subTest(kind=kind):
                download = "download.php?" + urllib.parse.urlencode({"type": kind, "file": name})
                self.assertEqual(self.browser.request(download)[0], 303)
                self.assertEqual(self.browser.request(direct_path)[0], 403)
        self.assertEqual(self.login()[0], 303)
        for kind, (name, direct_path) in self.downloads.items():
            with self.subTest(kind=kind):
                download = "download.php?" + urllib.parse.urlencode({"type": kind, "file": name})
                status, headers, body = self.browser.request(download)
                self.assertEqual(status, 200)
                self.assertEqual(body, "Private authentication test document")
                self.assertIn("no-store", headers["Cache-Control"])
                self.assertEqual(self.browser.request(direct_path)[0], 403)
        token = self.browser.token("logout.php")
        self.browser.request("logout.php", {"csrf_token": token})
        self.assertEqual(self.browser.request(download)[0], 303)

    def test_document_permissions_and_path_traversal(self):
        self.assertEqual(self.login(1)[0], 303)
        for kind, (name, _) in self.downloads.items():
            with self.subTest(kind=kind):
                download = "download.php?" + urllib.parse.urlencode({"type": kind, "file": name})
                self.assertEqual(self.browser.request(download)[0], 200 if kind == "resources" else 403)
        for name in ("../.env", "../sql/casadb.sql", "..\\.env", "bad\x00.pdf", "missing.pdf"):
            download = "download.php?" + urllib.parse.urlencode({"type": "resources", "file": name})
            self.assertEqual(self.browser.request(download)[0], 404)
        self.assertEqual(self.browser.request("download.php?type=resources&file[]=test")[0], 404)

    def test_logout_requires_token_then_invalidates_session(self):
        self.assertEqual(self.login()[0], 303)
        old_cookie = self.browser.cookie_header()
        token = self.browser.token("logout.php")
        # GET only displays confirmation, and a forged POST cannot log the user out.
        self.assertEqual(self.browser.request("dashboard.php")[0], 200)
        self.assertEqual(self.browser.request("logout.php", {"csrf_token": "wrong"})[0], 403)
        self.assertEqual(self.browser.request("dashboard.php")[0], 200)
        status, headers, _ = self.browser.request("logout.php", {"csrf_token": token})
        self.assertEqual(status, 303)
        self.assertEqual(headers["Location"], "login.php?loggedOut=1")
        self.assertIn("Max-Age=0", headers["Set-Cookie"])
        self.assertEqual(self.browser.cookie_header(), "")
        self.assertEqual(self.browser.request("dashboard.php")[0], 303)
        self.assertIn("You have been logged out.", self.browser.request(headers["Location"])[2])
        replay = Browser()
        for path in ("dashboard.php", "exportData.php"):
            self.assertEqual(replay.request(path, headers={"Cookie": old_cookie})[0], 303)
        self.assertEqual(replay.request("donorLookup.php", headers={"Cookie": old_cookie})[0], 401)


if __name__ == "__main__":
    unittest.main(verbosity=2)
