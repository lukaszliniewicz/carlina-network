#!/usr/bin/env python3
"""Fresh-site check, run inside the WordPress container as www-data.

Installs WordPress, BuddyPress and the package on an empty database, then uses the
site over HTTP as a visitor, a member and an administrator: the routes in ROUTES,
and one record of each kind the plugin writes, read back. Prints one JSON report on
stdout; progress goes to stderr. tests/fresh-site/run.py starts it, and it can be
started by hand inside the container:

    docker exec -u www-data -e IARF_FRESH_ADMIN_PASSWORD=... <container> \\
        python3 /opt/iarf-fresh/driver.py
"""

from __future__ import annotations

import http.cookiejar
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import time
import traceback
import urllib.error
import urllib.parse
import urllib.request
import zipfile
from collections.abc import Callable
from datetime import UTC, datetime, timedelta
from pathlib import Path
from typing import Any

BASE = "http://localhost"
WP_PATH = "/var/www/html"
OPT = Path("/opt/iarf-fresh")
PACKAGE = OPT / "iarf-network.zip"
EXPECTED = OPT / "expected-tables.json"
BUDDYPRESS = OPT / "src" / "buddypress.zip"
MU_PLUGIN = OPT / "iarf-fresh-site-mu.php"
PROBE = OPT / "probe.php"
# messages is on because the private-message code reads BuddyPress's message tables.
COMPONENTS = ("groups", "activity", "notifications", "members", "xprofile", "messages")

# Expected status per role. A refusal is 401/403, or 404 where the route must not
# reveal that a record exists. Anything else (500 included) is a failure.
PUBLIC = {"visitor": {200}, "member": {200}, "admin": {200}}
# Member data: the network answers a signed-out visitor 401 (security-core.php, the
# rest_pre_dispatch gate), whatever the route's own permission callback says.
MEMBERS = {"visitor": {401, 403}, "member": {200}, "admin": {200}}
PAGE = PUBLIC
SELF = {"visitor": {401, 403}, "member": {200}, "admin": {200}}
ADMIN_ONLY = {"visitor": {401, 403}, "member": {403}, "admin": {200}}
GROUP_ONLY = {"visitor": {401, 403, 404}, "member": {200}, "admin": {200}}
# A signed-out reviewer who follows a link to a draft is asked to sign in.
DRAFT = {"visitor": {401, 403, 404}, "member": {403, 404}, "admin": {200}}
# A private event is hidden from the view context: an editor sees it there, and a member
# or a visitor gets 404 (IARF_Cal_Database::user_can_view_event).
PRIVATE_EVENT = {"visitor": {404}, "member": {404}, "admin": {200}}
PRIVATE_THREAD = {"visitor": {401, 403, 404}, "member": {200}, "admin": {200}}

