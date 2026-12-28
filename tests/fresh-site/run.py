#!/usr/bin/env python3
"""Install the finished package on an empty WordPress with a database, and check it.

For each database (MariaDB 11.8, then MySQL 8.4) the runner starts a database and a
WordPress 7.2 / PHP 8.5 container on a private network with no route outside and no
published port. Inside the WordPress container driver.py installs WordPress, BuddyPress
and the package, checks every table the package's CREATE TABLE statements name, calls
the routes in driver.py as a visitor, a member and an administrator, writes one record
of each kind and reads it back. The runner then reads the plugin's own PHP and database
errors from the WordPress debug log. Everything it created is removed at the end and
at every failure, and the run stops if any iarf-fresh-* resource is already present.

    python3 tests/fresh-site/run.py --package <iarf-network.zip> [--database mysql]

The local quality script runs it as `--job fresh-site --package <zip>`.
"""

from __future__ import annotations

import argparse
import json
import re
import secrets
import subprocess
import tempfile
import zipfile
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

from tables import expected_tables  # pyright: ignore[reportImplicitRelativeImport]

HERE = Path(__file__).resolve().parent
CONTAINER_DIR = HERE / "container"
PREFIX = "iarf-fresh-"
WORDPRESS_IMAGE = (
    "wordpress:7.2-php8.5-apache"
    "@sha256:3c32072a5633d6bb7ecaa3ed81f55c340c591523ea72622e53a1c8ab9b4f0f07"
)
WORDPRESS_TAG = "iarf-fresh-wp:7.2-php8.5-bp14.5.8"
WP_CLI = "2.12.0"
BUDDYPRESS = "14.5.8"


@dataclass(frozen=True)
class Database:
    label: str
    image: str
    # The image's variables: root password, database name, user and password.
    env: dict[str, str]


DATABASES = {
    "mariadb": Database(
        label="MariaDB 11.8",
        image=(
            "mariadb:11.8"
            "@sha256:f9c8e1499321d4fef75cd16828bfa6e64a108710ab50c27a27e27812f22afc24"
        ),
        env={
            "root": "MARIADB_ROOT_PASSWORD",
            "name": "MARIADB_DATABASE",
            "user": "MARIADB_USER",
            "password": "MARIADB_PASSWORD",
        },
    ),
    "mysql": Database(
        label="MySQL 8.4",
        image=(
            "mysql:8.4"
            "@sha256:2eefa37102820b382a2655dd5f0d3c237dc9e7101881cf8606f0552b134676ac"
        ),
        env={
            "root": "MYSQL_ROOT_PASSWORD",
            "name": "MYSQL_DATABASE",
            "user": "MYSQL_USER",
            "password": "MYSQL_PASSWORD",
        },
    ),
}
# The image defines WP_DEBUG from WORDPRESS_DEBUG before these lines run, so the
# debug switch is set through that variable (see run_database), not here.
WP_CONFIG_EXTRA = (
    "define( 'WP_DEBUG_LOG', true );"
    " define( 'WP_DEBUG_DISPLAY', false ); define( 'WP_HTTP_BLOCK_EXTERNAL', true );"
    " define( 'WP_MEMORY_LIMIT', '256M' ); define( 'WP_MAX_MEMORY_LIMIT', '256M' );"
)
MEMORY = "1g"
DRIVER_TIMEOUT = 1500
PLUGIN_LOG = re.compile(
    r"PHP (?:Notice|Warning|Deprecated|Fatal error|Parse error):"
    r"|WordPress database error"
    r"|IARF Network schema installer"
    r"|IARF group contacts stay closed"
)


@dataclass
class Outcome:
    database: str
    problems: list[str] = field(default_factory=list)
    lines: list[str] = field(default_factory=list)
    notes: list[str] = field(default_factory=list)

    @property
    def passed(self) -> bool:
        return not self.problems


