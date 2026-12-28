#!/usr/bin/env python3
"""Run the GitHub quality workflow on this machine, against a clean checkout.

The workflow file stays the only list of checks: this runner reads
.github/workflows/quality.yml and runs each job's steps, in workflow order, in
a detached worktree of one commit. The longest job runs beside the others, each
lane in its own worktree. A step runs after an earlier failure when its `if:`
says so, as on GitHub, so one run reports every failing check.

A job that passed is not run again for the same code. The pass is kept under a
hash of the files the job can read (release records apart), so a rerun after
one job failed repeats only that job, and a commit that changes no code passes
at once. The socket, Calendar and PHP jobs do not read the frontend's tests
(UNREAD), so a change there keeps their passes. A job that fails loses the pass
it had. The workflow is read from the commit being checked, not from the
checkout this script runs in.

A job that ran before for a commit that differs from this one only in test
files (TEST_ONLY), within REUSE_DAYS, runs again in full but for the work that
earlier run already proved: run-suite skips a command that passed then and can
read no changed file, and a step in STEP_SCOPES is skipped when it passed then
and nothing in its folder changed. Every other step runs, so the build and the
archive always come from the commit being checked. See plan_reuse for what
counts as able to read a changed file; when in doubt a command runs. `--full`
runs everything.

Setup steps become local checks rather than installs. Node, npm and the
Composer major version must match the workflow's pins, and apt packages must
already be installed. When the system Node differs from the pin, the job uses
an official Node of the pinned version unpacked under TOOLS, if there is one
(system updates move the system Node). Each job gets the PHP version it asks
for: the host PHP when it matches, otherwise a local container image (see
PHP_IMAGES). Nothing global is installed or changed.

Usage:
    python3 scripts/local-quality.py                 # every job, at HEAD
    python3 scripts/local-quality.py --working-tree  # uncommitted work as well
    python3 scripts/local-quality.py --job php --php 8.5
    python3 scripts/local-quality.py --wait --artifact-dir <release>/candidate
    python3 scripts/local-quality.py --full          # reuse no earlier run
    python3 scripts/local-quality.py --job fresh-site --package <zip>

The fresh-site job is the one check outside the workflow. It installs a finished
plugin ZIP on an empty WordPress with MariaDB and with MySQL (tests/fresh-site/).
It runs only when named, once per release, because it takes several minutes.

Logs go to ~/.cache/iarf-network-quality/logs/, the record of each run that
later runs may reuse to runs/. A failed run keeps its
worktrees for inspection; the next run removes them.
"""

from __future__ import annotations

import argparse
import contextlib
import fcntl
import functools
import hashlib
import importlib.util
import itertools
import json
import os
import platform
import posixpath
import re
import shlex
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time
from collections.abc import Generator
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass, field
from datetime import UTC, datetime
from pathlib import Path
from typing import Any, cast

import yaml

REPO = Path(__file__).resolve().parent.parent
WORKFLOW = ".github/workflows/quality.yml"
CACHE = (
    Path(os.environ.get("XDG_CACHE_HOME") or Path.home() / ".cache")
    / "iarf-network-quality"
)
# Pinned tools kept beside the system ones: node-v<version>-<os>-<arch>/ is the
# official Node tarball unpacked as it is (RELEASING.md, "WP-CLI pin").
TOOLS = (
    Path(os.environ.get("XDG_DATA_HOME") or Path.home() / ".local" / "share")
    / "iarf-tools"
)
NODE_ARCH = {"x86_64": "x64", "aarch64": "arm64"}
# Images that supply a PHP version the host lacks. They must already be pulled.
PHP_IMAGES = {
    "8.2": "wordpress:7.1.3-php8.2-apache",
    # The declared floor (php-floor in quality.yml), named like the others.
    "8.3": "wordpress:7.2-php8.3-apache",
}
# Binary that shows an apt package from the workflow is installed here.
PACKAGE_TOOLS = {"gettext": "msgfmt", "webp": "cwebp"}
# The same for a package that is a Python module.
PACKAGE_MODULES = {"python3-lxml": "lxml", "python3-yaml": "yaml"}
MATRIX_EXPRESSION = re.compile(r"\$\{\{\s*matrix\.([\w-]+)\s*\}\}")
# The `if:` forms understood here: run although an earlier step failed, and
# optionally only when the named steps passed.
RUN_ANYWAY = re.compile(
    r"\$\{\{\s*(?:always\(\)|!\s*cancelled\(\))"
    r"((?:\s*&&\s*steps\.[\w-]+\.outcome\s*==\s*'success')*)\s*\}\}"
)
NEEDED_STEP = re.compile(r"steps\.([\w-]+)\.outcome")
# Files no check reads: a commit that changes only these needs no new run.
UNGATED = re.compile(r"docs/RELEASE_[^/]+\.md")
# The archive a job builds and verifies, kept with its pass for the deployers.
ARTIFACTS = {"frontend": "iarf-network.zip"}
WARNING = re.compile(r"^::warning[^:]*::(.+)$", re.MULTILINE)
# Playwright passes a test that failed and then passed on its own retry, and
# lists it under "N flaky" in its summary; without this it would go unseen.
PLAYWRIGHT_FLAKY = re.compile(
    r"^\s+\d+ flaky\n((?:\s+\[\w+\] \u203a .+\n?)+)", re.MULTILINE
)
LOG_RUNS_KEPT = 10
# Two keys per commit at most: the whole tree, and the tree without the tests.
PASSES_KEPT = 12
TAIL_LINES = 60
# Steps that drive a browser. Chromium drops its requests (ERR_NETWORK_CHANGED)
# whenever a network interface of this machine changes, as every container that
# starts makes happen, so these run where nothing changes: the loopback, and a
# stand-in for a network card, without which Chromium says it is offline.
BROWSER_STEP = re.compile(r"(?:node scripts/run-suite\.mjs|npm run) test[\w: .-]*")
# Setting that up takes the rights of a root there; the step itself runs as
# the user it runs as outside, so files and tools treat it the same.
PRIVATE_NETWORK = [
    *("unshare", "--map-root-user", "--net", "sh", "-c"),
    "ip link set lo up && ip link add card0 type dummy && ip link set card0 up"
    " && ip address add 192.0.2.1/24 dev card0"
    f" && exec unshare --map-user={os.getuid()}"
    f' --map-group={os.getgid()} "$@"',
    "sh",
]
# Switches of the caller's shell that would shape the build or the tests. A
# workflow step that wants one sets it in its own `env:`. IARF_GATE_ ones are
# this runner's to set.
SHAPING = ("IARF_REACT_", "IARF_COMPILER_", "IARF_BENCH_", "IARF_GATE_")