ROUTES: list[tuple[str, dict[str, set[int]]]] = [
    ("/", PAGE),
    ("/network/", PAGE),
    ("/wp-json/iarf/v1/activity/topics", MEMBERS),
    ("/wp-json/iarf/v1/activity/pinned?context=site", MEMBERS),
    ("/wp-json/iarf/v1/search?q=fresh", PUBLIC),
    ("/wp-json/iarf/v1/groups/{group}/topics", GROUP_ONLY),
    ("/wp-json/iarf/v1/groups/{group}/contacts", GROUP_ONLY),
    ("/wp-json/iarf/v1/groups/{group}/contacts/{contact}", GROUP_ONLY),
    ("/wp-json/iarf/v1/messages/all", SELF),
    ("/wp-json/iarf/v1/messages/unread-count", SELF),
    ("/wp-json/iarf/v1/messages/thread/{thread}", PRIVATE_THREAD),
    ("/wp-json/iarf/v1/me", SELF),
    ("/wp-json/iarf/v1/notifications/unread-count", SELF),
    ("/wp-json/iarf/v1/members/me/personal-meetings", SELF),
    ("/wp-json/iarf/v1/members/me/calendar/personal-events", SELF),
    ("/wp-json/iarf/v1/admin/email/status", ADMIN_ONLY),
    ("/wp-json/iarf/v1/admin/contacts/settings", ADMIN_ONLY),
    ("/wp-json/iarf/v1/admin/stats/overview", ADMIN_ONLY),
    ("/wp-json/iarf/v1/admin/redirects", ADMIN_ONLY),
    ("/wp-json/iarf/v1/reports", ADMIN_ONLY),
    ("/wp-json/iarf/v1/reports?state=closed", ADMIN_ONLY),
    ("/wp-json/iarf/v1/reports/count", ADMIN_ONLY),
    ("/wp-json/iarf-cal/v1/categories", PUBLIC),
    ("/wp-json/iarf-cal/v1/events", PUBLIC),
    ("/wp-json/iarf-cal/v1/events/{event}", PUBLIC),
    ("/wp-json/iarf-cal/v1/events/{private_event}", PRIVATE_EVENT),
    ("/wp-json/iarf-cal/v1/organisers", PUBLIC),
    ("/wp-json/iarf-cal/v1/settings", ADMIN_ONLY),
    ("/wp-json/iarf-lms/v1/courses", PUBLIC),
    ("/wp-json/iarf-lms/v1/courses/{course}", DRAFT),
    ("/wp-json/iarf-lms/v1/admin/instructors", ADMIN_ONLY),
]

# The front page and the React app (rewrite ^network/), loaded once as a visitor.
PAGES: list[tuple[str, dict[str, set[int]]]] = [
    ("/", {"visitor": {200}}),
    ("/network/", {"visitor": {200}}),
]


class Fatal(Exception):
    """A setup step failed, so nothing after it can run."""


def log(message: str) -> None:
    print(message, file=sys.stderr, flush=True)


def wp(*args: str, timeout: int = 900) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        ["wp", f"--path={WP_PATH}", *args],
        capture_output=True,
        text=True,
        timeout=timeout,
        check=False,
    )


def wp_ok(label: str, *args: str, timeout: int = 900) -> str:
    result = wp(*args, timeout=timeout)
    if result.returncode:
        tail = (result.stderr or result.stdout).strip()[-800:]
        raise Fatal(f"{label} failed: {tail}")
    return result.stdout.strip()


def wait_until(check: Callable[[], bool], seconds: int) -> bool:
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        if check():
            return True
        time.sleep(2)
    return False


def last_line(text: str) -> str:
    lines = [line for line in text.splitlines() if line.strip()]
    return lines[-1] if lines else ""


class Session:
    """A browser-like client: cookies from wp-login.php, and the REST nonce for them."""

    def __init__(self, name: str) -> None:
        self.name = name
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.jar)
        )
        self.nonce = ""

    def send(
        self, method: str, url: str, body: Any = None, form: bool = False
    ) -> tuple[int, str]:
        headers = {"Accept": "application/json, text/html;q=0.9"}
        data = None
        if body is not None:
            if form:
                data = urllib.parse.urlencode(body).encode()
                headers["Content-Type"] = "application/x-www-form-urlencoded"
            else:
                data = json.dumps(body).encode()
                headers["Content-Type"] = "application/json"
        if self.nonce:
            headers["X-WP-Nonce"] = self.nonce
        # The URL is always BASE, which is localhost inside this container.
        request = urllib.request.Request(  # noqa: S310
            url, data=data, method=method, headers=headers
        )
        try:
            with self.opener.open(request, timeout=120) as response:
                return response.status, response.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode("utf-8", "replace")

    def login(self, user: str, password: str) -> None:
        self.send("GET", BASE + "/wp-login.php")  # sets the test cookie
        self.send(
            "POST",
            BASE + "/wp-login.php",
            {
                "log": user,
                "pwd": password,
                "wp-submit": "Log In",
                "redirect_to": BASE + "/wp-admin/",
                "testcookie": "1",
            },
            form=True,
        )
        if not any(
            cookie.name.startswith("wordpress_logged_in_") for cookie in self.jar
        ):
            raise Fatal(f"{self.name} could not log in")
        status, nonce = self.send(
            "GET", BASE + "/wp-admin/admin-ajax.php?action=rest-nonce"
        )
        if status != 200 or not re.fullmatch(r"[0-9a-f]{10}", nonce.strip()):
            raise Fatal(f"{self.name} got no REST nonce (HTTP {status})")
        self.nonce = nonce.strip()


