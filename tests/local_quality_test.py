#!/usr/bin/env python3
"""The local gate reuses an earlier run's work only where no changed test reaches.

The unit tests check the rule (scripts/local-quality.py, plan_reuse). The
end-to-end test runs the real gate and the real suite runner on a small
repository with the Network's layout: a failed run, a test-only fix that reruns
only what it must and still builds and delivers the package, and changes that
must run more.
"""

from __future__ import annotations

import hashlib
import importlib.util
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from types import ModuleType, SimpleNamespace
from typing import Any, ClassVar
from unittest import mock

ROOT = Path(__file__).resolve().parent.parent
GIT_ENV = {
    "GIT_AUTHOR_NAME": "Test",
    "GIT_AUTHOR_EMAIL": "test@example.org",
    "GIT_COMMITTER_NAME": "Test",
    "GIT_COMMITTER_EMAIL": "test@example.org",
    "GIT_CONFIG_GLOBAL": os.devnull,
    "GIT_CONFIG_SYSTEM": os.devnull,
}


def load_gate() -> ModuleType:
    spec = importlib.util.spec_from_file_location(
        "local_quality", ROOT / "scripts" / "local-quality.py"
    )
    if not spec or not spec.loader:
        raise ImportError("scripts/local-quality.py cannot be loaded")
    module = importlib.util.module_from_spec(spec)
    # Its dataclasses look themselves up by module name.
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


gate = load_gate()


def write(path: Path, text: str) -> Path:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text)
    return path


class RuleTest(unittest.TestCase):
    """What may read a changed test, and which commands that leaves to rerun."""

    texts: ClassVar[dict[str, str]] = {
        "frontend/tests/a.test.mjs": "import './helpers/shared.mjs';\n",
        "frontend/tests/b.test.ts": "import { x } from './helpers/deep';\n",
        "frontend/tests/helpers/deep.ts": "export * from './shared.mjs';\n",
        "frontend/tests/helpers/shared.mjs": "export const x = 1;\n",
        "frontend/tests/c.test.mjs": "readFileSync('e2e/harness/page.html');\n",
        "frontend/tests/d.test.mjs": "const all = readdirSync('tests');\n",
        "frontend/tests/e.test.mjs": "test('e', () => {});\n",
        "frontend/tests/f.test.mjs": "const page = `${'page'}.html`;\n",
        "frontend/e2e/harness/page.html": "<script src='./page.tsx'></script>\n",
        "frontend/e2e/harness/page.tsx": "export {};\n",
    }
    files: ClassVar[set[str]] = {*texts, "frontend/package.json", "frontend/src/app.ts"}
    folders: ClassVar[set[str]] = gate.folders_of(files)

    def plan(
        self,
        changed: list[str],
        results: dict[str, str],
        steps: dict[str, str] | None = None,
    ) -> Any:
        record = {
            "commit": "a" * 40,
            "steps": steps or {},
            "suites": {
                "03 Tests": {
                    "root": "frontend",
                    "commands": [
                        {"command": command, "result": result}
                        for command, result in results.items()
                    ],
                }
            },
        }
        scopes = {"05 Browser": "frontend/e2e/"}
        return gate.plan_reuse(record, changed, self.texts, self.files, scopes)

    def test_an_import_reaches_the_tests_that_use_it_however_deep(self) -> None:
        hit = gate.affected(self.texts, ["frontend/tests/helpers/shared.mjs"])
        self.assertIn("frontend/tests/a.test.mjs", hit)
        self.assertIn("frontend/tests/b.test.ts", hit)
        self.assertNotIn("frontend/tests/e.test.mjs", hit)

    def test_a_name_reaches_code_that_reads_the_file(self) -> None:
        hit = gate.affected(self.texts, ["frontend/e2e/harness/page.html"])
        self.assertIn("frontend/tests/c.test.mjs", hit)
        # Named without its extension: may build the name, so it counts.
        self.assertIn("frontend/tests/f.test.mjs", hit)

    def test_code_that_lists_folders_counts_as_reading_every_change(self) -> None:
        hit = gate.affected(self.texts, ["frontend/tests/e.test.mjs"])
        self.assertIn("frontend/tests/d.test.mjs", hit)
        self.assertEqual(gate.affected(self.texts, []), set())

    def test_only_file_runners_with_plain_files_can_be_reused(self) -> None:
        def files(command: str) -> list[str] | None:
            result: list[str] | None = gate.command_files(
                command, "frontend", self.files, self.folders
            )
            return result

        self.assertEqual(
            files("node --experimental-strip-types --test tests/b.test.ts"),
            ["frontend/tests/b.test.ts"],
        )
        self.assertEqual(
            files("IARF_X=1 node --test tests/a.test.mjs tests/e.test.mjs"),
            ["frontend/tests/a.test.mjs", "frontend/tests/e.test.mjs"],
        )
        for command in (
            "eslint . --max-warnings 0",
            "playwright test --config e2e/playwright.config.ts",
            "node --test tests",
            "node --test tests/*.test.mjs",
            "cd .. && node frontend/tests/e.test.mjs",
            "node --test tests/missing.test.mjs",
            "node --test $FILE",
        ):
            self.assertIsNone(files(command), command)

    def test_a_test_only_fix_reruns_what_it_reaches_and_what_failed(self) -> None:
        reuse = self.plan(
            ["frontend/tests/helpers/shared.mjs"],
            {
                "node --test tests/a.test.mjs": "passed",
                "node --test tests/b.test.ts": "passed",
                "node --test tests/c.test.mjs": "failed",
                "node --test tests/d.test.mjs": "passed",
                "node --test tests/e.test.mjs": "passed",
                "node --test tests/f.test.mjs": "flaky",
                "node --test tests/c.test.mjs tests/e.test.mjs": "reused",
                "eslint .": "passed",
            },
            {"05 Browser": "passed", "06 Build": "passed"},
        )
        self.assertEqual(
            reuse.commands["03 Tests"],
            [
                "node --test tests/e.test.mjs",
                "node --test tests/c.test.mjs tests/e.test.mjs",
            ],
        )
        self.assertEqual(reuse.total, 8)
        # The browser step reads e2e/ only; a step not in the scopes never skips.
        self.assertEqual(reuse.steps, {"05 Browser"})

    def test_a_change_under_a_steps_folder_reruns_that_step(self) -> None:
        reuse = self.plan(
            ["frontend/e2e/harness/page.tsx"],
            {"node --test tests/e.test.mjs": "passed"},
            {"05 Browser": "passed"},
        )
        self.assertEqual(reuse.steps, set())
        self.assertEqual(reuse.commands["03 Tests"], ["node --test tests/e.test.mjs"])
        failed = self.plan([], {}, {"05 Browser": "failed"})
        self.assertEqual(failed.steps, set())