# Reuse after a change to tests only -------------------------------------------
# Files that only tests read.
TEST_ONLY = re.compile(r"frontend/(?:tests|e2e)/.+")
# What a job does not read, so that a change there keeps its pass. The socket
# and Calendar jobs stay in their folders. The PHP job reads every PHP file (its
# syntax check lists them, e2e/harness/theme-login.php too); its tests read
# frontend/src and name frontend tests only in comments.
_FRONTEND_TESTS = re.compile(r"frontend/(?:tests|e2e)/.+(?<!\.php)")
UNREAD: dict[str, re.Pattern[str]] = dict.fromkeys(
    ("socket", "native-calendar", "php"), _FRONTEND_TESTS
)
REUSE_DAYS = 2
RUNS_KEPT = 20
# Results that count as passed for the same inputs. A flaky command runs again.
PROVEN = ("passed", "reused")
# A step that runs the suite runner, whose commands can be reused one by one.
SUITE_STEP = re.compile(r"node scripts/run-suite\.mjs(?: [\w:.-]+)+")
# Steps outside the suite runner that may be reused whole, with the one folder
# each reads besides product code: the reliability browser tests build, serve
# and test e2e/ with the configuration there.
STEP_SCOPES = {"npm run test:e2e:reliability": "frontend/e2e/"}
# Programs that read the files named on their command line and what those
# import or name. Any other program (eslint ., vite, playwright) may read any
# file, so its command always runs.
FILE_RUNNERS = {"node", "php", "python3", "pwsh"}
# Product code and dependencies: they read no test, so they cannot pass a
# change in one on. Calendar's own tests live in the plugin and are not product.
PRODUCT = re.compile(
    r"(?:frontend/src/|wp-content/(?!.*/tests/)|.*(?:^|/)(?:node_modules|vendor|dist)/)"
)
READER_CODE = re.compile(r".+\.(?:[cm]?js|jsx|tsx?|mts|php|py|ps1|sh|html)")
# Code that lists folders may read any file in them, a changed test included.
WALKS = re.compile(
    r"\b(?:readdir|opendir|scandir|listdir|iterdir|r?glob|walk)(?:Sync)?\s*\("
    r"|\bfs\.glob|import\.meta\.glob|ls-files|DirectoryIterator|Get-ChildItem"
)
# Relative imports in JavaScript and TypeScript, and Python module imports.
JS_IMPORT = re.compile(
    r"""(?:\bfrom|\bimport|\brequire\s*\()\s*\(?\s*['"](\.{1,2}/[^'"\n]+)['"]"""
)
PY_IMPORT = re.compile(r"^\s*(?:from|import)\s+([\w.]+)", re.MULTILINE)
_SUFFIXES = (".ts", ".tsx", ".mts", ".mjs", ".js", ".cjs", ".jsx")
JS_SUFFIXES = ("", *_SUFFIXES, *(f"/index{suffix}" for suffix in _SUFFIXES))
# Files beside a package that say it has been deployed.
DEPLOYED = (".release.json", ".production.json")
FLAKY_DAYS = 7
# Variables the PHP container shim forwards from the step's environment.
SHIM = """#!/usr/bin/env bash
args=()
while IFS= read -r name; do
  case "$name" in
    IARF_*|WP_*|CI|TMPDIR|RUNNER_TEMP|GITHUB_*) args+=(-e "$name") ;;
  esac
done < <(compgen -e)
exec docker exec -i -w "$PWD" -e HOME={home} "${{args[@]}}" {container} php "$@"
"""

STOP = threading.Event()
LIVE: set[subprocess.Popen[bytes]] = set()
LIVE_LOCK = threading.Lock()
PRINT_LOCK = threading.Lock()


class StepError(Exception):
    """A step cannot run here the way the workflow intends."""


class Unavailable(Exception):
    """This machine cannot provide what the job needs, so it is skipped."""


@dataclass
class Job:
    key: str
    spec: dict[str, Any]
    matrix: dict[str, str] = field(default_factory=dict[str, str])

    @property
    def label(self) -> str:
        return self.key + "".join(f" {k}={v}" for k, v in self.matrix.items())

    @property
    def slug(self) -> str:
        return re.sub(r"[^a-z0-9.]+", "-", self.label.lower())

    @property
    def budget(self) -> float:
        return float(self.spec.get("timeout-minutes", 30))

    def expand(self, text: str) -> str:
        def value(match: re.Match[str]) -> str:
            try:
                return self.matrix[match.group(1)]
            except KeyError:
                raise StepError(f"unknown matrix value {match.group(0)}") from None

        expanded = MATRIX_EXPRESSION.sub(value, text)
        if "${{" in expanded:
            raise StepError(f"unsupported expression in: {expanded.strip()[:80]}")
        return expanded


@dataclass
class Context:
    worktree: Path
    temp: Path
    log_dir: Path
    env: dict[str, str]
    prefix: str = ""
    # A job beside the main lane yields the processor to it: the main lane's
    # browser tests have timeouts that a busy machine breaks.
    yields: bool = False
    deadline: float = 0.0
    containers: list[str] = field(default_factory=list[str])
    reuse: Reuse | None = None
    # What each suite step reported, by step name, for the run record.
    suites: dict[str, dict[str, Any]] = field(default_factory=dict[str, dict[str, Any]])

    @property
    def env_file(self) -> Path:
        return self.temp / "github_env"

    @property
    def path_file(self) -> Path:
        return self.temp / "github_path"


@dataclass
class Reuse:
    """What an earlier run proved that this one need not prove again."""

    base: str
    changed: list[str]
    # Suite commands to skip, by step name.
    commands: dict[str, list[str]]
    # Steps to skip whole.
    steps: set[str]
    # Suite commands the earlier run reported, for the console.
    total: int


@dataclass
class Outcome:
    result: str
    failed_steps: list[str] = field(default_factory=list[str])
    warnings: list[str] = field(default_factory=list[str])
    note: str = ""
    # Each step's result by name: passed, failed, skipped or reused.
    steps: dict[str, str] = field(default_factory=dict[str, str])
    suites: dict[str, dict[str, Any]] = field(default_factory=dict[str, dict[str, Any]])


def say(prefix: str, text: str) -> None:
    with PRINT_LOCK:
        for line in text.split("\n"):
            print(f"{prefix}{line}" if line else "", flush=True)


def output(command: list[str], **kwargs: Any) -> str:
    result = subprocess.run(
        command, capture_output=True, text=True, check=False, **kwargs
    )
    if result.returncode:
        detail = (result.stderr or result.stdout).strip().splitlines()[-1:] or [""]
        raise StepError(f"{' '.join(command[:3])} failed: {detail[0]}")
    return result.stdout.strip()


def lane_temp(slug: str) -> Path:
    """A lane keeps its temporary files under the cache that containers mount."""
    return CACHE / "temp" / slug