def docker(
    *args: str, check: bool = True, timeout: int = 600
) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(
        ["docker", *args], capture_output=True, text=True, timeout=timeout, check=False
    )
    if check and result.returncode:
        detail = (result.stderr or result.stdout).strip().splitlines()[-1:] or [""]
        raise RuntimeError(f"docker {args[0]} failed: {detail[0]}")
    return result


def leftovers() -> list[str]:
    found: list[str] = []
    for kind, listing in (
        (
            "container",
            ["ps", "-a", "--filter", f"name={PREFIX}", "--format", "{{.Names}}"],
        ),
        (
            "volume",
            ["volume", "ls", "--filter", f"name={PREFIX}", "--format", "{{.Name}}"],
        ),
        (
            "network",
            ["network", "ls", "--filter", f"name={PREFIX}", "--format", "{{.Name}}"],
        ),
    ):
        for name in docker(*listing).stdout.split():
            if name.startswith(PREFIX):
                found.append(f"{kind} {name}")
    return found


def package_version(package: Path) -> str:
    with zipfile.ZipFile(package) as archive:
        for name in archive.namelist():
            # Current packages hold the plugin in a folder; older ones at the root.
            plugin_name = name.removeprefix("iarf-network/")
            if (
                plugin_name.count("/") == 0
                and plugin_name.endswith(".php")
                and plugin_name.startswith("iarf-network")
            ):
                header = archive.read(name).decode("utf-8", errors="replace")
                match = re.search(r"^\s*\*?\s*Version:\s*(\S+)", header, re.M)
                if match:
                    return match.group(1)
    raise SystemExit(
        "the package has no iarf-network.php with a Version header at its root"
    )


def check_package(package: Path) -> str:
    if not package.is_file() or package.suffix != ".zip":
        raise SystemExit(f"--package must be a plugin ZIP: {package}")
    sidecar = Path(f"{package}.sha256")
    digest = subprocess.run(
        ["sha256sum", str(package)], capture_output=True, text=True, check=True
    ).stdout.split()[0]
    if sidecar.is_file() and sidecar.read_text().split()[0] != digest:
        raise SystemExit(f"{package} does not match {sidecar.name}")
    return digest


def ensure_image(reference: str) -> None:
    if docker("image", "inspect", reference, check=False).returncode:
        print(f"pulling {reference}", flush=True)
        docker("pull", reference, timeout=1800)


def build_image() -> None:
    print(
        f"building {WORDPRESS_TAG} (pins: WP-CLI {WP_CLI}, BuddyPress {BUDDYPRESS})",
        flush=True,
    )
    docker("build", "--tag", WORDPRESS_TAG, str(CONTAINER_DIR), timeout=1800)


def write_expected(workdir: Path, package: Path) -> Path:
    names, unresolved, excluded = expected_tables(package)
    if unresolved:
        listed = "; ".join(
            f"{site.file}:{site.line} {site.expr}" for site in unresolved
        )
        raise SystemExit(
            f"table names the check cannot read (fail, not skip): {listed}"
        )
    payload = {
        "tables": [
            {"table": name, "source": where} for name, where in sorted(names.items())
        ],
        "excluded": [
            {
                "source": f"{s.file}:{s.line}",
                "expr": s.expr,
                "reason": s.reason,
                "tables": s.names,
            }
            for s in excluded
        ],
    }
    target = workdir / "expected-tables.json"
    target.write_text(json.dumps(payload, indent=1), encoding="utf-8")
    return target


