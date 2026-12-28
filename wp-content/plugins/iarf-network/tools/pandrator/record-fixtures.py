#!/usr/bin/env python3
"""Record Pandrator call-shape fixtures for the Network's Pandrator tests (TR-63a1).

Drives a running local Pandrator 0.17.0 through its HTTP API exactly as the
Network client does (design section 7: P1, P2, S1 to S4, P8 to P13), plus the
error responses the client's failure classification needs. The branch's
Polish translation is produced without a model: a passive dispatch run is
created, its batch claimed, and fixed Polish text submitted as an agent
would through the API.

Setup (see README.md beside this script): initialise a disposable Pandrator
data directory, run `serve` and `worker` from it, then run this script. The
script makes its own API token (app.read, app.write, app.run only) through
the Pandrator CLI, generates a short recording with ffmpeg, and writes one
JSON fixture per recorded call under tests/fixtures/pandrator/. Request and
response headers are saved without secret values, and the data directory's
absolute path is replaced by "<data-dir>" where Pandrator echoes it.

Two responses are not Pandrator's own and are written by hand, marked as
such inside the fixture: a tunnel's 502 and a Cloudflare Access 401. The
503 `starting` response is produced by Pandrator's own StartupGate code
(the gate that answers while the app is being prepared), invoked in this
process from the Pandrator source tree given by --pandrator-source.
"""

from __future__ import annotations

import argparse
import hashlib
import io
import json
import mimetypes
import os
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid
from pathlib import Path

SOURCE_CUES = [
    (500, 2000, "Hello from the source."),
    (3000, 5000, "A second source line."),
    (6000, 8000, "The third source line."),
    (8500, 9000, "The fourth source line."),
]
POLISH = [
    "Witaj ze źródła.",
    "Druga linijka źródłowa.",
    "Trzecia linijka źródłowa.",
    "Czwarta linijka źródłowa.",
]
PERSON = {
    "system": "iarf-network",
    "subject": "wp-user:123",
    "name": "Gudrun",
    "written_as": "person",
    "accepted_by": None,
    "worker": None,
}
SECRET_HEADERS = {"authorization", "cf-access-client-id", "cf-access-client-secret", "cookie"}


def scrub(value, replacements):
    if isinstance(value, str):
        for old, new in replacements:
            if old:
                value = value.replace(old, new)
        return value
    if isinstance(value, list):
        return [scrub(item, replacements) for item in value]
    if isinstance(value, dict):
        return {key: scrub(item, replacements) for key, item in value.items()}
    return value


def clean_headers(headers):
    cleaned = {}
    for key, value in (headers or {}).items():
        lowered = key.lower()
        if lowered in SECRET_HEADERS:
            cleaned[key] = "<redacted>"
        elif lowered in {"date", "set-cookie"}:
            continue
        else:
            cleaned[key] = value
    return cleaned