def load_jobs(workflow: str, selected: list[str], php: list[str]) -> list[Job]:
    document = cast(dict[str, Any], yaml.safe_load(workflow))
    jobs: list[Job] = []
    for key, spec in cast(dict[str, dict[str, Any]], document["jobs"]).items():
        if selected and key not in selected:
            continue
        matrix = cast(dict[str, Any], spec.get("strategy", {}).get("matrix", {}))
        if {"include", "exclude"} & set(matrix):
            raise SystemExit(f"{key}: matrix include/exclude is not supported")
        names = list(matrix)
        for values in itertools.product(*(matrix[n] for n in names)):
            job = Job(key, spec, dict(zip(names, map(str, values), strict=True)))
            if php and "php" in job.matrix and job.matrix["php"] not in php:
                continue
            jobs.append(job)
    unknown = set(selected) - {job.key for job in jobs}
    if unknown:
        raise SystemExit(f"no such job (or filtered out): {', '.join(sorted(unknown))}")
    return jobs


# Setup actions -------------------------------------------------------------


def setup_node(spec: dict[str, Any], ctx: Context) -> str:
    want = str(spec["node-version"])
    node = shutil.which("node", path=ctx.env.get("PATH"))
    have = output([node, "--version"]).removeprefix("v") if node else ""
    if have == want:
        return f"Node {have}"
    system = platform.system().lower()
    folder = f"node-v{want}-{system}-{NODE_ARCH.get(platform.machine(), '')}"
    pinned = TOOLS / folder / "bin"
    if (pinned / "node").is_file():
        found = output([str(pinned / "node"), "--version"]).removeprefix("v")
        if found == want:
            ctx.env["PATH"] = f"{pinned}{os.pathsep}{ctx.env['PATH']}"
            return f"Node {want} from {pinned.parent}"
    installed = f"Node {have} is installed" if node else "Node is not installed"
    fix = f"unpack {folder}.tar.xz from nodejs.org (check SHASUMS256.txt) in {TOOLS}"
    raise StepError(f"{installed}; the workflow pins {want}: {fix}")


def setup_php(spec: dict[str, Any], ctx: Context) -> str:
    want = str(spec["php-version"])
    probe = "echo PHP_MAJOR_VERSION, '.', PHP_MINOR_VERSION;"
    host = shutil.which("php")
    if host and output([host, "-r", probe]) == want:
        php, where = [host], "host"
    else:
        container = start_php_container(want, ctx)
        php, where = ["docker", "exec", container, "php"], PHP_IMAGES[want]
    modules = {line.strip().lower() for line in output([*php, "-m"]).splitlines()}
    wanted = [e.strip().lower() for e in str(spec.get("extensions", "")).split(",")]
    missing = [e for e in wanted if e and e not in modules]
    for tool in str(spec.get("tools", "")).split(","):
        name, _, version = tool.strip().partition(":")
        if name == "composer" and version:
            have = re.search(r"\d+\.\d+\.\d+", output(["composer", "--version"]))
            if not have or have.group(0).split(".")[0] != version.split(".")[0]:
                raise StepError(f"Composer {version.split('.')[0]}.x is required")
    note = f"PHP {want} ({where})"
    return note + (f"; missing extensions: {', '.join(missing)}" if missing else "")


def start_php_container(version: str, ctx: Context) -> str:
    image = PHP_IMAGES.get(version)
    if not image or not shutil.which("docker"):
        raise Unavailable(f"PHP {version} is neither installed nor configured")
    inspect = ["docker", "image", "inspect", image]
    if subprocess.run(inspect, capture_output=True, check=False).returncode:
        raise Unavailable(f"PHP {version} needs the image: docker pull {image}")
    # Two jobs may want the same PHP at once, each from its own lane.
    name = f"iarf-quality-php{version.replace('.', '')}-{os.getpid()}-{ctx.temp.name}"
    home = ctx.temp / "home"
    home.mkdir(exist_ok=True)
    # Same paths and network as the host, so files and local servers line up.
    output(
        [
            "docker",
            "run",
            "--detach",
            *(["--cpu-shares", "128"] if ctx.yields else []),
            "--rm",
            "--name",
            name,
            "--network",
            "host",
            # SELinux would otherwise deny reads of the unlabelled cache mount.
            "--security-opt",
            "label=disable",
            "--user",
            f"{os.getuid()}:{os.getgid()}",
            "--volume",
            f"{CACHE}:{CACHE}",
            "--entrypoint",
            "sleep",
            image,
            "infinity",
        ]
    )
    ctx.containers.append(name)
    shim_dir = ctx.temp / "php-shim"
    shim_dir.mkdir(exist_ok=True)
    shim = shim_dir / "php"
    shim.write_text(SHIM.format(home=home, container=name))
    shim.chmod(0o755)
    ctx.env["PATH"] = f"{shim_dir}{os.pathsep}{ctx.env['PATH']}"
    return name


def check_action(step: dict[str, Any], job: Job, ctx: Context, sha: str) -> str:
    action = str(step["uses"]).split("@", 1)[0]
    raw = cast(dict[str, Any], step.get("with", {}))
    spec = {key: job.expand(str(value)) for key, value in raw.items()}
    if action == "actions/checkout":
        return f"clean worktree at {sha[:12]}"
    if action == "actions/setup-node":
        return setup_node(spec, ctx)
    if action == "shivammathur/setup-php":
        return setup_php(spec, ctx)
    raise StepError(f"no local equivalent for {action}")


# Run steps -------------------------------------------------------------------


def translate(script: str, env: dict[str, str]) -> tuple[str | None, str | None]:
    """Return the script to run (None to skip) and a note for the console."""
    lines = [line.strip() for line in script.strip().splitlines() if line.strip()]
    pin = re.fullmatch(r"npm install --global npm@(\S+)", " ".join(lines))
    if pin:
        # The npm of the job's Node, which may be the pinned one under TOOLS.
        have = output(["npm", "--version"], env=env)
        if have != pin.group(1):
            raise StepError(f"npm {have} is installed; the pin is {pin.group(1)}")
        return None, f"npm {have}"
    if any("apt-get" in line for line in lines):
        if not all(re.match(r"(sudo )?apt-get ", line) for line in lines):
            raise StepError("step mixes apt-get with other commands")
        packages = [
            word
            for line in lines
            if " install " in f" {line} "
            for word in line.split(" install ", 1)[1].split()
            if not word.startswith("-")
        ]
        missing = [
            p
            for p in packages
            if not (
                importlib.util.find_spec(PACKAGE_MODULES[p])
                if p in PACKAGE_MODULES
                else shutil.which(PACKAGE_TOOLS.get(p, p))
            )
        ]
        if missing:
            raise StepError(f"install with the system package manager: {missing}")
        return None, f"installed: {', '.join(packages)}"
    if re.search(r"\bplaywright install\b", script):
        # Browser system libraries are the host's business, not sudo apt's.
        return script.replace(" --with-deps", ""), None
    return script, None


def end_group(process: subprocess.Popen[bytes], grace: float = 10.0) -> None:
    """End a step with everything it started.

    First ask: the suite runner then ends the tests and browsers it started,
    which are in process groups of their own. After the grace period whatever
    is left of the step's group is killed, also when its shell has gone.
    """
    os.killpg(process.pid, signal.SIGTERM)
    until = time.monotonic() + grace
    while time.monotonic() < until:
        process.poll()  # a shell that has ended must not count as alive
        try:
            os.killpg(process.pid, 0)
        except ProcessLookupError:
            break
        time.sleep(0.2)
    with contextlib.suppress(ProcessLookupError):
        os.killpg(process.pid, signal.SIGKILL)
    process.wait()