def git(repo: Path, *args: str) -> str:
    result = subprocess.run(
        ["git", "-C", str(repo), *args],
        capture_output=True,
        text=True,
        check=True,
        env=os.environ | GIT_ENV,
    )
    return result.stdout.strip()


WORKFLOW = """
name: Quality
on: push
jobs:
  socket:
    name: Socket
    runs-on: ubuntu-latest
    timeout-minutes: 2
    defaults:
      run:
        working-directory: socket-server
    steps:
      - uses: actions/checkout@v4
      - run: node check.cjs
  frontend:
    name: Frontend
    runs-on: ubuntu-latest
    timeout-minutes: 5
    defaults:
      run:
        working-directory: frontend
    steps:
      - uses: actions/checkout@v4
      - name: Build
        id: build
        run: node build.cjs
      - name: Run tests
        if: ${{ !cancelled() && steps.build.outcome == 'success' }}
        run: node scripts/run-suite.mjs test
      - name: Browser
        if: ${{ !cancelled() && steps.build.outcome == 'success' }}
        run: npm run test:e2e:reliability
      - name: Archive
        id: archive
        if: ${{ !cancelled() && steps.build.outcome == 'success' }}
        run: node build-zip.js
"""

# Each command notes that it ran, then does its check.
RAN = "require('node:fs').appendFileSync(process.env.LQ_RAN, '{name}\\n');\n"