# WP-CLI refuses to run before the site is installed, and the image has no mysqlcheck,
# so the database is asked through PHP's own mysqli with the container's settings.
DB_PROBE = (
    "mysqli_report(MYSQLI_REPORT_OFF);"
    " $db = @new mysqli(getenv('WORDPRESS_DB_HOST'), getenv('WORDPRESS_DB_USER'),"
    " getenv('WORDPRESS_DB_PASSWORD'), getenv('WORDPRESS_DB_NAME'));"
    " exit($db->connect_errno ? 1 : 0);"
)


def database_ready() -> bool:
    probe = subprocess.run(
        ["php", "-r", DB_PROBE], capture_output=True, text=True, timeout=60, check=False
    )
    return probe.returncode == 0


def install_package() -> None:
    """Unpack the ZIP into wp-content/plugins/iarf-network and activate it.

    WP-CLI gives a flat ZIP a suffixed folder name, and production runs from the plain
    iarf-network folder, so the archive is unpacked directly.
    """
    plugins = Path(WP_PATH) / "wp-content" / "plugins"
    with zipfile.ZipFile(PACKAGE) as archive:
        names = archive.namelist()
        if "iarf-network.php" in names:
            archive.extractall(plugins / "iarf-network")
        elif all(name.startswith("iarf-network/") for name in names):
            archive.extractall(plugins)
        else:
            raise Fatal("the package has an unexpected layout")
    wp_ok("package activation", "plugin", "activate", "iarf-network")


def enable_contacts(group_id: int) -> None:
    """Turn group contacts on for the site and for the test group."""
    wp_ok("contacts switch", "option", "update", "iarf_group_contacts_available", "1")
    wp_ok(
        "contacts for the group",
        "eval",
        f"groups_update_groupmeta( {group_id}, 'iarf_contacts_enabled', '1' );",
    )
    # Why contacts may still stay closed: the schema version and any missing pieces.
    state = wp(
        "eval",
        "echo wp_json_encode( array( 'version' => get_option( "
        "'iarf_group_contacts_db_version' ), 'missing' => "
        "IARF_Group_Contacts_Schema::missing(), 'current' => "
        "IARF_Group_Contacts_Schema::is_current() ) );",
    )
    log("contacts schema: " + (state.stdout + state.stderr).strip()[-600:])


def setup(admin_password: str, member_password: str) -> tuple[dict[str, Any], int]:
    """Install the site and package. Returns the probe report and member ID."""
    if not wait_until(lambda: (Path(WP_PATH) / "wp-load.php").exists(), 180):
        raise Fatal("WordPress files did not appear in the container")
    if not wait_until(database_ready, 180):
        raise Fatal("the database did not accept connections")
    wp_ok(
        "core install",
        "core",
        "install",
        f"--url={BASE}",
        "--title=Fresh site check",
        "--admin_user=fresh-admin",
        f"--admin_password={admin_password}",
        "--admin_email=fresh-admin@example.test",
        "--skip-email",
    )
    wp_ok("permalinks", "rewrite", "structure", "/%postname%/", "--hard")
    wp_ok("BuddyPress", "plugin", "install", str(BUDDYPRESS), "--activate")
    # BuddyPress installs its schema and default components on its first admin request.
    # Run that now, as a site does on its first visit; otherwise the first admin request
    # (the REST nonce below) puts the default components back over the ones chosen next.
    wp_ok("BuddyPress first run", "eval", "bp_version_updater();")
    for component in COMPONENTS:
        result = wp("bp", "component", "activate", component)
        text = (result.stdout + result.stderr).strip()
        # BuddyPress 14 keeps members on, and WP-CLI reports that as an error.
        if result.returncode and "already active" not in text:
            raise Fatal(f"BuddyPress component {component} failed: {text[-800:]}")
    log(
        "active BuddyPress options: "
        + wp("option", "get", "bp-active-components", "--format=json").stdout.strip()
    )
    install_package()
    mu_dir = Path(WP_PATH) / "wp-content" / "mu-plugins"
    mu_dir.mkdir(exist_ok=True)
    shutil.copy(MU_PLUGIN, mu_dir / "iarf-fresh-site.php")
    member_id = int(
        wp_ok(
            "member account",
            "user",
            "create",
            "fresh-member",
            "fresh-member@example.test",
            "--role=subscriber",
            f"--user_pass={member_password}",
            "--porcelain",
        )
    )
    wp_ok(
        "member approval",
        "user",
        "meta",
        "update",
        str(member_id),
        "iarf_approval_status",
        "approved",
    )
    probe = json.loads(
        last_line(wp_ok("probe", "eval-file", str(PROBE), str(member_id)))
    )
    return probe, member_id