@functools.cache
def private_network() -> list[str]:
    """The command prefix for a network of one's own, or none where it is refused."""
    try:
        probe = subprocess.run(
            [*PRIVATE_NETWORK, "true"], capture_output=True, check=False
        )
    except OSError:
        return []
    return [] if probe.returncode else PRIVATE_NETWORK


def run_script(
    script: str, cwd: Path, env: dict[str, str], log: Path, ctx: Context
) -> int:
    deadline = ctx.deadline
    drives_browser = BROWSER_STEP.fullmatch(" ".join(script.split()))
    with log.open("w") as handle:
        handle.write(f"# cwd: {cwd}\n{script}\n\n")
        handle.flush()
        process = subprocess.Popen(
            [
                *(["nice", "-n", "10"] if ctx.yields else []),
                *(private_network() if drives_browser else []),
                *("bash", "-e", "-c", script),
            ],
            cwd=cwd,
            env=env,
            stdin=subprocess.DEVNULL,
            stdout=handle,
            stderr=subprocess.STDOUT,
            start_new_session=True,
        )
        with LIVE_LOCK:
            LIVE.add(process)
        try:
            return process.wait(timeout=max(1.0, deadline - time.monotonic()))
        except subprocess.TimeoutExpired:
            end_group(process)
            handle.write("\n[local-quality] job time budget exhausted\n")
            return 124
        finally:
            with LIVE_LOCK:
                LIVE.discard(process)


def stop_everything() -> None:
    """Ctrl-C or a termination signal: end what is running, let each lane wind up."""
    STOP.set()
    with LIVE_LOCK:
        for process in LIVE:
            with contextlib.suppress(ProcessLookupError):
                os.killpg(process.pid, signal.SIGTERM)


def apply_github_files(ctx: Context) -> None:
    lines = iter(ctx.env_file.read_text().splitlines())
    for line in lines:
        name, heredoc, marker = line.partition("<<")
        if heredoc and "=" not in name:
            body = itertools.takewhile(lambda x, end=marker: x != end, lines)
            ctx.env[name] = "\n".join(body)
        elif "=" in line:
            key, _, value = line.partition("=")
            ctx.env[key] = value
    for entry in ctx.path_file.read_text().splitlines():
        if entry.strip():
            ctx.env["PATH"] = f"{entry.strip()}{os.pathsep}{ctx.env['PATH']}"
    ctx.env_file.write_text("")
    ctx.path_file.write_text("")


def tail(log: Path) -> str:
    lines = log.read_text(errors="replace").splitlines()[-TAIL_LINES:]
    return "\n".join(f"      {line}" for line in lines)


def wanted(step: dict[str, Any], outcomes: dict[str, bool], failed: bool) -> bool:
    """Whether a step runs, by its `if:` and what happened before it."""
    condition = step.get("if")
    if condition is None:
        return not failed
    match = RUN_ANYWAY.fullmatch(str(condition).strip())
    if not match:
        raise StepError(f"unsupported condition: if: {condition}")
    return all(outcomes.get(name) for name in NEEDED_STEP.findall(match.group(1)))


def run_step(
    step: dict[str, Any], name: str, index: int, job: Job, ctx: Context, sha: str
) -> str | None:
    """Run one step; return a note for the console. StepError means it failed."""
    if "uses" in step:
        return check_action(step, job, ctx, sha)
    script, note = translate(job.expand(str(step["run"])), ctx.env)
    if script is None:
        return note
    spec = job.spec
    default_cwd = spec.get("defaults", {}).get("run", {}).get("working-directory", ".")
    extra = {**spec.get("env", {}), **step.get("env", {})}
    env = ctx.env | {str(k): job.expand(str(v)) for k, v in extra.items()}
    folder = str(step.get("working-directory", default_cwd))
    cwd = ctx.worktree / folder
    slug = re.sub(r"[^a-z0-9]+", "-", name.lower()).strip("-")[:60]
    log = ctx.log_dir / f"{index:02d}-{slug}.log"
    key = step_key(index, name)
    report = ctx.temp / f"suite-{index:02d}.json"
    suite = SUITE_STEP.fullmatch(" ".join(script.split()))
    if suite:
        report.unlink(missing_ok=True)
        env["IARF_GATE_SUITE_REPORT"] = str(report)
        reuse = ctx.reuse
        skip = reuse.commands.get(key) if reuse else None
        if reuse and skip:
            skip_file = ctx.temp / f"suite-{index:02d}-reused.json"
            skip_file.write_text(json.dumps(skip))
            env["IARF_GATE_SUITE_SKIP"] = str(skip_file)
            note = f"{len(skip)} commands reused from {reuse.base[:12]}"
    code = run_script(script, cwd, env, log, ctx)
    apply_github_files(ctx)
    if suite and report.is_file():
        # The runner's folder: the commands it reports run there.
        root = posixpath.normpath(folder)
        commands = json.loads(report.read_text())
        ctx.suites[key] = {"root": root, "commands": commands}
    if code:
        raise StepError(f"exit {code}\n{tail(log)}\n      full log: {log}")
    return note


def run_job(job: Job, ctx: Context, sha: str) -> Outcome:
    spec = job.spec
    # Local machines differ from runners; allow twice the workflow's budget.
    ctx.deadline = time.monotonic() + 120 * job.budget
    say(ctx.prefix, f"\n== {job.expand(str(spec.get('name', job.key)))}")
    outcomes: dict[str, bool] = {}
    failed: list[str] = []
    results: dict[str, str] = {}
    for index, step in enumerate(cast(list[dict[str, Any]], spec["steps"]), 1):
        first_line = str(step.get("run", "")).strip().splitlines()[:1] or [""]
        name = job.expand(str(step.get("name") or step.get("uses") or first_line[0]))
        key = step_key(index, name)
        if STOP.is_set():
            return Outcome("failed", [*failed, "interrupted"])
        started = time.monotonic()
        passed = False
        results[key] = "failed"
        try:
            if not wanted(step, outcomes, bool(failed)):
                say(ctx.prefix, f"  skip  {name}")
                results[key] = "skipped"
            elif ctx.reuse and key in ctx.reuse.steps:
                base = ctx.reuse.base[:12]
                say(ctx.prefix, f"  ok    {name}  [passed at {base}, reads no change]")
                passed = True
                results[key] = "reused"
            else:
                note = run_step(step, name, index, job, ctx, sha)
                took = time.monotonic() - started
                suffix = f"  [{note}]" if note else ""
                say(ctx.prefix, f"  ok    {name} ({took:.0f}s){suffix}")
                passed = True
                results[key] = "passed"
        except Unavailable as reason:
            say(ctx.prefix, f"  skip  {name}: {reason}")
            return Outcome("skipped", note=str(reason))
        except StepError as reason:
            say(ctx.prefix, f"  FAIL  {name}: {reason}")
            failed.append(name)
        if "id" in step:
            outcomes[str(step["id"])] = passed
    logs = sorted(ctx.log_dir.glob("*.log"))
    warnings = [
        text for log in logs for text in flaky_warnings(log.read_text(errors="replace"))
    ]
    result = "failed" if failed else "passed"
    return Outcome(result, failed, warnings, steps=results, suites=ctx.suites)