def run_database(
    key: str, run_id: str, package: Path, expected: Path, workdir: Path
) -> Outcome:
    spec = DATABASES[key]
    outcome = Outcome(key)
    names = {
        "net": f"{PREFIX}{run_id}-{key}-net",
        "data": f"{PREFIX}{run_id}-{key}-data",
        "db": f"{PREFIX}{run_id}-{key}-db",
        "wp": f"{PREFIX}{run_id}-{key}-wp",
    }
    label = f"iarf-fresh-run={run_id}"
    db_password = secrets.token_urlsafe(24)
    db_root = secrets.token_urlsafe(24)
    admin_password = secrets.token_urlsafe(24)
    env = spec.env
    try:
        docker("network", "create", "--internal", "--label", label, names["net"])
        docker("volume", "create", "--label", label, names["data"])
        docker(
            "run",
            "-d",
            "--name",
            names["db"],
            "--label",
            label,
            "--network",
            names["net"],
            "--network-alias",
            "db",
            "--memory",
            MEMORY,
            "--memory-swap",
            MEMORY,
            "--volume",
            f"{names['data']}:/var/lib/mysql",
            "-e",
            f"{env['root']}={db_root}",
            "-e",
            f"{env['name']}=wordpress",
            "-e",
            f"{env['user']}=wordpress",
            "-e",
            f"{env['password']}={db_password}",
            spec.image,
            timeout=300,
        )
        docker(
            "create",
            "--name",
            names["wp"],
            "--label",
            label,
            "--network",
            names["net"],
            "--memory",
            MEMORY,
            "--memory-swap",
            MEMORY,
            "-e",
            "WORDPRESS_DB_HOST=db",
            "-e",
            "WORDPRESS_DB_NAME=wordpress",
            "-e",
            "WORDPRESS_DB_USER=wordpress",
            "-e",
            f"WORDPRESS_DB_PASSWORD={db_password}",
            "-e",
            "WORDPRESS_DEBUG=1",
            "-e",
            f"WORDPRESS_CONFIG_EXTRA={WP_CONFIG_EXTRA}",
            WORDPRESS_TAG,
        )
        docker("cp", str(package), f"{names['wp']}:/opt/iarf-fresh/iarf-network.zip")
        docker(
            "cp", str(expected), f"{names['wp']}:/opt/iarf-fresh/expected-tables.json"
        )
        docker("start", names["wp"])
        print(
            f"[{spec.label}] installing and checking (driver output follows)",
            flush=True,
        )
        result = docker(
            "exec",
            "-u",
            "www-data",
            "-e",
            f"IARF_FRESH_ADMIN_PASSWORD={admin_password}",
            names["wp"],
            "python3",
            "/opt/iarf-fresh/driver.py",
            check=False,
            timeout=DRIVER_TIMEOUT,
        )
        for line in result.stderr.splitlines():
            print(f"[{spec.label}] {line}", flush=True)
        report = json.loads(result.stdout or "{}") if result.stdout.strip() else {}
        log_path = workdir / f"{key}-debug.log"
        copied = docker(
            "cp",
            f"{names['wp']}:{'/var/www/html/wp-content/debug.log'}",
            str(log_path),
            check=False,
        )
        lines = (
            log_path.read_text(encoding="utf-8", errors="replace").splitlines()
            if copied.returncode == 0
            else []
        )
        analyse(outcome, report, lines)
    except (RuntimeError, subprocess.TimeoutExpired, json.JSONDecodeError) as error:
        outcome.problems.append(f"the run stopped: {error}")
    finally:
        for container in (names["wp"], names["db"]):
            docker("rm", "-f", container, check=False)
        docker("volume", "rm", names["data"], check=False)
        docker("network", "rm", names["net"], check=False)
    return outcome


def plugin_entries(lines: list[str]) -> list[str]:
    """Log entries (a message and the lines after it) that report a plugin problem."""
    entries: list[list[str]] = []
    for line in lines:
        if line.startswith("[") or not entries:
            entries.append([line])
        else:
            entries[-1].append(line)
    found: list[str] = []
    for entry in entries:
        head = entry[0]
        if not PLUGIN_LOG.search(head):
            continue
        if "/plugins/iarf-network/" in head or "iarf" in head.lower():
            found.append(" ".join(part.strip() for part in entry)[:700])
    return found