def first_id(data: object, names: tuple[str, ...]) -> int | None:
    """The first positive ID under one of the names, searched through nested objects."""
    if isinstance(data, dict):
        for name in names:
            value = data.get(name)
            if isinstance(value, str) and value.isdigit():
                value = int(value)
            if isinstance(value, int) and not isinstance(value, bool) and value > 0:
                return value
        for value in data.values():
            found = first_id(value, names)
            if found:
                return found
    elif isinstance(data, list):
        for value in data:
            found = first_id(value, names)
            if found:
                return found
    return None


def idempotency_key() -> str:
    return secrets.token_hex(16)


def expand(path: str, ids: dict[str, int | None]) -> str | None:
    """Fill in the record IDs a route needs; None when one of them was never written."""
    for key in re.findall(r"\{(\w+)\}", path):
        if not ids.get(key):
            return None
        path = path.replace("{" + key + "}", str(ids[key]))
    return path


def check_routes(
    sessions: dict[str, Session], ids: dict[str, int | None]
) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    for template, expectations in [*ROUTES, *PAGES]:
        path = expand(template, ids)
        if path is None:
            rows.append(
                {"path": template, "skipped": "a record it reads was not written"}
            )
            continue
        for role, expected in expectations.items():
            status, body = sessions[role].send("GET", BASE + path)
            row = {
                "path": template,
                "url": path,
                "role": role,
                "status": status,
                "expected": sorted(expected),
            }
            row["ok"] = status in expected
            if not row["ok"]:
                row["body"] = body[:300]
            rows.append(row)
    return rows


def write(
    report: dict[str, Any],
    label: str,
    session: Session,
    method: str,
    path: str,
    body: Any,
    ok_codes: tuple[int, ...] = (200, 201),
) -> tuple[bool, Any]:
    status, text = session.send(method, BASE + path, body)
    try:
        data: Any = json.loads(text)
    except ValueError:
        data = None
    ok = status in ok_codes and data is not None
    row: dict[str, Any] = {"record": label, "status": status, "ok": ok}
    if not ok:
        row["body"] = text[:400]
    report["writes"].append(row)
    return ok, data


def read(
    report: dict[str, Any], label: str, session: Session, path: str, needle: str
) -> bool:
    status, text = session.send("GET", BASE + path)
    ok = status == 200 and needle in text
    row = {"record": label, "status": status, "found": needle in text, "ok": ok}
    if not ok:
        row["body"] = text[:300]
    report["reads"].append(row)
    return ok