class Recorder:
    def __init__(self, base_url, token, out_dir, replacements):
        self.base_url = base_url.rstrip("/")
        self.token = token
        self.out_dir = Path(out_dir)
        self.replacements = replacements
        self.names = []

    def call(self, method, path, body=None, headers=None, token=None, raw=False):
        data = None
        request_headers = {"Authorization": f"Bearer {token or self.token}"}
        if isinstance(body, (dict, list)):
            data = json.dumps(body, ensure_ascii=False).encode("utf-8")
            request_headers["Content-Type"] = "application/json"
            request_headers["Accept"] = "application/json"
        elif body is not None:
            data = body if isinstance(body, bytes) else str(body).encode("utf-8")
        request_headers.update(headers or {})
        request = urllib.request.Request(
            self.base_url + path, method=method, data=data, headers=request_headers
        )
        try:
            with urllib.request.urlopen(request) as response:
                status = response.status
                response_headers = dict(response.headers)
                payload = response.read()
        except urllib.error.HTTPError as error:
            status = error.code
            response_headers = dict(error.headers or {})
            payload = error.read()
        if raw:
            decoded = payload.decode("utf-8", "replace")
        else:
            try:
                decoded = json.loads(payload or b"{}")
            except (UnicodeDecodeError, json.JSONDecodeError):
                decoded = payload.decode("utf-8", "replace")
        return status, decoded, response_headers, request_headers

    def record(self, name, method, path, body=None, headers=None, token=None, raw=False, note=None):
        status, decoded, response_headers, request_headers = self.call(
            method, path, body=body, headers=headers, token=token, raw=raw
        )
        fixture = {
            "name": name,
            "recorded_from": "Pandrator 0.17.0 (local disposable instance, see tools/pandrator/README.md)",
            "request": {
                "method": method,
                "path": path,
                "headers": clean_headers(request_headers),
                "body": body,
            },
            "response": {
                "status": status,
                "headers": clean_headers(response_headers),
                "body": decoded,
            },
        }
        if note:
            fixture["note"] = note
        fixture = scrub(fixture, self.replacements)
        target = self.out_dir / f"{name}.json"
        target.write_text(json.dumps(fixture, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        self.names.append(name)
        print(f"recorded {name}: {method} {path} -> {status}")
        return status, decoded

    def must(self, method, path, body=None, headers=None):
        status, decoded, _, _ = self.call(method, path, body=body, headers=headers)
        if status >= 300:
            raise SystemExit(f"{method} {path} failed with {status}: {json.dumps(decoded)[:800]}")
        return decoded


def make_token(python, source, data_dir, label, scopes):
    env = dict(os.environ)
    env["PYTHONPATH"] = str(source) + (os.pathsep + env["PYTHONPATH"] if env.get("PYTHONPATH") else "")
    command = [
        python, "-m", "pandrator", "--data-dir", str(data_dir), "--json",
        "auth", "token", "create", "--label", label,
    ]
    for scope in scopes:
        command += ["--scope", scope]
    result = subprocess.run(command, capture_output=True, text=True, env=env, check=False)
    if result.returncode != 0:
        raise SystemExit(f"token creation failed: {result.stderr[-800:]}")
    return json.loads(result.stdout)["token"]


def sha_text(text):
    return hashlib.sha256(text.strip().encode("utf-8")).hexdigest()


def upload(recorder, path, filename, session_id, attach=True):
    boundary = "----tr63a1" + uuid.uuid4().hex
    payload = Path(path).read_bytes()
    body = b""

    def field(name, value):
        return f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n".encode()

    body += field("session_id", session_id) + field("purpose", "source")
    if not attach:
        body += field("attach_to_session", "false")
    body += (
        f"--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{filename}\"\r\n"
        f"Content-Type: {mimetypes.guess_type(filename)[0] or 'application/octet-stream'}\r\n\r\n"
    ).encode() + payload + b"\r\n"
    body += f"--{boundary}--\r\n".encode()
    status, decoded, _, _ = recorder.call(
        "POST",
        f"/api/v1/uploads?session_id={session_id}",
        body=body,
        headers={"Content-Type": f"multipart/form-data; boundary={boundary}"},
    )
    if status >= 300:
        raise SystemExit(f"upload {filename} failed with {status}: {json.dumps(decoded)[:800]}")
    return decoded


def srt_text(cues):
    def stamp(ms):
        hours, ms = divmod(ms, 3_600_000)
        minutes, ms = divmod(ms, 60_000)
        seconds, millis = divmod(ms, 1000)
        return f"{hours:02d}:{minutes:02d}:{seconds:02d},{millis:03d}"

    return "".join(
        f"{index}\n{stamp(start)} --> {stamp(end)}\n{text}\n\n"
        for index, (start, end, text) in enumerate(cues, start=1)
    )


def starting_fixture(recorder, pandrator_source):
    """Produce Pandrator's own 503 `starting` response through its StartupGate."""
    fixture = None
    try:
        sys.path.insert(0, str(pandrator_source))
        from pandrator.web.startup_gate import StartupGate

        gate = StartupGate(
            trusted_hosts=["127.0.0.1"],
            remote=False,
            static_dir=Path(pandrator_source) / "pandrator" / "web",
            database_name="pandrator.db",
        )
        path = "/api/v1/translation-projects/" + str(uuid.uuid4())
        environ = {
            "REQUEST_METHOD": "GET",
            "PATH_INFO": path,
            "HTTP_HOST": "127.0.0.1",
            "wsgi.input": io.BytesIO(b""),
            "wsgi.errors": sys.stderr,
            "wsgi.version": (1, 0),
            "wsgi.url_scheme": "http",
            "wsgi.multithread": False,
            "wsgi.multiprocess": False,
            "wsgi.run_once": False,
            "SERVER_NAME": "127.0.0.1",
            "SERVER_PORT": "80",
        }
        captured = {}

        def start_response(status, headers, exc_info=None):
            captured["status"] = int(status.split()[0])
            captured["headers"] = dict(headers)

        payload = b"".join(gate(environ, start_response))
        fixture = {
            "name": "error-503-starting",
            "recorded_from": "Produced in-process by Pandrator 0.17.0's own StartupGate "
            "(pandrator/web/startup_gate.py), the gate that answers while the app is "
            "being prepared; see tools/pandrator/README.md",
            "request": {
                "method": "GET",
                "path": path,
                "headers": {"Authorization": "<redacted>", "Accept": "application/json"},
                "body": None,
            },
            "response": {
                "status": captured["status"],
                "headers": clean_headers(captured["headers"]),
                "body": json.loads(payload.decode("utf-8")),
            },
        }
    except Exception as error:  # pragma: no cover - depends on the source tree layout
        print(f"warning: StartupGate unavailable ({error}); writing a marked hand-written starting fixture")
        fixture = {
            "name": "error-503-starting",
            "recorded_from": "Hand-written from Pandrator's startup_gate.py constants; "
            "the live gate could not be invoked from this source tree",
            "note": "hand-written",
            "request": {
                "method": "GET",
                "path": "/api/v1/translation-projects/" + str(uuid.uuid4()),
                "headers": {"Authorization": "<redacted>", "Accept": "application/json"},
                "body": None,
            },
            "response": {
                "status": 503,
                "headers": {"Retry-After": "5", "Cache-Control": "no-store", "Content-Type": "application/json"},
                "body": {
                    "error": {
                        "code": "starting",
                        "message": "Pandrator is getting ready (its library is being prepared). Try again in a moment.",
                        "details": None,
                        "request_id": "",
                    }
                },
            },
        }
    fixture = scrub(fixture, recorder.replacements)
    target = recorder.out_dir / "error-503-starting.json"
    target.write_text(json.dumps(fixture, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    recorder.names.append("error-503-starting")
    print(f"recorded error-503-starting: GET {fixture['request']['path']} -> {fixture['response']['status']}")


def hand_written(recorder, name, path, status, headers, body, note):
    fixture = {
        "name": name,
        "recorded_from": note,
        "note": "hand-written: not a Pandrator response",
        "request": {
            "method": "GET",
            "path": path,
            "headers": {"Authorization": "<redacted>", "Accept": "application/json"},
            "body": None,
        },
        "response": {"status": status, "headers": headers, "body": body},
    }
    target = recorder.out_dir / f"{name}.json"
    target.write_text(json.dumps(fixture, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    recorder.names.append(name)
    print(f"wrote hand-written {name}: GET {path} -> {status}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", default="http://127.0.0.1:18063")
    parser.add_argument("--data-dir", required=True, help="Disposable Pandrator data directory (already initialised)")
    parser.add_argument("--pandrator-source", default=os.environ.get("PANDRATOR_SOURCE", ""), help="Pandrator source tree for the CLI and StartupGate")
    parser.add_argument("--python", default=os.environ.get("PANDRATOR_PYTHON", sys.executable))
    parser.add_argument("--out-dir", default=str(Path(__file__).resolve().parents[2] / "tests" / "fixtures" / "pandrator"))
    args = parser.parse_args()

    data_dir = Path(args.data_dir)
    source = Path(args.pandrator_source) if args.pandrator_source else Path.cwd()
    out_dir = Path(args.out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)

    token = make_token(args.python, source, data_dir, "TR-63a1 fixture recorder", ["app.read", "app.write", "app.run"])
    readonly_token = make_token(args.python, source, data_dir, "TR-63a1 fixture read-only", ["app.read"])
    replacements = [(token, "<redacted>"), (readonly_token, "<redacted>"), (str(data_dir), "<data-dir>")]
    recorder = Recorder(args.base_url, token, out_dir, replacements)

    work = Path(tempfile.mkdtemp(prefix="tr63a1-fixtures-"))
    recording = work / "recording.mp4"
    subprocess.run(
        [
            "ffmpeg", "-y", "-loglevel", "error",
            "-f", "lavfi", "-i", "testsrc=duration=9:size=320x240:rate=10",
            "-f", "lavfi", "-i", "sine=frequency=440:duration=9",
            "-shortest", "-c:v", "libx264", "-pix_fmt", "yuv420p", "-c:a", "aac",
            str(recording),
        ],
        check=True,
    )
    subtitle = work / "source.en.srt"
    subtitle.write_text(srt_text(SOURCE_CUES), encoding="utf-8")

    suffix = uuid.uuid4().hex[:8]
    session = recorder.must(
        "POST", "/api/v1/sessions",
        {"name": f"TR-63a1 fixture source {suffix}", "workflow_kind": "subtitles", "source_language": "en", "included_stages": ["translate", "export"]},
        {"Idempotency-Key": str(uuid.uuid4())},
    )
    session_id = session["id"]
    recording_upload = upload(recorder, recording, "recording.mp4", session_id, attach=False)
    upload(recorder, subtitle, "source.en.srt", session_id, attach=True)
    status = recorder.must("GET", f"/api/v1/sessions/{session_id}/sources/status")
    recorder.must(
        "POST", f"/api/v1/sessions/{session_id}/sources",
        {"source_asset_id": recording_upload["source_asset_id"], "role": "media"},
        {"Idempotency-Key": str(uuid.uuid4()), "If-Match": str(status["session_revision"])},
    )
    status = recorder.must("GET", f"/api/v1/sessions/{session_id}/sources/status")
    recorder.must(
        "POST", f"/api/v1/sessions/{session_id}/sources/adopt-subtitles",
        {"source_asset_id": status["primary"]["source_asset_id"], "role": "primary"},
    )
    status = recorder.must("GET", f"/api/v1/sessions/{session_id}/sources/status")
    project = recorder.must(
        "POST", f"/api/v1/sessions/{session_id}/translation-project",
        {
            "checkpoint_artifact_id": status["subtitle"]["subtitle_artifact_id"],
            "expected_revision": status["session_revision"],
            "name": f"TR-63a1 fixture languages {suffix}",
            "run_as_job": False,
        },
        {"Idempotency-Key": str(uuid.uuid4())},
    )["project"]
    project_id = project["id"]
    branches = recorder.must(
        "POST", f"/api/v1/translation-projects/{project_id}/branches",
        {"expected_revision": project["revision"], "targets": [{"target_language": "pl"}]},
        {"Idempotency-Key": str(uuid.uuid4())},
    )["project"]["branches"]
    branch = branches[0]
    branch_id = branch["id"]
    branch_session_id = branch["session_id"]

    # The branch translation, without a model: passive dispatch, fixed text.
    run = recorder.must(
        "POST", f"/api/v1/sessions/{branch_session_id}/dispatch-runs",
        {
            "kind": "translation",
            "source_artifact_id": branch["source_checkpoint_artifact_id"],
            "target_language": "pl",
            "source_language": "en",
            "execution_mode": "serial",
        },
        {"Idempotency-Key": str(uuid.uuid4())},
    )
    claim = recorder.must(
        "POST", f"/api/v1/dispatch-runs/{run['id']}/claim",
        {"lease_seconds": 900},
        {"Idempotency-Key": str(uuid.uuid4())},
    )
    cues = claim["batch"]["cues"]
    if len(cues) != len(POLISH):
        raise SystemExit(f"expected {len(POLISH)} claimed cues, got {len(cues)}")
    recorder.must(
        "POST", f"/api/v1/dispatch-batches/{claim['batch_id']}/submit",
        {
            "lease_token": claim["lease_token"],
            "result": {
                "kind": "translation",
                "translations": [
                    {"cue_id": cue["cue_id"], "text": text} for cue, text in zip(cues, POLISH)
                ],
            },
        },
        {"Idempotency-Key": str(uuid.uuid4())},
    )
    for _ in range(60):
        current = recorder.must("GET", f"/api/v1/dispatch-runs/{run['id']}")
        if current.get("status") == "completed":
            break
        time.sleep(1)
    else:
        raise SystemExit("dispatch run did not complete")

    # P1/S1 and P2.
    _, s1 = recorder.record("s1-get-translation-project", "GET", f"/api/v1/translation-projects/{project_id}")
    recorder.record("p2-get-branch-session", "GET", f"/api/v1/sessions/{branch_session_id}")

    # S2, one page and a second page.
    _, page1 = recorder.record(
        "s2-branch-passages-page-1", "GET",
        f"/api/v1/translation-branches/{branch_id}/passages?offset=0&limit=2",
    )
    recorder.record(
        "s2-branch-passages-page-2", "GET",
        f"/api/v1/translation-branches/{branch_id}/passages?offset=2&limit=2",
    )

    # S3: applied, head moved under rebase none, applied in part under
    # rebase passages, a replayed key, and the same key with another body.
    _, whole = recorder.record(
        "s2-branch-passages-for-s3", "GET",
        f"/api/v1/translation-branches/{branch_id}/passages?offset=0&limit=200",
    )
    head = whole["head"]
    passages = whole["passages"]
    p1, p2 = passages[0], passages[1]

    def s3_body(changes, expected_head, rebase, note="Checked."):
        return {
            "expected_head_artifact_id": expected_head["artifact_id"],
            "expected_head_revision": expected_head["revision"],
            "passages": [
                {"id": item["id"], "expected_text_sha256": sha_text(item["text"]), "text": text}
                for item, text in changes
            ],
            "rebase": rebase,
            "on_behalf_of": dict(PERSON),
            "note": note,
            "dry_run": False,
        }

    key_applied = str(uuid.uuid4())
    _, applied = recorder.record(
        "s3-passages-applied", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        s3_body([(p1, "Witaj poprawione.")], head, "none"),
        {"Idempotency-Key": key_applied},
    )
    moved_body = s3_body([(p1, "Konfliktowa."), (p2, "Druga poprawiona.")], head, "none")
    recorder.record(
        "s3-passages-head-moved", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        moved_body, {"Idempotency-Key": str(uuid.uuid4())},
    )
    part_body = s3_body([(p1, "Konfliktowa."), (p2, "Druga poprawiona.")], head, "passages")
    key_part = str(uuid.uuid4())
    recorder.record(
        "s3-passages-applied-in-part", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        part_body, {"Idempotency-Key": key_part},
    )
    recorder.record(
        "s3-passages-replayed-key", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        part_body, {"Idempotency-Key": key_part},
    )
    recorder.record(
        "s3-passages-key-conflict", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        s3_body([(p1, "Konfliktowa."), (p2, "Druga poprawiona.")], head, "passages", note="Inna notatka."),
        {"Idempotency-Key": key_part},
    )
    recorder.record(
        "s4-branch-revisions", "GET",
        f"/api/v1/translation-branches/{branch_id}/revisions?offset=0&limit=50",
    )

    # P8 to P13: a subtitle export of the new head.
    fresh = recorder.must("GET", f"/api/v1/translation-projects/{project_id}")
    _, preview = recorder.record(
        "p8-operation-preview", "POST", f"/api/v1/translation-projects/{project_id}/operations/preview",
        {
            "selected_branch_ids": [branch_id],
            "expected_project_revision": fresh["project"]["revision"],
            "action": "export",
            "export_kind": "subtitles",
        },
        {"Idempotency-Key": str(uuid.uuid4())},
    )
    operation_id = preview.get("id") or preview.get("operation_id")
    _, executed = recorder.record(
        "p8-operation-execute", "POST", f"/api/v1/translation-project-operations/{operation_id}/execute",
        {"preview_digest": preview["preview_digest"], "accepted_confirmations": []},
        {"Idempotency-Key": str(uuid.uuid4())},
    )
    for _ in range(60):
        current = recorder.must("GET", f"/api/v1/translation-project-operations/{operation_id}")
        if current.get("status") in {"completed", "failed", "partial", "canceled"}:
            break
        time.sleep(1)
    recorder.record("p9-get-operation", "GET", f"/api/v1/translation-project-operations/{operation_id}")
    _, manifest_doc = recorder.record(
        "p10-operation-manifest", "GET",
        f"/api/v1/translation-project-operations/{operation_id}/exports/manifest",
    )
    artifact_id = manifest_doc["manifest"]["languages"][0]["artifacts"][0]["artifact_id"]
    recorder.record("p11-artifact-context", "GET", f"/api/v1/artifacts/{artifact_id}/context")
    recorder.record(
        "p12-artifact-content", "GET", f"/api/v1/artifacts/{artifact_id}/content", raw=True,
        note="Response body is the exported subtitle file's UTF-8 text.",
    )
    job_id = executed["children"][0]["job_id"]
    recorder.record("p13-get-work", "GET", f"/api/v1/work/{job_id}")

    # Error shapes the client classification needs, recorded live.
    recorder.record(
        "error-401-invalid-token", "GET", f"/api/v1/translation-projects/{project_id}",
        token="pan_invalid-fixture-token",
    )
    _, current_doc = recorder.record(
        "s2-branch-passages-current", "GET",
        f"/api/v1/translation-branches/{branch_id}/passages?offset=0&limit=1",
    )
    current_head = current_doc["head"]
    current_first = current_doc["passages"][0]
    readonly_body = {
        "expected_head_artifact_id": current_head["artifact_id"],
        "expected_head_revision": current_head["revision"],
        "passages": [{"id": current_first["id"], "expected_text_sha256": sha_text(current_first["text"]), "text": "Odmowa."}],
        "rebase": "none",
        "on_behalf_of": dict(PERSON),
        "note": "Checked.",
        "dry_run": False,
    }
    recorder.record(
        "error-403-read-only-token", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        readonly_body, {"Idempotency-Key": str(uuid.uuid4())}, token=readonly_token,
    )
    recorder.record("error-404-translation-project", "GET", f"/api/v1/translation-projects/{uuid.uuid4()}")
    invalid_body = dict(readonly_body)
    invalid_body["passages"] = [
        {"id": current_first["id"], "expected_text_sha256": sha_text(current_first["text"]), "text": ""}
    ]
    recorder.record(
        "error-422-passage-invalid", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
        invalid_body, {"Idempotency-Key": str(uuid.uuid4())},
    )
    marker = data_dir / "maintenance.json"
    try:
        marker.write_text("{}\n", encoding="utf-8")
        recorder.record(
            "error-503-maintenance", "POST", f"/api/v1/translation-branches/{branch_id}/passages",
            readonly_body, {"Idempotency-Key": str(uuid.uuid4())},
            note="Recorded with Pandrator's update-maintenance marker present in the disposable data directory.",
        )
    finally:
        marker.unlink(missing_ok=True)
    starting_fixture(recorder, source)

    # Responses that are not Pandrator's own, written by hand and marked.
    hand_written(
        recorder, "error-502-tunnel", f"/api/v1/translation-projects/{project_id}", 502,
        {"Content-Type": "text/plain; charset=UTF-8", "Server": "cloudflare"},
        "error code: 502\n",
        "Hand-written: a tunnel's 502 in front of Pandrator (Cloudflare-style plain text, not JSON).",
    )
    hand_written(
        recorder, "error-401-access", f"/api/v1/translation-projects/{project_id}", 401,
        {"Content-Type": "text/html; charset=UTF-8", "Server": "cloudflare"},
        "<!DOCTYPE html><title>401 Authorization Required</title><h1>401 Authorization Required</h1>\n",
        "Hand-written: a Cloudflare Access 401 in front of Pandrator (HTML, not Pandrator's error JSON).",
    )

    # A trashed branch, recorded last: trash the branch session, read S1,
    # then restore it.
    branch_session = recorder.must("GET", f"/api/v1/sessions/{branch_session_id}")
    recorder.must(
        "DELETE", f"/api/v1/sessions/{branch_session_id}",
        headers={"If-Match": str(branch_session["revision"])},
    )
    recorder.record("s1-branch-trashed", "GET", f"/api/v1/translation-projects/{project_id}")
    trashed_session = recorder.must("GET", f"/api/v1/sessions/{branch_session_id}")
    recorder.must(
        "POST", f"/api/v1/sessions/{branch_session_id}/restore", {},
        {"If-Match": str(trashed_session["revision"])},
    )

    print(f"\n{len(recorder.names)} fixtures written to {out_dir}:")
    for name in recorder.names:
        print(f"  {name}.json")


if __name__ == "__main__":
    main()