class PrivateNetworkTest(unittest.TestCase):
    """A container that starts elsewhere must not break a page being tested."""

    def test_the_workflows_browser_steps_are_shut_in_and_its_downloads_are_not(
        self,
    ) -> None:
        jobs = gate.load_jobs((ROOT / gate.WORKFLOW).read_text(), ["frontend"], [])
        shut_in = [
            step["name"]
            for step in jobs[0].spec["steps"]
            if gate.BROWSER_STEP.fullmatch(" ".join(str(step.get("run", "")).split()))
        ]
        for name in (
            "Run frontend tests",
            "Check production loading, performance, calendar layout and task links",
            "Check deterministic workspace and sidebar browser behavior",
            "Check recording playback in Chromium and Firefox",
        ):
            self.assertIn(name, shut_in)
        for name in ("Install frontend dependencies", "Install Playwright browsers"):
            self.assertNotIn(name, shut_in)

    def test_no_network_of_this_machine_is_seen_from_inside_by_the_same_user(
        self,
    ) -> None:
        prefix = gate.private_network()
        if not prefix:
            self.skipTest("this machine refuses network namespaces")
        seen = subprocess.run(
            [*prefix, "sh", "-c", "ls /proc/self/net/dev_snmp6; id -u"],
            capture_output=True,
            text=True,
            check=True,
        ).stdout.split()
        self.assertEqual(sorted(seen), sorted(["card0", "lo", str(os.getuid())]))


