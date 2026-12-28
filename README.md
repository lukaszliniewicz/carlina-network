# Carlina Network

Carlina Network is a members' network for WordPress. An organisation installs one plugin beside BuddyPress, and its members get an app at
`/network/`, on the computer and on the phone, where they can:

- follow the feed, write in their groups and send each other private messages;
- see what is on in a shared calendar, propose events, and subscribe to them in their own calendar;
- agree on a date in a poll and turn it into a meeting, with a Zoom call and its documents, notes and recording;
- take courses and webinars with sessions, recordings, quizzes, assignments and certificates;
- find each other in a directory, and decide what others see of them.

Administrators get sign-up forms with approval, profile fields and member types, groups within groups, rosters, contacts,
translations of posts and courses, and e-mail digests and reminders.

The software was made for the International Association for Religious Freedom, which runs its member network with it.

![The activity feed in the members' app: a menu on the left, a box for a new post, and a post in a group with replies from two members](docs/images/activity-feed.png)

## What you need

- WordPress 6.9 or later, with any permalink structure except Plain
- PHP 8.3 or later with the `sodium` extension
- BuddyPress, with groups and messages switched on
- MariaDB or MySQL

Every release is installed on an empty site with WordPress 7.2, PHP 8.5 and BuddyPress 14.5.8, once on MariaDB 11.8 and
once on MySQL 8.4.

Everything else is optional:

| If you add | You get |
|---|---|
| The relay in `socket-server/` and Redis | New messages and notifications appear at once. Without them the app asks for news every 15 to 60 seconds |
| A Zoom account | Video calls and recordings for meetings and course sessions |
| [Carlina Library](https://github.com/lukaszliniewicz/carlina-library) | Books and articles in courses, uploaded files, files from Google Drive, and videos sent to YouTube |
| A Google sign-in client | Members can sign in with their Google account |
| Web push keys | Notifications on the phone while the app is closed |

## Install

1. Install and activate BuddyPress.
2. Take `iarf-network.zip` from the [latest release](https://github.com/lukaszliniewicz/carlina-network/releases/latest).
   Upload it on the Plugins screen, or unpack its folder `iarf-network` into `wp-content/plugins/`. The
   archive is about 17 MB; PHP's upload limits must allow that. Activate the plugin.
3. Press "Set up" in the notice on the dashboard. Its steps switch on what the app needs in BuddyPress and WordPress, take the
   name, the colour and the sender of the e-mails, and show what can be added.
4. Open `/network/`.

Settings > (your site's name) keeps the same list for later, and Tools > Site Health has the checks in more detail.

[docs/INSTALL.md](docs/INSTALL.md) goes into detail: folders for protected files, updates, and removal.
[docs/SETTINGS.md](docs/SETTINGS.md) lists every setting in `wp-config.php`, and
[docs/NETWORK_IDENTITY.md](docs/NETWORK_IDENTITY.md) shows how to give the app your own name, colour and icon.

## What it cannot do yet

- It has no editor of its own for shared documents. They are written in Google Docs, and that connection comes with Carlina
  Library.
- Members can answer notifications by e-mail only where a mail service passes the replies on to the Network. The service is
  not part of the package.

## For developers

The plugin's folder, its text domain and most names in the code begin with `iarf`, after the association it was made for. They
stay that way, because sites and other plugins rely on them.

- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md): the parts and where their code lives
- [docs/EXTENDING.md](docs/EXTENDING.md): the actions, filters and functions other plugins may use
- [docs/TESTING.md](docs/TESTING.md): how the tests are named, run and added
- [CONTRIBUTING.md](CONTRIBUTING.md): a working copy, the checks, and how a change lands

## Help

Questions and bug reports belong in the issue tracker of this repository. Please report security problems privately, as
[SECURITY.md](SECURITY.md) describes.

## Licence

GPL 3 or later. The package contains Action Scheduler, which is under the same licence. The notices of the other
libraries are in the package, in `THIRD-PARTY-NOTICES.txt`.
