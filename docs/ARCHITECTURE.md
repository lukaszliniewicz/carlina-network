# Architecture

Carlina Network is a WordPress plugin that adds a members' network to a site running BuddyPress. BuddyPress keeps the
members, groups, activity and messages. The plugin adds a React application at `/network/`, the REST interface that
application uses, notifications and e-mail, protected media, a calendar, polls, courses and a relay for live updates.

```mermaid
flowchart LR
  app["React application at /network/"] -->|REST requests| plugin
  app <-->|live updates| relay["Socket relay in socket-server/"]
  subgraph site["WordPress site"]
    plugin["Network plugin: authorisation, REST, storage, jobs"]
    bp["BuddyPress: members, groups, activity, messages"]
    plugin -->|uses| bp
  end
  plugin -->|publishes events| redis[("Redis")]
  redis -->|events| relay
  relay -->|asks about chat threads| plugin
  plugin -->|wp_mail| mail["The site's mail transport"]
  plugin -.->|optional| services["Carlina Library (Library items, uploads, Google Drive, YouTube uploads), Zoom, Pandrator, Pandatask"]
```

## Where the code lives

| Path | What it holds |
|---|---|
| `wp-content/plugins/iarf-network/` | The plugin: PHP in `inc/`, configuration inventories in `config/`, translations in `languages/`, and the uninstall script |
| `wp-content/plugins/iarf-network/inc/` | Most of the server code, grouped by feature: `api/` (REST), `notifications/` (e-mail and notifications), `services/` (media, meetings, search), `lms/` (courses), `modules/events/calendar/` (calendar), `profiles/` (registration and profiles), `identity/` (sign-in), `integrations/` (outside services) and `security/` |
| `frontend/` | The React and TypeScript application, built with Vite. The built files are packaged with the plugin |
| `socket-server/` | The Socket.IO relay, a Node program with its own dependencies and configuration |
| `tests/` | The PHP tests, one file for each test |
| `frontend/tests/` | The frontend tests |
| `ops/` | The generators of [SETTINGS.md](SETTINGS.md), [EXTENDING.md](EXTENDING.md) and the route policy, whose generated file the plugin reads at run time (`wp-content/plugins/iarf-network/config/route-policy-inventory.php`). The product needs them. The deployment, inventory and smoke scripts serve the Network's own servers, and a site does not need them |
| `scripts/` | The checks and the local quality gate |

## How the parts work together

- **Authorisation is in PHP.** The REST routes check the account before they act. The application and the relay follow the
  plugin's decisions; they do not make them.
- **Storage.** The plugin creates its tables when it is activated and on a new site of a network. Its installers only
  create and add: none drops, renames or rewrites a table. `wp iarf-network upgrade` runs the pending upgrades and lists
  the LMS steps that have their own commands.
- **Protected files.** Meeting files, calendar pictures and uploaded originals are kept in folders that the web server does
  not serve. [INSTALL.md](INSTALL.md) says where the folders are and how Site Health checks them.
- **Scheduled work.** Digests, reminders and notification batches run through WordPress's scheduler. Deactivating the plugin
  removes its recurring jobs.
- **Live updates.** The plugin publishes events to Redis. The relay sends them to the browsers that are connected. It accepts
  only short-lived tokens that the plugin issues, and it asks WordPress to authorise each chat thread before it sends that
  thread's events.
- **Mail.** Outgoing mail goes through `wp_mail()`, the site's own mail transport. Replies by e-mail arrive at the signed
  `/iarf/v1/inbound-reply` route, from an inbound mail service that this package does not include.
- **Administration and integration.** The MCP server is a REST endpoint at `/wp-json/iarf-mcp/v1/mcp`, described in
  [MCP_SERVER.md](MCP_SERVER.md).

## What the Network cannot do yet

- There is no setup assistant. A site is configured with the constants in [SETTINGS.md](SETTINGS.md) and the WordPress
  screens that [INSTALL.md](INSTALL.md) names.
- The Network stores pictures and meeting files in its protected folders. It has no document storage of its own: documents
  are edited in Google Drive, which the Network reaches through the Carlina Library's connection.
- The optional parts need their own setup. Without the Carlina Library, a course still takes texts, links and YouTube
  addresses, and it can be written, published and read. Library items, file uploads, Google Drive files, YouTube uploads and
  Library authors as contributors or speakers need the Carlina Library.