class FlakyTest(unittest.TestCase):
    """A flaky test is named, and the logs of its first failure are kept."""

    PLAYWRIGHT = (
        "[161/160] [chromium] \u203a e2e/tests/translations.spec.ts:643:5"
        " \u203a a post refused\n"
        "  1 flaky\n"
        "    [chromium] \u203a e2e/tests/translation-draft.spec.ts:1293:5"
        " \u203a language preparation (desktop) \n"
        "  159 passed (4.9m)\n"
    )

    def test_suite_runner_and_playwright_flakes_are_named(self) -> None:
        runner = "::warning title=Flaky test::[test:a] node --test tests/a.test.mjs\n"
        text = runner + self.PLAYWRIGHT
        self.assertEqual(
            gate.flaky_warnings(text),
            [
                "[test:a] node --test tests/a.test.mjs",
                "[playwright] [chromium] \u203a"
                " e2e/tests/translation-draft.spec.ts:1293:5"
                " \u203a language preparation (desktop)",
            ],
        )

    def test_a_clean_summary_names_nothing(self) -> None:
        self.assertEqual(gate.flaky_warnings("  160 passed (4.1m)\n"), [])

    def test_only_a_recent_run_with_a_flake_keeps_its_logs(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            flaky = Path(temp) / "flaky"
            clean = Path(temp) / "clean"
            write(flaky / "frontend/14-e2e.log", self.PLAYWRIGHT)
            write(clean / "frontend/14-e2e.log", "  160 passed\n")
            self.assertTrue(gate.keep_flaky_logs(flaky))
            self.assertFalse(gate.keep_flaky_logs(clean))
            old = (gate.FLAKY_DAYS + 1) * 86400
            os.utime(flaky, (flaky.stat().st_atime - old, flaky.stat().st_mtime - old))
            self.assertFalse(gate.keep_flaky_logs(flaky))


class PhpFloorTest(unittest.TestCase):
    """The PHP floor runs in an image named like the others, and reaches the cache."""

    def setUp(self) -> None:
        self.temp = Path(tempfile.mkdtemp(prefix="local-quality-floor-"))
        self.addCleanup(shutil.rmtree, self.temp, ignore_errors=True)
        self.ctx = SimpleNamespace(
            temp=self.temp, yields=False, containers=[], env={"PATH": ""}
        )

    def test_the_floor_names_its_image_by_version_like_the_others(self) -> None:
        self.assertEqual(gate.PHP_IMAGES["8.3"], "wordpress:7.2-php8.3-apache")
        self.assertEqual(gate.PHP_IMAGES["8.2"], "wordpress:7.1.3-php8.2-apache")

    def test_a_missing_floor_image_is_reported_with_its_pull_command(self) -> None:
        missing = subprocess.CompletedProcess([], 1)
        with (
            mock.patch.object(gate.shutil, "which", return_value="/usr/bin/docker"),
            mock.patch.object(gate.subprocess, "run", return_value=missing),
            self.assertRaises(gate.Unavailable) as raised,
        ):
            gate.start_php_container("8.3", self.ctx)
        self.assertIn("docker pull wordpress:7.2-php8.3-apache", str(raised.exception))

    def test_the_container_mounts_its_cache_at_the_same_path(self) -> None:
        calls: list[list[str]] = []

        def record(argv: list[str]) -> str:
            calls.append(argv)
            return "container"

        present = subprocess.CompletedProcess([], 0)
        with (
            mock.patch.object(gate.shutil, "which", return_value="/usr/bin/docker"),
            mock.patch.object(gate.subprocess, "run", return_value=present),
            mock.patch.object(gate, "output", side_effect=record),
        ):
            gate.start_php_container("8.3", self.ctx)
        (run,) = [argv for argv in calls if argv[:2] == ["docker", "run"]]
        self.assertEqual(run[run.index("--volume") + 1], f"{gate.CACHE}:{gate.CACHE}")


class LaneTempTest(unittest.TestCase):
    def test_each_lane_keeps_its_temporary_files_under_the_mounted_cache(self) -> None:
        temp = gate.lane_temp("library-core")
        self.assertTrue(temp.is_relative_to(gate.CACHE))
        self.assertEqual(temp.name, "library-core")


class WordPressCoreJobTest(unittest.TestCase):
    """The Library and core job, and the frontend job, fetch what their tests read."""

    FETCH = "Fetch the WordPress core the PHP tests use"

    def setUp(self) -> None:
        self.workflow = (ROOT / gate.WORKFLOW).read_text()

    def test_the_library_and_core_job_fetches_core_before_the_core_tests(self) -> None:
        (job,) = gate.load_jobs(self.workflow, ["library-core"], [])
        names = [step.get("name", "") for step in job.spec["steps"]]
        self.assertLess(
            names.index(self.FETCH),
            names.index(
                "Exercise the LMS page and activity tests that need WordPress core"
            ),
        )
        self.assertLess(
            names.index("Check out the Free Library at the pinned commit"),
            names.index(self.FETCH),
        )

    def test_the_frontend_job_fetches_core_before_its_tests(self) -> None:
        (job,) = gate.load_jobs(self.workflow, ["frontend"], [])
        names = [step.get("name", "") for step in job.spec["steps"]]
        self.assertLess(names.index(self.FETCH), names.index("Run frontend tests"))

    def test_the_floor_and_the_library_and_core_jobs_load_in_a_full_run(self) -> None:
        keys = {job.key for job in gate.load_jobs(self.workflow, [], [])}
        self.assertTrue({"php-floor", "library-core", "php", "frontend"} <= keys)

    def test_the_fetches_are_not_browser_steps_so_they_keep_the_network(self) -> None:
        checked = []
        for key in ("frontend", "library-core"):
            (job,) = gate.load_jobs(self.workflow, [key], [])
            for step in job.spec["steps"]:
                run = " ".join(str(step.get("run", "")).split())
                if "fetch-" in run:
                    checked.append(run)
                    self.assertIsNone(gate.BROWSER_STEP.fullmatch(run), run)
        self.assertEqual(len(checked), 3, checked)


class GateTest(unittest.TestCase):
    """The real gate and suite runner, on a small repository."""

    def setUp(self) -> None:
        self.scratch = Path(tempfile.mkdtemp(prefix="local-quality-test-"))
        self.addCleanup(shutil.rmtree, self.scratch, ignore_errors=True)
        self.repo = self.scratch / "repo"
        self.ran = self.scratch / "ran.log"
        repo = self.repo
        write(repo / ".github/workflows/quality.yml", WORKFLOW)
        (repo / "frontend/scripts").mkdir(parents=True)
        (repo / "scripts").mkdir()
        for script in ("scripts/local-quality.py", "frontend/scripts/run-suite.mjs"):
            shutil.copy(ROOT / script, repo / script)
        scripts = {
            "test": " && ".join(
                f"node --test tests/{name}.test.cjs" for name in ("a", "b", "c")
            ),
            "test:e2e:reliability": "node e2e/check.cjs",
        }
        write(repo / "frontend/package.json", json.dumps({"scripts": scripts}))
        self.note(repo / "socket-server/check.cjs", "socket")
        self.note(repo / "frontend/build.cjs", "build")
        write(
            repo / "frontend/build-zip.js",
            RAN.format(name="zip")
            + "const { readFileSync, writeFileSync } = require('node:fs');\n"
            "writeFileSync('../iarf-network.zip', readFileSync('build.cjs'));\n",
        )
        write(repo / "frontend/src/app.js", "export const app = 1;\n")
        self.note(repo / "frontend/tests/a.test.cjs", "a")
        stale = "throw new Error('out of date');\n"
        self.note(repo / "frontend/tests/b.test.cjs", "b", stale)
        self.note(
            repo / "frontend/tests/c.test.cjs",
            "c",
            "require('./helpers/shared.cjs');\n",
        )
        write(repo / "frontend/tests/helpers/shared.cjs", "module.exports = 1;\n")
        self.note(repo / "frontend/e2e/check.cjs", "e2e")
        write(repo / "frontend/e2e/harness/page.html", "<p>page</p>\n")
        git(repo, "init", "--quiet", "--initial-branch=main")
        self.commit("Start")

    def note(self, path: Path, name: str, body: str = "") -> None:
        write(path, RAN.format(name=name) + body)

    def commit(self, message: str) -> str:
        git(self.repo, "add", "--all")
        git(self.repo, "commit", "--quiet", "-m", message)
        return git(self.repo, "rev-parse", "HEAD")

    def run_gate(self, *args: str) -> tuple[int, list[str], str]:
        self.ran.write_text("")
        result = subprocess.run(
            [sys.executable, str(self.repo / "scripts/local-quality.py"), *args],
            cwd=self.repo,
            capture_output=True,
            text=True,
            check=False,
            env=os.environ
            | GIT_ENV
            | {"XDG_CACHE_HOME": str(self.scratch / "cache"), "LQ_RAN": str(self.ran)},
        )
        return (
            result.returncode,
            sorted(self.ran.read_text().split()),
            result.stdout + result.stderr,
        )

    def test_a_test_only_fix_reruns_little_and_delivers_a_package(self) -> None:
        code, ran, out = self.run_gate()
        self.assertEqual(code, 1, out)
        self.assertEqual(ran, ["a", "b", "build", "c", "e2e", "socket", "zip"], out)

        self.note(self.repo / "frontend/tests/b.test.cjs", "b")
        fixed = self.commit("Fix test b")
        candidate = self.scratch / "candidate"
        code, ran, out = self.run_gate("--artifact-dir", str(candidate))
        self.assertEqual(code, 0, out)
        # The fixed test runs; a and c passed and read no change; the browser
        # step reads e2e/ only; the socket job reads no frontend test. The
        # package is built and archived again.
        self.assertEqual(ran, ["b", "build", "zip"], out)
        self.assertIn("reusing", out)
        record = json.loads((candidate / "iarf-network.zip.gate.json").read_text())
        self.assertEqual(record["commit"], fixed)
        self.assertEqual(record["reused_from"], git(self.repo, "rev-parse", "HEAD~1"))
        archive = (candidate / "iarf-network.zip").read_bytes()
        self.assertEqual(record["sha256"], hashlib.sha256(archive).hexdigest())

        # A helper reaches the test that imports it, even through earlier reuse.
        write(self.repo / "frontend/tests/helpers/shared.cjs", "module.exports = 2;\n")
        self.commit("Change the helper")
        code, ran, out = self.run_gate()
        self.assertEqual((code, ran), (0, ["build", "c", "zip"]), out)

        # A change in e2e/ reruns the browser step.
        write(self.repo / "frontend/e2e/harness/page.html", "<p>other</p>\n")
        self.commit("Change the harness")
        code, ran, out = self.run_gate()
        self.assertEqual((code, ran), (0, ["build", "e2e", "zip"]), out)

        # --full reuses nothing; the socket job's pass still stands.
        write(self.repo / "frontend/tests/helpers/shared.cjs", "module.exports = 3;\n")
        self.commit("Change the helper again")
        code, ran, out = self.run_gate("--full")
        self.assertEqual((code, ran), (0, ["a", "b", "build", "c", "e2e", "zip"]), out)

        # Product code changed: every job runs in full.
        write(self.repo / "frontend/src/app.js", "export const app = 2;\n")
        self.commit("Change the app")
        code, ran, out = self.run_gate()
        self.assertEqual(
            (code, ran), (0, ["a", "b", "build", "c", "e2e", "socket", "zip"]), out
        )


if __name__ == "__main__":
    unittest.main()