def first_setup(report: dict[str, Any], admin: Session, first: str) -> None:
    """Every step answers, the sender is kept, and the last one says it is ready."""
    for step, words in (
        ("needs", "Everything it needs is there"),
        ("name", "What is it called?"),
        ("extras", "What you can add"),
    ):
        read(report, f"first set-up: {step}", admin, f"{first}&step={step}", words)
    status, text = admin.send("GET", f"{BASE}{first}&step=people")
    nonce = re.search(r'name="_wpnonce" value="([0-9a-f]{10})"', text)
    sent = {
        "action": "iarf_network_first_setup",
        "step": "people",
        "_wpnonce": nonce[1] if nonce else "",
        "from_name": "Riverside Circle",
        "from_address": "hello@riverside.example",
    }
    status, text = admin.send(
        "POST", BASE + "/wp-admin/admin-post.php", sent, form=True
    )
    kept = status == 200 and "What you can add" in text
    row: dict[str, Any] = {"record": "sender form", "status": status, "ok": kept}
    if not kept:
        row["body"] = text[:300]
    report["writes"].append(row)
    people = f"{first}&step=people"
    read(report, "the sender", admin, people, "hello@riverside.example")
    read(report, "first set-up: done", admin, f"{first}&step=done", " is ready")


def setup_page(report: dict[str, Any], admin: Session) -> None:
    """The offer on the dashboard, its steps, and the page under Settings."""
    first = "/wp-admin/admin.php?page=iarf-network-first-setup"
    page = "/wp-admin/options-general.php?page=iarf-network-setup"
    read(
        report,
        "setup offered",
        admin,
        "/wp-admin/index.php",
        "iarf_network_setup_later",
    )
    read(report, "setup page", admin, page, "Everything the app needs is in place.")
    status, text = admin.send("GET", BASE + page)
    form = text.partition('value="iarf_network_setup_identity"')[2]
    nonce = re.search(r'name="_wpnonce" value="([0-9a-f]{10})"', form)
    sent = {
        "action": "iarf_network_setup_identity",
        "_wpnonce": nonce[1] if nonce else "",
        "name": "Riverside Circle",
        "short_name": "Riverside",
        "theme_color": "#0a7c86",
    }
    status, text = admin.send(
        "POST", BASE + "/wp-admin/admin-post.php", sent, form=True
    )
    saved = status == 200 and "The name and the colour are saved." in text
    row: dict[str, Any] = {"record": "setup form", "status": status, "ok": saved}
    if not saved:
        row["body"] = text[:300]
    report["writes"].append(row)
    read(report, "the name in the app", admin, "/manifest.webmanifest", "Riverside")
    first_setup(report, admin, first)
    status, text = admin.send("GET", BASE + "/wp-admin/index.php")
    gone = status == 200 and "iarf_network_setup_later" not in text
    report["reads"].append(
        {"record": "setup offer ends", "status": status, "found": gone, "ok": gone}
    )


def event_state(event_id: int, viewer: int) -> str:
    """The stored event, and the plugin's edit-context view rule for the viewer."""
    code = (
        f"$row = IARF_Cal_Database::get_event({event_id});"
        " echo wp_json_encode( array("
        " 'status' => $row ? $row->status : null,"
        " 'created_by' => $row ? $row->created_by : null,"
        " 'edit_rule' => IARF_Cal_Database::user_can_view_event("
        f" $row, {viewer}, 'edit' ),"
        f" 'approved' => iarf_user_is_approved( {viewer} ) ) );"
    )
    return wp("eval", code).stdout.strip()