def analyse(outcome: Outcome, report: dict[str, Any], log_lines: list[str]) -> None:
    if not report:
        outcome.problems.append("the driver printed no report")
        return
    if report.get("fatal"):
        outcome.problems.append(f"the driver stopped: {report['fatal']}")
    probe = report.get("probe") or {}
    for row in probe.get("missing_tables", []):
        outcome.problems.append(
            f"missing table {row['table']} (created by {row['created_by']})"
        )
    for name in probe.get("unlisted_tables", []):
        outcome.problems.append(f"table {name} is not in inc/uninstall-tables.php")
    for row in report.get("routes", []):
        if row.get("skipped"):
            outcome.notes.append(f"route {row['path']} skipped: {row['skipped']}")
        elif not row.get("ok"):
            body = str(row.get("body", ""))[:160].replace("\n", " ")
            outcome.problems.append(
                f"GET {row.get('url', row['path'])} as {row['role']}: "
                f"HTTP {row['status']}, expected {row['expected']}"
                + (f" {body}" if body else "")
            )
    for row in report.get("writes", []) + report.get("reads", []):
        if not row.get("ok"):
            outcome.problems.append(
                f"{row['record']}: HTTP {row['status']}"
                + (f" {row.get('body', '')}" if row.get("body") else "")
            )
    entries = plugin_entries(log_lines)
    outcome.lines.extend(entries)
    for entry in entries:
        # A fatal keeps its stack trace, which names the call that failed.
        limit = 1500 if "Fatal" in entry[:160] else 400
        outcome.problems.append(f"plugin log: {entry[:limit]}")
    outcome.notes.append(f"WordPress debug log: {len(log_lines)} lines")
    # The plugin's own error_log lines carry no PHP prefix. They are not counted as
    # failures, but the first few are printed so an operator can read them.
    own = [
        line[:200]
        for line in log_lines
        if ("IARF " in line or "iarf-network: " in line)
        and "[IARF security]" not in line
        and not PLUGIN_LOG.search(line)
    ]
    outcome.notes.extend(f"plugin message: {line}" for line in own[:5])


def main() -> int:
    parser = argparse.ArgumentParser(description=(__doc__ or "").split("\n\n")[0])
    parser.add_argument(
        "--package", required=True, type=Path, help="the finished plugin ZIP"
    )
    parser.add_argument("--database", choices=["both", *DATABASES], default="both")
    args = parser.parse_args()
    package = args.package.resolve()
    digest = check_package(package)
    stale = leftovers()
    if stale:
        raise SystemExit(
            "iarf-fresh-* resources already exist; remove them first: "
            + ", ".join(stale)
        )
    version = package_version(package)
    print(f"package {package.name} {version} sha256 {digest[:12]}", flush=True)
    print(
        f"WordPress 7.2 on PHP 8.5, WP-CLI {WP_CLI}, BuddyPress {BUDDYPRESS}",
        flush=True,
    )
    keys = list(DATABASES) if args.database == "both" else [args.database]
    run_id = secrets.token_hex(4)
    with tempfile.TemporaryDirectory(prefix="iarf-fresh-") as tmp:
        workdir = Path(tmp)
        expected = write_expected(workdir, package)
        for reference in [WORDPRESS_IMAGE, *(DATABASES[key].image for key in keys)]:
            ensure_image(reference)
        build_image()
        outcomes = [
            run_database(key, run_id, package, expected, workdir) for key in keys
        ]
    print()
    failed = 0
    for outcome in outcomes:
        label = DATABASES[outcome.database].label
        print(f"== {label}: {'PASS' if outcome.passed else 'FAIL'}")
        for note in outcome.notes:
            print(f"   {note}")
        for problem in outcome.problems:
            print(f"   - {problem}")
        failed += 0 if outcome.passed else 1
    left = leftovers()
    print("cleanup: " + ("nothing left" if not left else "LEFT: " + ", ".join(left)))
    return 1 if failed or left else 0


if __name__ == "__main__":
    raise SystemExit(main())