def step_key(index: int, name: str) -> str:
    """A step's name in run records: its place too, in case two share a name."""
    return f"{index:02d} {name}"


# Passes kept by code -----------------------------------------------------------


def code_key(git: list[str], sha: str, unread: re.Pattern[str] | None = None) -> str:
    """One name for every commit whose gated files (or those `unread` leaves) match."""
    listing = output([*git, "ls-tree", "-r", sha]).splitlines()
    kept = [
        line
        for line in listing
        if not UNGATED.fullmatch(path := line.split("\t", 1)[1])
        and not (unread and unread.fullmatch(path))
    ]
    return hashlib.sha256("\n".join(kept).encode()).hexdigest()[:24]


def pass_dirs(git: list[str], sha: str, jobs: list[Job]) -> dict[str, Path]:
    """Where each job's pass for this commit is kept."""
    return {
        job.label: CACHE / "passed" / code_key(git, sha, UNREAD.get(job.key))
        for job in jobs
    }


# Reuse after a change to tests only ---------------------------------------------


def affected(texts: dict[str, str], changed: list[str]) -> set[str]:
    """The changed files and every file that may read one.

    `texts` holds the code that might read a test, at the commit being checked.
    A file may read a changed file when it mentions that file's name without
    extension (`${dir}/fixture.json` and `import './fixture'` both do), and any
    code that lists folders may read anything. From there a file may read
    another affected one when it imports it or names it with its extension.
    This errs towards more: a file named `index` makes every mention of an
    index count.
    """

    def names(words: set[str]) -> re.Pattern[str]:
        alternatives = "|".join(map(re.escape, sorted(words)))
        return re.compile(rf"(?<![\w-])(?:{alternatives})(?![\w-])")

    def stem(path: str) -> str:
        return path.rsplit("/", 1)[-1].split(".", 1)[0]

    if not changed:
        return set()
    found = set(changed)
    stems = names({stem(path) for path in changed})
    found |= {
        path for path, text in texts.items() if WALKS.search(text) or stems.search(text)
    }
    imports = {path: imported(path, text, texts) for path, text in texts.items()}
    frontier = set(found)
    while frontier:
        mentioned = names({path.rsplit("/", 1)[-1] for path in frontier})
        frontier = {
            path
            for path, text in texts.items()
            if path not in found
            and (imports[path] & frontier or mentioned.search(text))
        }
        found |= frontier
    return found


def imported(path: str, text: str, texts: dict[str, str]) -> set[str]:
    """The files among `texts` that `path` imports by a relative path."""
    folder = posixpath.dirname(path)
    found: set[str] = set()
    if path.endswith(".py"):
        for module in PY_IMPORT.findall(text):
            target = posixpath.join(folder, module.replace(".", "/") + ".py")
            if target in texts:
                found.add(target)
        return found
    for specifier in JS_IMPORT.findall(text):
        target = posixpath.normpath(posixpath.join(folder, specifier))
        match = next((target + s for s in JS_SUFFIXES if target + s in texts), None)
        if match:
            found.add(match)
    return found


def command_files(
    command: str, root: str, files: set[str], folders: set[str]
) -> list[str] | None:
    """The files a suite command reads by name, or None if it may read others.

    Only a FILE_RUNNER with plain arguments qualifies: no shell operators,
    variables, patterns or folders, and at least one argument that is a file
    of the commit. `root` is the folder the command runs in.
    """
    if re.search(r"[|;<>`$*?\[]|&&", command):
        return None
    try:
        words = shlex.split(command)
    except ValueError:
        return None
    while words and re.fullmatch(r"\w+=\S*", words[0]):
        words.pop(0)
    if not words or words[0] not in FILE_RUNNERS:
        return None
    found: list[str] = []
    for word in words[1:]:
        value = word.split("=", 1)[1] if word.startswith("-") and "=" in word else word
        if value.startswith("-"):
            continue
        path = posixpath.normpath(posixpath.join(root, value))
        if path in files:
            found.append(path)
        elif path in folders:
            return None
    return found or None


def folders_of(files: set[str]) -> set[str]:
    """Every folder that holds one of `files`, however deep."""
    found: set[str] = set()
    for path in files:
        while (path := posixpath.dirname(path)) and path not in found:
            found.add(path)
    return found


def plan_reuse(
    record: dict[str, Any],
    changed: list[str],
    texts: dict[str, str],
    files: set[str],
    scopes: dict[str, str],
) -> Reuse:
    """What of an earlier run of a job stands for a commit that changed `changed`.

    `scopes` names, by step key, the folder each STEP_SCOPES step reads.
    """
    hit = affected(texts, changed)
    folders = folders_of(files)
    commands: dict[str, list[str]] = {}
    total = 0
    for key, suite in cast(dict[str, dict[str, Any]], record["suites"]).items():
        root = str(suite["root"])
        entries = cast(list[dict[str, str]], suite["commands"])
        total += len(entries)
        commands[key] = [
            entry["command"]
            for entry in entries
            if entry["result"] in PROVEN
            and (paths := command_files(entry["command"], root, files, folders))
            and not hit.intersection(paths)
        ]
    steps = {
        key
        for key, result in cast(dict[str, str], record["steps"]).items()
        if result in PROVEN
        and (scope := scopes.get(key))
        and not any(path.startswith(scope) for path in hit)
    }
    return Reuse(record["commit"], changed, commands, steps, total)


def describe(reuse: Reuse) -> str:
    """A line for the console on what a run takes from an earlier one."""
    skipped = sum(len(commands) for commands in reuse.commands.values())
    steps = f" and {len(reuse.steps)} whole steps" if reuse.steps else ""
    changed = f"{len(reuse.changed)} test files changed"
    return (
        f"reusing {reuse.base[:12]} ({changed}): {skipped} of {reuse.total} "
        f"suite commands{steps} passed then and read no change"
    )


def runs_dir(job: Job) -> Path:
    return CACHE / "runs" / job.slug


def record_run(job: Job, sha: str, outcome: Outcome, reuse: Reuse | None) -> None:
    """Keep what this run proved, step by step and command by command."""
    folder = runs_dir(job)
    folder.mkdir(parents=True, exist_ok=True)
    now = datetime.now(UTC)
    entry = {
        "commit": sha,
        "finished_at": now.isoformat(timespec="seconds"),
        "result": outcome.result,
        "steps": outcome.steps,
        "suites": outcome.suites,
        "reused_from": reuse.base if reuse else None,
    }
    # Names sort by time, to the microsecond: the newest run is the last name.
    record = folder / f"{now.strftime('%Y%m%d-%H%M%S-%f')}-{sha[:12]}.json"
    partial = record.with_suffix(".partial")
    partial.write_text(json.dumps(entry, indent=1) + "\n")
    partial.replace(record)
    for old in sorted(folder.glob("*.json"))[:-RUNS_KEPT]:
        old.unlink(missing_ok=True)


