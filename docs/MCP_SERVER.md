# Network MCP server

The Network plugin includes a Model Context Protocol (MCP) server. An AI client or an automation can use it to work with the Network's routes: activity, groups, members, messages, notifications, calendar, scheduling polls, media, analytics, the LMS and Zoom meetings. Each call runs through the same REST routes the site uses, so the same permission checks apply.

The endpoint is:

```text
https://example.test/wp-json/iarf-mcp/v1/mcp
```

## Transport

The server speaks JSON-RPC over HTTP. A client sends each message as a `POST` and gets one JSON response. The endpoint keeps no session and opens no event stream, so a `GET` answers `405` with `Allow: POST`.

It accepts protocol version `2026-07-28`, and the legacy versions `2025-11-25`, `2025-06-18`, `2025-03-26` and `2024-11-05`.

## Access

There are two ways to connect.

**An administrator's Application Password.** The client sends `Authorization: Basic` with the login name and an Application Password. The user must have `manage_options`, or be a multisite super-admin. Cookie sessions and primary passwords are refused. A request without credentials gets `401`. A signed-in user who is not an administrator gets `403` (`iarf_mcp_admin_required`).

**OAuth through the `wp-mcp-connect` companion plugin.** When that plugin is installed and OAuth is enabled, approved accounts can connect. Such an account sees only the tools that its role and object permissions allow. Each call still passes the permission check of the REST route it reaches.

A request that carries an `Origin` header must come from the site's home or site address, or from a URL listed in the `iarf_mcp_allowed_origins` filter. Any other origin gets `403`. Requests without an `Origin` header are not checked this way.

## Tools

- `network_discover` searches the route catalogue by namespace, method, path or keyword. Its default answer is compact: paths, methods and argument names. Pass `detail: "schema"` to get the nested schema of one route.
- `network_read` sends GET requests. It accepts `fields` (up to 50 dot-paths) and `max_items` (1 to 200) to keep responses small.
- `network_preview` sends POST requests to a short list of routes that change nothing. It is annotated read-only.
- `network_write` sends POST, PUT or PATCH requests. It is annotated as a destructive write, so that clients can ask for approval.
- `network_delete` sends DELETE requests. It is annotated destructive. Deletions are not allowed in a batch.
- `network_batch` runs up to 20 GET, POST, PUT or PATCH operations in order. It stops at the first error and does not roll back the writes that already succeeded.
- `network_profile_command` manages profile fields, registration forms and registration integrations. Read `network://profiles/guide` first. Each action has its own schema at `network://profiles/schema/{action}`.

Further tools cover the LMS (`network_lms_*`), Zoom meetings (`network_zoom_*`), translation runs and review, activity translations and meeting drafts. `tools/list` is the authoritative catalogue for each session.

The server also offers prompts for the main LMS workflows: `network_admin_workflow`, `network_create_course`, `network_review_course`, `network_translate_course`, `network_grade_course_work` and `network_prepare_course_certification`.

## Guidance resources

The detailed rules for each area are served as resources. Their public names use the `network://` scheme, for example `network://api/guide`. The older `iarf://` names still resolve.

| Resource | Covers |
| --- | --- |
| `network://api/guide`, `network://api/session` | Start here: general rules and the session |
| `network://activity/guidance` | Posts, audiences, notifications, themes and idempotency |
| `network://calendar/guidance` | Event ownership and time zones |
| `network://lms/agent-guidance`, `network://lms/course-structure-guidance`, `network://lms/translation-guidance` | Courses, syllabus and translation |
| `network://translation/guidance`, `network://translation/review-guidance` | Translation runs and review |
| `network://editorial/rich-content-guidance`, `network://editorial/mermaid-guidance` | Semantic HTML, tables and diagrams |
| `network://messaging/guidance` | Private messages |
| `network://contacts/guidance` | Group contacts |
| `network://profiles/guide`, `network://profiles/schema` | Profile fields and registration |
| `network://groups/page-appearance-guidance`, `network://meetings/drafts-guidance`, `network://media/guidance` | Group pages, meeting drafts and media |

Read the guidance for an area before the first write in it.

## Working rules

- Read the current state before a change, and read it back afterwards. A write's response alone does not prove the result.
- Send the revision guard that a route asks for, such as `expected_revision`. A stale revision means reading again, not retrying the same payload.
- Preview before you publish. `network_preview` and `dry_run: true` write nothing.
- Give each write a stable `idempotency_key`. Retry only with the same key and the same payload.
- Check each result's `ok` and `status`. An HTTP 200 does not by itself mean that the operation succeeded. Keep the `request_id` of a failed call for diagnosis.
- A batch is not a transaction. Earlier writes stay in place if a later operation fails.
- Meeting creation owns its side effects: the scheduling poll, the calendar entry, the provider meeting and the notifications. Do not create these separately.

## Publishing activity

