# Fresh-site check

Installs the finished Network package on an empty WordPress 7.2 site (PHP 8.5) with
BuddyPress 14.5.8 and a real database, then checks that it works. It runs on MariaDB 11.8
and on MySQL 8.4, one after the other.

It checks that:

- every table named by the package's `CREATE TABLE` statements exists;
- 29 REST routes answer with a sensible status as a visitor, a member and an
  administrator, and the front page and the React app (`/network/`) load;
- one record of each kind can be written and read back: a group post, a group topic, a
  calendar event, a private event, a group contact, a draft course, a message and a
  report. An event created today appears in the calendar's list, and a report that was
  decided appears among the closed ones;
- the plugin writes no PHP notice, warning, deprecation or database error to the
  WordPress debug log.

BuddyPress runs with the groups, activity, notifications, members, xprofile and messages
components. The driver runs BuddyPress's first-run routine before it chooses the
components, as a site does on its first visit. Otherwise the first admin request puts the
default components back.

## Running it

    python3 tests/fresh-site/run.py --package <iarf-network.zip>
    python3 tests/fresh-site/run.py --package <iarf-network.zip> --database mysql
    python3 scripts/local-quality.py --job fresh-site --package <iarf-network.zip>

Without `--database`, both databases run, one after the other.

It needs Docker and Python 3 (standard library only). The first run pulls the pinned
images and fetches WP-CLI and BuddyPress; later runs reuse them, and the images are kept.
Containers, volumes and networks are removed at the end of each run and after a failure.
The run stops before it starts if any `iarf-fresh-*` resource already exists.

## Pins

- WordPress 7.2 on PHP 8.5: `wordpress:7.2-php8.5-apache`, by digest (`container/Dockerfile`).
- MariaDB 11.8 and MySQL 8.4: by digest (`DATABASES` in `run.py`).
- WP-CLI 2.12.0, checked by sha256 as in `.github/workflows/quality.yml`.
- BuddyPress 14.5.8, checked by the sha256 of the wordpress.org zip.

The WordPress image is built locally as `iarf-fresh-wp:7.2-php8.5-bp14.5.8`.

## Files

- `run.py` starts the containers, runs `container/driver.py` inside the WordPress
  container, reads the debug log, prints the result and removes what it made.
- `tables.py` works out the table names from the package's `CREATE TABLE` statements.
  A name it cannot follow fails the run; it is never skipped. By hand:
  `python3 tests/fresh-site/tables.py <zip>`.
- `container/driver.py` installs WordPress, BuddyPress and the package with WP-CLI,
  drives the site over HTTP and prints one JSON report.
- `container/probe.php` compares the tables, and the list in `inc/uninstall-tables.php`,
  with the database, and creates the group the writes go into.
- `container/iarf-fresh-site-mu.php` stops outgoing mail.
- `container/Dockerfile` builds the WordPress image with WP-CLI and BuddyPress.

## Network

Both containers are on a network created with `--internal` and publish no port. The
driver calls the site on localhost inside its container, so nothing outside is reachable.
Outgoing HTTP is blocked by `WP_HTTP_BLOCK_EXTERNAL`.

Route statuses are listed per role in `container/driver.py`. A route whose record was never
written is reported as skipped, with a note.

Missing tables, failing routes and writes, and any plugin message in the debug log fail the
run. Plugin `error_log` lines without a PHP prefix are printed as notes and are not counted.
The check runs without the Library and accepts no message as expected for its absence.