def step_scripts(job: Job) -> dict[str, str]:
    """Each run step's script with its whitespace evened out, by step key."""
    scripts: dict[str, str] = {}
    for index, step in enumerate(cast(list[dict[str, Any]], job.spec["steps"]), 1):
        if "run" not in step:
            continue
        first_line = str(step["run"]).strip().splitlines()[:1] or [""]
        name = job.expand(str(step.get("name") or first_line[0]))
        scripts[step_key(index, name)] = " ".join(job.expand(str(step["run"])).split())
    return scripts


def find_reuse(git: list[str], job: Job, sha: str) -> Reuse | None:
    """The newest recent run of this job that differs from `sha` in tests only."""
    now = datetime.now(UTC)
    for record_file in sorted(runs_dir(job).glob("*.json"), reverse=True):
        record = cast(dict[str, Any], json.loads(record_file.read_text()))
        finished = datetime.fromisoformat(str(record["finished_at"]))
        if (now - finished).total_seconds() > REUSE_DAYS * 86400:
            break
        base = str(record["commit"])
        probe = [*git, "cat-file", "-e", f"{base}^{{commit}}"]
        if subprocess.run(probe, capture_output=True, check=False).returncode:
            continue  # an unreferenced snapshot that git has since removed
        diff = output([*git, "diff", "--name-only", "--no-renames", "-z", base, sha])
        changed = [p for p in diff.split("\0") if p and not UNGATED.fullmatch(p)]
        if all(TEST_ONLY.fullmatch(path) for path in changed):
            listing = output([*git, "ls-tree", "-r", "-z", "--name-only", sha])
            files = {path for path in listing.split("\0") if path}
            readers = [
                path
                for path in files
                if READER_CODE.fullmatch(path) and not PRODUCT.match(path)
            ]
            scopes = {
                key: STEP_SCOPES[script]
                for key, script in step_scripts(job).items()
                if script in STEP_SCOPES
            }
            texts = blobs(git, sha, readers)
            return plan_reuse(record, changed, texts, files, scopes)
    return None


def blobs(git: list[str], sha: str, paths: list[str]) -> dict[str, str]:
    """The text of `paths` at commit `sha`, read in one git call."""
    request = "".join(f"{sha}:{path}\n" for path in paths).encode()
    result = subprocess.run(
        [*git, "cat-file", "--batch"], input=request, capture_output=True, check=True
    )
    data = result.stdout
    texts: dict[str, str] = {}
    at = 0
    for path in paths:
        end = data.index(b"\n", at)
        header = data[at:end].split()
        at = end + 1
        if header[-1] == b"missing":
            continue
        size = int(header[2])
        texts[path] = data[at : at + size].decode("utf-8", errors="replace")
        at += size + 1
    return texts


