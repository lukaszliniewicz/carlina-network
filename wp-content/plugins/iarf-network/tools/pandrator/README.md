# Recording the Pandrator fixtures

`record-fixtures.py` drives a running local Pandrator 0.17.0 through its HTTP
API and saves the requests and responses the Network's tests replay
(`tests/fixtures/pandrator/` under the plugin, design section 7 shapes P1,
P2, S1 to S4 and P8 to P13, plus the error responses the client classifies).

## Run a disposable Pandrator

Use a clean tree of Pandrator `main`, read-only, and a disposable data
directory. Never point this at a real data directory.

```bash
export PANDRATOR_SOURCE=/path/to/pandrator
export PANDRATOR_PYTHON=/path/to/its/python
export DATA="$(mktemp -d)"
PYTHONPATH="$PANDRATOR_SOURCE" "$PANDRATOR_PYTHON" -m pandrator --data-dir "$DATA" auth init --password 'fixture-password'
PYTHONPATH="$PANDRATOR_SOURCE" "$PANDRATOR_PYTHON" -m pandrator --data-dir "$DATA" serve --host 127.0.0.1 --port 18063 --no-open-browser &
PYTHONPATH="$PANDRATOR_SOURCE" "$PANDRATOR_PYTHON" -m pandrator --data-dir "$DATA" worker &
```

Stop both processes when the recording is done.

## Record

```bash
"$PANDRATOR_PYTHON" tools/pandrator/record-fixtures.py \
  --base-url http://127.0.0.1:18063 \
  --data-dir "$DATA" \
  --pandrator-source "$PANDRATOR_SOURCE"
```

(Run it from `wp-content/plugins/iarf-network/`; `--out-dir` overrides where
the fixtures go.)

The script makes its own tokens through the Pandrator CLI (`app.read`,
`app.write`, `app.run`, plus one read-only token for the 403 fixture),
generates a nine-second recording with ffmpeg (`testsrc` and a tone) and a
four-cue English SRT, creates the source session and its Polish translation
branch, and produces the branch translation without a model: it creates a
passive dispatch run, claims its batch and submits fixed Polish text as an
agent would. It then calls the section 7 endpoints in order (including the
S3 sequence: applied, `head_moved` under `rebase: "none"`, applied in part
under `rebase: "passages"`, the same key replayed, and the same key with
another body) and a subtitle export, saving each request and response as
one JSON fixture. Secret header values are redacted and the data
directory's absolute path is replaced by `<data-dir>`.

Two responses are not Pandrator's own and are written by hand, marked so in
the fixture: a tunnel's 502 and a Cloudflare Access 401 (a hand-written 302
Access redirect, a 408 and a 429 sit beside them). The 503 `starting`

In production the Cloudflare Access application should be set to "Return
401 response for Service Auth policies", so a bad service token gets a 401.
Either way the Network treats a redirect from Access as refused
credentials: a 302 to its login page means the service token is missing,
expired or revoked, and the client classifies every 3xx as refused.
response is produced by Pandrator's own `StartupGate` code invoked
in-process; the 503 `maintenance` response is recorded live with
Pandrator's update-maintenance marker present in the disposable data
directory (the marker is removed afterwards). The recording ends by
trashing the branch session, recording S1 with the trashed branch, and
restoring the session.
