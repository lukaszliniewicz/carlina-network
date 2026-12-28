#!/usr/bin/env bash

# Run WordPress cron and drain Action Scheduler from a deterministic external
# runner. Install this in the site owner's crontab once per minute; do not run
# it as root. Concurrent invocations for the same site exit successfully.

set -euo pipefail
export PATH="/usr/local/bin:/usr/bin:/bin:${PATH:-}"

site_path="${1:-}"
if [[ -z "$site_path" ]]; then
    printf 'Usage: %s /absolute/path/to/wordpress\n' "$0" >&2
    exit 64
fi

site_path="$(readlink -f -- "$site_path")"
if [[ "$site_path" == "/" || ! -f "$site_path/wp-config.php" ]]; then
    printf 'Refusing to run: %s is not a WordPress site root.\n' "$site_path" >&2
    exit 65
fi

lock_key="$(printf '%s' "$site_path" | sha256sum | cut -c1-16)"
lock_file="${TMPDIR:-/tmp}/iarf-wordpress-queues-${lock_key}.lock"
exec 9>"$lock_file"
if ! flock -n 9; then
    exit 0
fi

cd "$site_path"

# Due WP-Cron events include reminders and calendar maintenance. Action
# Scheduler is then drained directly so publication work does not depend on a
# web request or on the duration limits of the WP-Cron callback.
wp cron event run --due-now --quiet
wp action-scheduler run --batch-size=50 --batches=5 --quiet