def digest(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def place(source: Path, target: Path) -> None:
    """Copy so that the target is whole or absent, and new: its time is now."""
    partial = target.with_name(f"{target.name}.partial")
    shutil.copyfile(source, partial)
    partial.replace(target)


def read_pass(passes: Path, job: Job) -> dict[str, Any] | None:
    record = passes / f"{job.slug}.json"
    if not record.is_file():
        return None
    artifact = ARTIFACTS.get(job.key)
    if artifact and not (passes / job.key / artifact).is_file():
        return None
    return cast(dict[str, Any], json.loads(record.read_text()))


def record_pass(
    passes: Path, job: Job, sha: str, worktree: Path, reuse: Reuse | None = None
) -> None:
    passes.mkdir(parents=True, exist_ok=True)
    stamp = datetime.now(UTC).isoformat(timespec="seconds")
    entry = {"commit": sha, "passed_at": stamp}
    if reuse:
        # Some of this pass was proved by that run, for the same inputs.
        entry["reused_from"] = reuse.base
    artifact = ARTIFACTS.get(job.key)
    if artifact:
        (passes / job.key).mkdir(exist_ok=True)
        place(worktree / artifact, passes / job.key / artifact)
        entry["artifact_sha256"] = digest(passes / job.key / artifact)
    record = passes / f"{job.slug}.json"
    partial = record.with_suffix(".partial")
    partial.write_text(json.dumps(entry) + "\n")
    partial.replace(record)
    os.utime(passes)


def withdraw_pass(passes: Path, job: Job) -> None:
    """A job that fails for this code has not passed for it, whatever ran before."""
    (passes / f"{job.slug}.json").unlink(missing_ok=True)


def claim_artifact_dir(target: Path) -> None:
    """Make sure the folder can only end up holding this run's package."""
    for name in ARTIFACTS.values():
        if any((target / f"{name}{suffix}").exists() for suffix in DEPLOYED):
            message = f"{target} holds a package that was deployed: name another folder"
            raise SystemExit(message)
        for suffix in ("", ".sha256", ".gate.json"):
            (target / f"{name}{suffix}").unlink(missing_ok=True)


def deliver_artifacts(
    passes: dict[str, Path],
    every_job: list[Job],
    target: Path,
    sha: str | None,
    key: str,
) -> bool:
    """Copy the archives of a fully passed commit, with checksum and gate record."""
    earlier = {job.label: read_pass(passes[job.label], job) for job in every_job}
    missing = [label for label, entry in earlier.items() if not entry]
    if missing:
        print(f"\nno artifact: not passed for this code: {', '.join(missing)}")
        return False
    target.mkdir(parents=True, exist_ok=True)
    for job_key, name in ARTIFACTS.items():
        owners = [job for job in every_job if job.key == job_key]
        if len(owners) != 1:
            print(f"\nno artifact: {name} needs exactly one {job_key} job")
            return False
        kept = passes[owners[0].label] / job_key / name
        entry = earlier[owners[0].label] or {}
        recorded = {entry.get("artifact_sha256")}
        found = digest(kept)
        if recorded != {found}:
            print(f"\nno artifact: {kept} is not the archive that passed")
            return False
        place(kept, target / name)
        (target / f"{name}.sha256").write_text(f"{found}  {name}\n")
        gate = {"commit": sha, "code": key, "sha256": found}
        if entry.get("reused_from"):
            gate["reused_from"] = entry["reused_from"]
        (target / f"{name}.gate.json").write_text(json.dumps(gate, indent=2) + "\n")
        print(f"\nartifact: {target / name}\n  sha256 {found}")
    return True


def flaky_warnings(text: str) -> list[str]:
    """The flaky tests a step log names: the suite runner's and Playwright's."""
    found = [line.strip() for line in WARNING.findall(text)]
    for block in PLAYWRIGHT_FLAKY.findall(text):
        lines = [line.strip() for line in block.splitlines()]
        found += [f"[playwright] {line}" for line in lines if line]
    return found


def keep_flaky_logs(run: Path) -> bool:
    """A run that names a flaky test keeps its logs as long as the count does."""
    age = datetime.now() - datetime.fromtimestamp(run.stat().st_mtime)
    if age.days >= FLAKY_DAYS:
        return False
    return any(
        flaky_warnings(log.read_text(errors="replace")) for log in run.rglob("*.log")
    )


def flaky_history(warnings: list[str], sha: str) -> dict[str, int]:
    """Note this run's flaky tests; say how often each was flaky this week."""
    journal = CACHE / "flaky.log"
    now = datetime.now(UTC)
    if warnings:
        with journal.open("a") as handle:
            for text in warnings:
                handle.write(
                    f"{now.isoformat(timespec='seconds')}\t{sha[:12]}\t{text}\n"
                )
    counts = dict.fromkeys(warnings, 0)
    for line in journal.read_text().splitlines() if journal.is_file() else []:
        stamp, _, text = line.split("\t", 2)
        recent = (now - datetime.fromisoformat(stamp)).days < FLAKY_DAYS
        if recent and text in counts:
            counts[text] += 1
    return counts


# Worktree and run ------------------------------------------------------------


def snapshot(git: list[str]) -> str:
    """A commit of the working tree as it is, untracked files included.

    No branch, index or file of the checkout changes: the commit is built from
    a temporary index and stays unreferenced.
    """
    head = output([*git, "rev-parse", "HEAD"])
    with tempfile.TemporaryDirectory() as scratch:
        index = Path(scratch) / "index"
        # Start from the checkout's own index, which knows what is unchanged.
        current = [*git, "rev-parse", "--path-format=absolute", "--git-path", "index"]
        shutil.copy2(output(current), index)
        env = os.environ | {"GIT_INDEX_FILE": str(index)}
        output([*git, "add", "--all", "--", ":/"], env=env)
        # A dependency folder linked from another checkout is not source; a
        # directory pattern in .gitignore does not match the link itself.
        links = {
            line.split("\t", 1)[1]
            for line in output(
                [*git, "diff", "--cached", "--raw", "HEAD"], env=env
            ).splitlines()
            if line.split()[1] == "120000" and line.split()[4].startswith("A")
        }
        for link in sorted(links):
            output([*git, "rm", "--cached", "--quiet", "--", f":/{link}"], env=env)
        tree = output([*git, "write-tree"], env=env)
    if tree == output([*git, "rev-parse", "HEAD^{tree}"]):
        return head
    message = "Working tree snapshot for the local quality run"
    return output([*git, "commit-tree", tree, "-p", head, "-m", message])


def remove_worktree(path: Path) -> None:
    remove = ["git", "-C", str(REPO), "worktree", "remove", "--force", str(path)]
    if subprocess.run(remove, capture_output=True, check=False).returncode:
        shutil.rmtree(path, ignore_errors=True)
        subprocess.run(["git", "-C", str(REPO), "worktree", "prune"], check=False)


@contextlib.contextmanager
def exclusive_run(wait: bool) -> Generator[None]:
    CACHE.mkdir(parents=True, exist_ok=True)
    with (CACHE / "lock").open("w") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            if not wait:
                message = "another local quality run is in progress (--wait queues)"
                raise SystemExit(message) from None
            print("waiting for another local quality run to finish...", flush=True)
            fcntl.flock(lock, fcntl.LOCK_EX)
        yield


def run_lane(
    jobs: list[Job],
    worktree: Path,
    log_root: Path,
    sha: str,
    passes: dict[str, Path],
    prefix: bool,
    yields: bool,
    full: bool,
    git: list[str],
) -> dict[str, Outcome]:
    outcomes: dict[str, Outcome] = {}
    for job in jobs:
        temp = lane_temp(job.slug)
        shutil.rmtree(temp, ignore_errors=True)
        (temp / "tmp").mkdir(parents=True)
        log_dir = log_root / job.slug
        log_dir.mkdir(parents=True)
        inherited = {
            name: value
            for name, value in os.environ.items()
            if not name.startswith(SHAPING)
        }
        env = inherited | {
            "CI": "true",
            "RUNNER_TEMP": str(temp),
            "TMPDIR": str(temp / "tmp"),
            "GITHUB_WORKSPACE": str(worktree),
            "GITHUB_ENV": str(temp / "github_env"),
            "GITHUB_PATH": str(temp / "github_path"),
        }
        label = f"[{job.key}] " if prefix else ""
        ctx = Context(worktree, temp, log_dir, env, label, yields)
        ctx.env_file.write_text("")
        ctx.path_file.write_text("")
        kept = passes[job.label]
        try:
            ctx.reuse = None if full else find_reuse(git, job, sha)
            if ctx.reuse:
                say(label, describe(ctx.reuse))
            # Each job starts from a pristine checkout, as on a runner.
            output(["git", "-C", str(worktree), "reset", "--hard", "--quiet"])
            output(["git", "-C", str(worktree), "clean", "-ffdxq"])
            outcome = run_job(job, ctx, sha)
            if outcome.result == "passed":
                record_pass(kept, job, sha, worktree, ctx.reuse)
            else:
                withdraw_pass(kept, job)
            finished = "interrupted" not in outcome.failed_steps
            if outcome.result != "skipped" and finished:
                record_run(job, sha, outcome, ctx.reuse)
            if ctx.reuse:
                outcome.note = f"reused work of {ctx.reuse.base[:12]}"
            outcomes[job.label] = outcome
        except (StepError, OSError) as reason:
            withdraw_pass(kept, job)
            outcomes[job.label] = Outcome("failed", [str(reason)])
        finally:
            for container in ctx.containers:
                subprocess.run(
                    ["docker", "rm", "--force", container],
                    capture_output=True,
                    check=False,
                )
    return outcomes


def interrupt(_number: int, _frame: object) -> None:
    """A termination signal ends the run the way Ctrl-C does."""
    raise KeyboardInterrupt


def run_lanes(
    todo: list[Job],
    git: list[str],
    sha: str,
    key: str,
    passes: dict[str, Path],
    options: argparse.Namespace,
    results: dict[str, Outcome],
) -> None:
    """Run the jobs, each lane in its own worktree. The caller holds the lock."""
    # The longest job has a lane to itself; the short ones share the other.
    longest = max(todo, key=lambda job: job.budget)
    lanes = [[job for job in todo if job is longest]]
    lanes.append([job for job in todo if job is not longest])
    if options.serial:
        lanes = [todo]
    lanes = [lane for lane in lanes if lane]

    worktrees = CACHE / "worktrees"
    worktrees.mkdir(parents=True, exist_ok=True)
    for stale in sorted(worktrees.glob("*")):
        print(f"removing the worktree of an earlier run: {stale}")
        remove_worktree(stale)
    stamp = datetime.now().strftime("%Y%m%d-%H%M%S")
    log_root = CACHE / "logs" / stamp
    # Two runs may start within a second (a gate checking itself does).
    for n in itertools.count(1):
        if not log_root.exists():
            break
        log_root = CACHE / "logs" / f"{stamp}-{n}"
    trees = [worktrees / f"{stamp}-{sha[:12]}-{n}" for n in range(len(lanes))]
    for tree in trees:
        output([*git, "worktree", "add", "--detach", str(tree), sha])
    print(f"checking {sha[:12]} (code {key[:12]}); logs: {log_root}")
    try:
        with ThreadPoolExecutor(len(lanes)) as pool:
            # The first lane is the long one; the other gives way to it.
            futures = [
                pool.submit(
                    run_lane,
                    lane,
                    tree,
                    log_root,
                    sha,
                    passes,
                    len(lanes) > 1,
                    n > 0,
                    options.full or options.force,
                    git,
                )
                for n, (lane, tree) in enumerate(zip(lanes, trees, strict=True))
            ]
            try:
                for future in futures:
                    results.update(future.result())
            except KeyboardInterrupt:
                stop_everything()
                raise
    finally:
        failed = {label for label, o in results.items() if o.result == "failed"}
        for lane, tree in zip(lanes, trees, strict=True):
            unfinished = any(job.label not in results for job in lane)
            broken = unfinished or any(job.label in failed for job in lane)
            if (options.keep or broken) and tree.exists():
                print(f"\nworktree kept: {tree}")
            else:
                remove_worktree(tree)
        shutil.rmtree(CACHE / "temp", ignore_errors=True)
        for old in sorted((CACHE / "logs").glob("*"))[:-LOG_RUNS_KEPT]:
            # The first failure of a flaky test is in its run's logs: keep them.
            if not keep_flaky_logs(old):
                shutil.rmtree(old, ignore_errors=True)
        kept = sorted(
            (CACHE / "passed").glob("*"), key=lambda path: path.stat().st_mtime
        )
        in_use = set(passes.values())
        for old in kept[:-PASSES_KEPT]:
            if old not in in_use:
                shutil.rmtree(old, ignore_errors=True)


def run_fresh_site(package: Path, wait: bool) -> int:
    """Install the plugin ZIP on an empty WordPress with MariaDB, then MySQL."""
    log = CACHE / "logs" / f"{datetime.now().strftime('%Y%m%d-%H%M%S')}-fresh-site.log"
    log.parent.mkdir(parents=True, exist_ok=True)
    command = [
        sys.executable,
        str(REPO / "tests" / "fresh-site" / "run.py"),
        "--package",
        str(package),
    ]
    with exclusive_run(wait), log.open("w") as sink:
        process = subprocess.Popen(
            command,
            cwd=REPO,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
        )
        for line in process.stdout or []:
            print(line, end="", flush=True)
            sink.write(line)
        code = process.wait()
    print(f"log: {log}")
    return code


def main() -> int:
    parser = argparse.ArgumentParser(description=(__doc__ or "").split("\n\n")[0])
    parser.add_argument("--job", action="append", default=[], help="job id; repeatable")
    parser.add_argument("--php", action="append", default=[], help="PHP matrix value")
    parser.add_argument("--ref", default="HEAD", help="commit to check (default HEAD)")
    parser.add_argument(
        "--working-tree",
        action="store_true",
        help="check the working tree as it is, untracked files included",
    )
    parser.add_argument(
        "--wait", action="store_true", help="queue behind a running gate"
    )
    parser.add_argument("--serial", action="store_true", help="one job after another")
    parser.add_argument(
        "--force",
        action="store_true",
        help="run jobs that already passed for this code, reusing nothing",
    )
    parser.add_argument(
        "--full",
        action="store_true",
        help="run every command, even after a change to tests only",
    )
    parser.add_argument(
        "--artifact-dir",
        type=Path,
        help="copy the verified plugin archive here once every job has passed",
    )
    parser.add_argument("--keep", action="store_true", help="keep the worktrees")
    parser.add_argument(
        "--package",
        type=Path,
        help="fresh-site job: the finished plugin ZIP to install",
    )
    args = parser.parse_args()
    signal.signal(signal.SIGTERM, interrupt)
    if "fresh-site" in args.job or args.package is not None:
        if args.job != ["fresh-site"] or args.package is None:
            raise SystemExit(
                "fresh-site runs alone and needs --package <iarf-network.zip>"
            )
        return run_fresh_site(args.package, args.wait)

    git = ["git", "-C", str(REPO)]
    if args.working_tree:
        sha = snapshot(git)
    else:
        sha = output(
            [*git, "rev-parse", "--verify", f"{args.ref or 'HEAD'}^{{commit}}"]
        )
    # The checks are those of the commit being checked.
    workflow = output([*git, "show", f"{sha}:{WORKFLOW}"])
    every_job = load_jobs(workflow, [], [])
    jobs = load_jobs(workflow, args.job, args.php)
    key = code_key(git, sha)
    passes = pass_dirs(git, sha, every_job)
    if args.artifact_dir:
        # A run that fails must not leave an earlier package where its own would be.
        claim_artifact_dir(args.artifact_dir)
    results: dict[str, Outcome] = {}
    started = time.monotonic()

    def pending() -> list[Job]:
        todo: list[Job] = []
        for job in jobs:
            earlier = None if args.force else read_pass(passes[job.label], job)
            if earlier:
                note = f"what it reads passed at {earlier['commit'][:12]}"
                results[job.label] = Outcome("passed", note=note)
            else:
                todo.append(job)
        return todo

    # Nothing to run touches nothing: a second gate may be at work in the cache.
    if pending():
        with exclusive_run(args.wait):
            # A run that waited may find its work done by the one it waited for.
            todo = pending()
            if todo:
                run_lanes(todo, git, sha, key, passes, args, results)
    for folder in set(passes.values()):
        if folder.is_dir():
            # The passes used last are the ones kept.
            os.utime(folder)

    minutes = (time.monotonic() - started) / 60
    print(f"\nSummary for {sha[:12]} ({minutes:.0f} min):")
    for job in jobs:
        outcome = results.get(job.label, Outcome("not run"))
        detail = "; ".join(outcome.failed_steps) or outcome.note
        print(f"  {outcome.result:8s} {job.label}" + (f": {detail}" if detail else ""))
    flaky = [text for outcome in results.values() for text in outcome.warnings]
    if flaky:
        print("Warnings (a browser test failed once and then passed on a second run):")
        for text, count in flaky_history(flaky, sha).items():
            often = f" [flaky {count} times in {FLAKY_DAYS} days]" if count > 1 else ""
            print(f"  {text}{often}")
    # A job this machine could not run has not passed either.
    passed = all(
        results.get(job.label, Outcome("not run")).result == "passed" for job in jobs
    )
    if not args.artifact_dir:
        return 0 if passed else 1
    commit = None if args.working_tree else sha
    if passed and deliver_artifacts(passes, every_job, args.artifact_dir, commit, key):
        return 0
    # Another run may have delivered there while this one waited or ran.
    claim_artifact_dir(args.artifact_dir)
    return 1


if __name__ == "__main__":
    try:
        sys.exit(main())
    except KeyboardInterrupt:
        sys.exit(130)