def records(
    report: dict[str, Any],
    sessions: dict[str, Session],
    member_id: int,
    group_id: int,
) -> dict[str, int | None]:
    """Write one of each record the plugin offers, then read each back."""
    token = secrets.token_hex(4)
    day = datetime.now(UTC).date()
    ids: dict[str, int | None] = {"group": group_id}
    member, admin = sessions["member"], sessions["admin"]

    ok, data = write(
        report,
        "post in the group",
        member,
        "POST",
        "/wp-json/iarf/v1/activity",
        {
            "component": "groups",
            "item_id": group_id,
            "group_id": group_id,
            "type": "activity_update",
            "content": f"Fresh site post {token}",
            "idempotency_key": idempotency_key(),
        },
    )
    if ok:
        ids["post"] = first_id(data, ("id", "activity_id"))
        read(
            report,
            "post in the group",
            member,
            f"/wp-json/buddypress/v1/activity/{ids['post']}",
            f"Fresh site post {token}",
        )

    # One activity write per user in 10 seconds (trait-activity-write-operations.php,
    # the rate-limit transient). The topic follows the post by the same user.
    time.sleep(11)
    ok, data = write(
        report,
        "topic in the group",
        member,
        "POST",
        "/wp-json/iarf/v1/activity",
        {
            "component": "groups",
            "item_id": group_id,
            "group_id": group_id,
            "type": "activity_update",
            "title": f"Fresh site topic {token}",
            "content": f"Fresh site topic opening {token}",
            "idempotency_key": idempotency_key(),
        },
    )
    if ok:
        read(
            report,
            "topic in the group",
            member,
            f"/wp-json/iarf/v1/groups/{group_id}/topics",
            f"Fresh site topic {token}",
        )

    # An event needs a category and an organiser type, so the check creates both first
    # through the plugin's admin routes. The type slug is sanitize_title(name).
    ok, data = write(
        report,
        "calendar category",
        admin,
        "POST",
        "/wp-json/iarf-cal/v1/categories",
        {"category_name": f"Fresh site {token}"},
    )
    category_id = first_id(data, ("id",)) if ok else None
    write(
        report,
        "calendar organiser type",
        admin,
        "POST",
        "/wp-json/iarf-cal/v1/organiser-types",
        {"name": f"Fresh site {token}"},
    )
    start = f"{day.isoformat()} 10:00:00"
    end = f"{day.isoformat()} 11:00:00"
    event_fields: dict[str, Any] = {
        "description": f"Fresh site description {token}",
        "start_date": start,
        "end_date": end,
        "event_timezone": "UTC",
        "category_id": category_id,
        "organiser_type": f"fresh-site-{token}",
        "location_type": "online",
        "online_link": "https://example.test/fresh-site",
    }
    yesterday = (day - timedelta(days=1)).isoformat()
    tomorrow = (day + timedelta(days=1)).isoformat()

    ok, data = write(
        report,
        "calendar event",
        admin,
        "POST",
        "/wp-json/iarf-cal/v1/events",
        {
            "title": f"Fresh site event {token}",
            "status": "approved",
            "idempotency_key": idempotency_key(),
            **event_fields,
        },
    )
    ids["event"] = first_id(data, ("id", "event_id")) if ok else None
    if ids["event"]:
        read(
            report,
            "calendar event",
            admin,
            f"/wp-json/iarf-cal/v1/events/{ids['event']}",
            f"Fresh site event {token}",
        )
        read(
            report,
            "calendar event in the list",
            sessions["visitor"],
            f"/wp-json/iarf-cal/v1/events?start_date_after={yesterday}"
            f"&start_date_before={tomorrow}&per_page=100",
            f"Fresh site event {token}",
        )

    # A member's private event is stored as pending (the plugin's member rule), so the
    # administrator creates it and keeps the status.
    ok, data = write(
        report,
        "private event",
        admin,
        "POST",
        "/wp-json/iarf-cal/v1/events",
        {
            "title": f"Fresh site private event {token}",
            "status": "private",
            "idempotency_key": idempotency_key(),
            **event_fields,
        },
    )
    ids["private_event"] = first_id(data, ("id", "event_id")) if ok else None
    if ids["private_event"]:
        admin_id = int(report["probe"]["admin_id"])
        log("private event state: " + event_state(ids["private_event"], admin_id))
        read(
            report,
            "private event",
            admin,
            f"/wp-json/iarf-cal/v1/events/{ids['private_event']}?context=edit",
            f"Fresh site private event {token}",
        )

    # Group contacts are written by a group administrator; the plugin refuses a member
    # (contacts_forbidden, 403), so the check does the same as a group manager would.
    ok, data = write(
        report,
        "contact in the group",
        admin,
        "POST",
        f"/wp-json/iarf/v1/groups/{group_id}/contacts",
        {
            "display_name": f"Fresh contact {token}",
            "idempotency_key": idempotency_key(),
        },
    )
    ids["contact"] = first_id(data, ("id", "contact_id")) if ok else None
    if ids["contact"]:
        read(
            report,
            "contact in the group",
            admin,
            f"/wp-json/iarf/v1/groups/{group_id}/contacts/{ids['contact']}",
            f"Fresh contact {token}",
        )

    ok, data = write(
        report,
        "draft course",
        admin,
        "POST",
        "/wp-json/iarf-lms/v1/courses",
        {
            "title": f"Fresh site course {token}",
            "status": "draft",
            "access_mode": "enrollment",
            "image_position": {"x": 50, "y": 50},
            "catalogue_image_position": {"x": 50, "y": 50},
        },
    )
    ids["course"] = first_id(data, ("id", "course_id")) if ok else None
    if ids["course"]:
        read(
            report,
            "draft course",
            admin,
            f"/wp-json/iarf-lms/v1/courses/{ids['course']}",
            f"Fresh site course {token}",
        )

    ok, data = write(
        report,
        "message",
        admin,
        "POST",
        "/wp-json/iarf/v1/messages",
        {
            "recipients": [member_id],
            "message": f"Fresh site message {token}",
            "idempotency_key": idempotency_key(),
        },
    )
    ids["thread"] = first_id(data, ("thread_id", "id")) if ok else None
    if ids["thread"]:
        read(
            report,
            "message",
            member,
            f"/wp-json/iarf/v1/messages/thread/{ids['thread']}",
            f"Fresh site message {token}",
        )

    # The list of reports sorts and pages in SQL, and MariaDB refuses what MySQL reads.
    if ids.get("post"):
        ok, _ = write(
            report,
            "report about the post",
            admin,
            "POST",
            "/wp-json/iarf/v1/reports",
            {
                "kind": "activity",
                "id": ids["post"],
                "reason": "danger",
                "note": f"Fresh site report {token}",
            },
        )
        if ok:
            read(
                report,
                "report about the post",
                admin,
                "/wp-json/iarf/v1/reports",
                f"Fresh site report {token}",
            )
            _, listed = admin.send("GET", BASE + "/wp-json/iarf/v1/reports")
            case_id = first_id(json.loads(listed), ("id",))
            write(
                report,
                "decision about the report",
                admin,
                "POST",
                f"/wp-json/iarf/v1/reports/{case_id}/decision",
                {"decision": "dismiss", "latest": case_id},
            )
            read(
                report,
                "closed report",
                admin,
                "/wp-json/iarf/v1/reports?state=closed",
                f"Fresh site report {token}",
            )
    return ids


