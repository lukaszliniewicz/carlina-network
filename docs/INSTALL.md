# Installing the Network

Carlina Network is one WordPress plugin, in the folder `iarf-network`. Installing it means preparing a WordPress site with BuddyPress, then
adding the package. The steps below follow what the fresh-site check does (`tests/fresh-site/`), which installs the package
into an empty site and tests it. The check is set up for WordPress 7.2 with PHP 8.5, BuddyPress 14.5.8 and MariaDB 11.8 or
MySQL 8.4. The plugin header declares WordPress 6.9 and PHP 8.3 as the lowest versions; the check does not test those.

## What the site needs

- WordPress with pretty permalinks: any structure except Plain. The Network's addresses need them.
- PHP with the `sodium` extension, which the media encryption uses.
- BuddyPress, active, with its groups and messages components switched on.
- A database: MariaDB or MySQL, as above.
- If the package goes through the Plugins screen, PHP's `upload_max_filesize` and `post_max_size` must be above the size of
  the archive, about 17 MB. PHP's default of 2 MB refuses it.

Optional parts are listed at the end. A course with texts, links and YouTube addresses works without the Carlina Library.

## Install

1. Get the release archive `iarf-network.zip`. It holds one folder, `iarf-network/`. [CONTRIBUTING.md](../CONTRIBUTING.md)
   describes how to build it from the source.
2. Put the folder in `wp-content/plugins/`, either by unpacking the archive there or by uploading it on the Plugins screen.
3. Activate BuddyPress first. The plugin requires it. Then activate Carlina Network.

   Activation creates the plugin's tables, registers its addresses (`/network/` for the app, and `/register/`, which opens
   the same app) and flushes the rewrite rules.
4. Press "Set up" in the notice on the dashboard. The set-up has a screen of its own with five steps, and you can leave it and
   go on another time:
   - What it needs. One button switches on BuddyPress's groups and messages and, where WordPress still uses plain addresses,
     chooses the permalink structure "Post name". It keeps the new structure only if the app then answers. If your server
     does not allow that yet, choose a structure under Settings > Permalinks, which shows what the server needs. Any structure
     except Plain works.
   - Name and colour, for the app and the e-mails.
   - Members and e-mail: whether people can sign up, and the name and address the e-mails come from, with a test. A site
     that already uses different senders, or sets them in code, keeps them.
   - What you can add, such as live messages, Zoom or the library plugin.
   - Open the app.

   Settings > {name of the network} keeps the same list to come back to. Only administrators see the two.
5. Open `/network/` on the site. Sign in, or register at `/register/`.

With WP-CLI, `wp plugin activate iarf-network` activates the plugin, and `wp iarf-network upgrade --dry-run` lists what waits.

## Check the install

Tools > Site Health lists the Network's tests under its name. The name is the title of the site, unless the site has set
another one. The tests are:

| Test | What it checks |
|---|---|
| "{name} tables" | Every table the plugin needs exists |
| "{name} addresses" | Pretty permalinks are on. With Plain permalinks the test is critical |
| "{name}: BuddyPress parts" | Groups and messages are switched on, and the BuddyPress screen that switches them on |
| "{name} protected files folder" | Protected files can be kept in a folder that the web server does not serve. Where the uploads fallback is in use, this test makes the web check that it needs |
| "{name} folders that other accounts can open" | Lists each folder that other accounts can open, with the mode to set it to |
| "{name} picture conversion" | Pictures can be converted to WebP, by the cwebp program or by WordPress's image editor |

## Protected files

Meeting files, calendar pictures, uploaded originals and their work copies are protected files. They are kept in folders
that the web server does not serve. A folder qualifies when the website's account can write to it and the folder is not in a
public place: inside WordPress, its content or uploads folder, or the document root. Links are followed, and a path that
cannot be resolved counts as public. The Network does not create these folders as root.