Publish posts and replies only through `POST /iarf/v1/activity`. Over MCP, every publication must state `notification_mode`: `normal`, `none` or `notify_all`. A publication without it is refused with `network_mcp_notification_mode_required`, because the route's default does not apply to MCP. Generic BuddyPress activity creation is blocked, since it would bypass the Network's notifications. Use `group_id` for a post in a group, and use `notify_all` only when the request asks for it.

Preview the complete body with `network_preview` first. The notification audience rules are in [the notification system](NOTIFICATION_SYSTEM.md).

Choose a theme slug from the `forum_themes` setting of the group (`GET /iarf/v1/groups/{group_id}/settings`) or of the site (`GET /iarf/v1/admin/settings/global`). Themes are lanes for navigation and subscriptions, and they are set by administrators.

Activity content accepts semantic HTML, including tables and Mermaid figures. Raw Markdown is not parsed. The rich-content guidance has examples.

## Uploads

A local file never passes through MCP. The LMS tools use a three-step flow for PDF, EPUB and media uploads:

1. Call the `prepare_upload` action with the file name, file type, exact size and a stable idempotency key. The response includes an operation ID and a temporary upload URL.
2. Send the raw bytes to that URL, outside MCP, with the declared Content-Type. After a partial transfer, use the provider's resumable protocol.
3. Call `complete_upload` with the same operation ID and a separate completion key. After an interruption, call `inspect_upload` before doing anything else.

Do not log or store the upload URL.

## Limits and audit

- Calls reach only an explicit list of the Network's product routes, together with the LMS, scheduling polls, the calendar and a few BuddyPress routes.
- The following are refused: account and credential administration, application passwords, backups and exports, restore, AI and Pandrator settings, general WordPress REST routes, and binary uploads and downloads that no staged flow allows.
- Requests are limited to 240 a minute for each user (`iarf_mcp_requests_per_minute`). A request body may be up to 16 MiB (`iarf_mcp_max_request_bytes`). A response is limited to 256 KiB by default, and never to less than 16 KiB (`iarf_mcp_max_response_bytes`). Use `fields` and `max_items` to stay within the limit.
- The action `iarf_mcp_operation` fires for each REST operation, and `iarf_mcp_tool_call` fires for each tool call. Attach to these to keep an audit log.

The [extension page](EXTENDING.md) lists these filters and actions with their purposes.

## Client configuration

Create a separate Application Password for each client under **Users → Profile → Application Passwords**, and name it after that client. WordPress stores the password hashed and lets you revoke each one on its own. Keep the header out of shell history and out of version control by building it from environment variables:

```bash
export IARF_MCP_AUTHORIZATION="Basic $(printf '%s' "$IARF_WP_USER:$IARF_WP_APP_PASSWORD" | base64 | tr -d '\n')"
```

Codex reads the header from that variable. Add this to `~/.codex/config.toml`:

```toml
[mcp_servers.iarf_network]
url = "https://example.test/wp-json/iarf-mcp/v1/mcp"
env_http_headers = { Authorization = "IARF_MCP_AUTHORIZATION" }
tool_timeout_sec = 60
required = true
default_tools_approval_mode = "writes"
```

Restart the client and check the server with `/mcp`.

OpenCode reads the same variable in `opencode.json`:

```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "iarf_network": {
      "type": "remote",
      "url": "https://example.test/wp-json/iarf-mcp/v1/mcp",
      "enabled": true,
      "oauth": false,
      "headers": {
        "Authorization": "{env:IARF_MCP_AUTHORIZATION}"
      }
    }
  }
}
```

Some clients accept only a literal header value in their own configuration file. Protect that file and use a dedicated Application Password for it:

```json
{
  "mcpServers": {
    "iarf-network": {
      "serverUrl": "https://example.test/wp-json/iarf-mcp/v1/mcp",
      "headers": {
        "Authorization": "Basic BASE64(WORDPRESS_LOGIN:APPLICATION_PASSWORD)"
      }
    }
  }
}
```

## Protocol smoke test

Replace the placeholders with a dedicated administrator's Application Password:

```bash
curl --user 'WORDPRESS_LOGIN:APPLICATION_PASSWORD' \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"smoke-test","version":"1.0"}}}' \
  https://example.test/wp-json/iarf-mcp/v1/mcp
```

Then send the `notifications/initialized` notification, followed by `tools/list` or a read-only `tools/call`. The expected answers are: no credentials, `401`; an Application Password of a user who is not an administrator, `403`; a foreign `Origin`, `403`.

## Related reading

- [Custom REST routes](CUSTOM_API_ENDPOINTS.md) lists the routes the server can reach.
- [Notification system](NOTIFICATION_SYSTEM.md) explains how activity and e-mail notifications are decided.
- [Streamable HTTP transport](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports) is the MCP specification for the transport.
- [Application Passwords](https://developer.wordpress.org/advanced-administration/security/application-passwords/) describes the WordPress credential.