def main() -> int:
    report: dict[str, Any] = {
        "steps": [],
        "writes": [],
        "reads": [],
        "routes": [],
        "fatal": "",
    }
    admin_password = os.environ.get("IARF_FRESH_ADMIN_PASSWORD", "")
    if not admin_password:
        report["fatal"] = "IARF_FRESH_ADMIN_PASSWORD is not set"
        print(json.dumps(report))
        return 1
    member_password = secrets.token_urlsafe(18)
    try:
        log("setting up WordPress, BuddyPress and the package")
        probe, member_id = setup(admin_password, member_password)
        report["probe"] = probe
        enable_contacts(int(probe["group_id"] or 0))
        sessions = {
            "visitor": Session("visitor"),
            "member": Session("member"),
            "admin": Session("admin"),
        }
        sessions["member"].login("fresh-member", member_password)
        sessions["admin"].login("fresh-admin", admin_password)
        log("opening the setup page")
        setup_page(report, sessions["admin"])
        log("checking routes and writing records")
        ids = records(report, sessions, member_id, int(probe["group_id"] or 0))
        report["ids"] = {key: value for key, value in ids.items() if value}
        report["routes"] = check_routes(sessions, ids)
    except Fatal as exc:
        report["fatal"] = str(exc)
    except subprocess.TimeoutExpired as exc:
        report["fatal"] = f"timed out: {exc.cmd[:3]}"
    except Exception as exc:  # any other failure still leaves a report behind
        log(traceback.format_exc())
        report["fatal"] = f"{type(exc).__name__}: {exc}"
    print(json.dumps(report))
    return 1 if report["fatal"] else 0


if __name__ == "__main__":
    sys.exit(main())