By default the folders sit beside the WordPress folder: `.iarf-network-media`, `.iarf-network-media-work`,
`.iarf-network-meetings` and `.iarf-calendar-media`. A folder that the plugin creates is private from the start, with mode
0700. A folder that already exists keeps its mode. The Site Health test lists each folder that other accounts can open,
with the mode to set it to: 0750, or 0700 for the private media folder. The test is absent when no such folder exists.

Four constants name other folders. A folder named in a constant is used, or refused; it is never replaced by another one.

| Constant | Holds |
|---|---|
| `IARF_NETWORK_MEDIA_PRIVATE_DIR` | Protected media originals |
| `IARF_NETWORK_MEDIA_WORK_DIR` | Derivatives and staging work |
| `IARF_NETWORK_MEETING_STORAGE_DIR` | Meeting files as they are uploaded |
| `IARF_CAL_PROTECTED_MEDIA_DIR` | Protected calendar picture copies |

When no folder beside WordPress can be used, protected files go to a folder with a random name inside the uploads folder.
The Network writes rules that close the folder to the web, which Apache and IIS read. Nginx ignores those rules, so the
folder is used only after a request to it over the web has shown that the server does not serve its files. Until then
protected files are refused. Running Site Health's "{name} protected files folder" test makes that request.

A local original of a meeting file is removed only when its stored copy reads back with the same SHA-256 checksum and size.
`wp iarf-network-media local-meeting-originals` counts the local originals. With `--apply` it removes the verified ones;
without it nothing is removed.

## Updating

WordPress asks GitHub twice a day for the newest release and offers it on the Plugins screen, where automatic updates can be
switched on as for any plugin. The question carries the plugin's version and nothing about the site. On a site whose host
installs new versions, return false from the filter `iarf_network_update_check` and replace the plugin folder with the new
package. The settings in `wp-config.php` stay either way.

The database upgrade then runs on an ordinary request after the update. `wp iarf-network upgrade --dry-run` lists what waits,
and `wp iarf-network upgrade` runs it. The same upgrade is also offered as a button in wp-admin. An upgrade only creates and
adds: it does not drop or rewrite a table. When the command lists LMS steps, run each of them with its own command, in the
order the list gives.

## Removing the plugin

Deactivating the plugin stops its scheduled jobs and removes its address rules. Its data stays.

Deleting the plugin keeps its tables, its settings, the uploaded files and the BuddyPress content. To drop the plugin's
tables as well, add this line to `wp-config.php` before you delete the plugin:

```php
define( 'IARF_NETWORK_DELETE_DATA_ON_UNINSTALL', true );
```

On a multisite network the tables of every site are dropped.

## Optional parts

- Sign-in with Google needs `IARF_GOOGLE_CLIENT_ID` and `IARF_GOOGLE_CLIENT_SECRET`. The site's callback address must be on
  the list of redirect addresses in the Google app.
- The Carlina Library is a separate plugin with its own installation. With it, courses can also use Library items, file uploads,
  Google Drive files, YouTube uploads, and Library authors as contributors and speakers. Without it, a course still takes
  texts, links and YouTube addresses, and the other parts are not offered.
- Zoom, Pandrator and the e-mail provider's delivery reports are configured with the constants listed in
  [SETTINGS.md](SETTINGS.md).
- Replies by e-mail arrive at `/iarf/v1/inbound-reply`, as requests signed with `IARF_INBOUND_EMAIL_SERVICE_SECRET`. The
  inbound mail service that sends them is not part of this package. `IARF_EMAIL_REPLY_CURRENT_DOMAIN` switches reply-by-e-mail
  on.

## Checking a package before release

`python3 tests/fresh-site/run.py --package iarf-network.zip` installs the package on WordPress 7.2 with BuddyPress 14.5.8, and
tests it once on MariaDB 11.8 and once on MySQL 8.4. `--database mariadb` or `--database mysql` runs one of them. The
containers share a private network with no route outside and no published port. The check needs Docker and Python 3. Its first
run downloads the pinned images and the WP-CLI and BuddyPress archives. Its README lists what it checks.
