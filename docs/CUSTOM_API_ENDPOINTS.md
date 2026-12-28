# REST routes of the Network

This page lists the REST routes that the Network registers, with their access and purpose.

Paths are relative to `{site_url}/wp-json/`.

Access labels are summaries of the effective implementation. `Internal check`
means that the route callback itself may be public while the controller or
service validates the resource.

## Pending and suspended accounts

The account-containment gate (`iarf_rest_enforce_account_approval()` in
`inc/security-core.php`) runs before permission callbacks on every
`iarf/v1` and `iarf-*/v1` route. A suspended account is refused throughout
with 403 `account_suspended`. A pending account is refused with 403
`pending_approval`, except for registration (`POST register`), account
self-service (`members/me`, privacy status and requests), global search, which
reduces the account to the anonymous projection itself, and the public reads in
`iarf_rest_pending_visitor_read_routes()`: GET reads, and HEAD where a route
declares it, that public pages use (public learning, the calendar and shared
roster links, handbook documents, shared scheduling-poll links). Those run as a signed-out visitor,
so a pending account gets exactly a guest's response. Where a guest would be
asked to sign in (401), a pending account gets 403 `pending_approval`. Writes,
including ones a guest may make, stay refused until approval.

Member data is for signed-in, approved members only. Besides the Network's own
member routes (the directory, its schema and facets, and `members/{slug}`),
BuddyPress (every `buddypress/v1` route) and the WordPress user routes
(`wp/v2/users` and below) refuse requests a client makes over HTTP unless the
account is approved, and so do the reads of topics, tags, the pinned post, a
group's settings and documents, and the calendar's list of groups (`iarf_rest_require_approved_member_data_access()`): 401
`rest_not_logged_in` when signed out, otherwise 403 `pending_approval` or
`account_suspended`. A batch counts as client requests. The Network's own
internal dispatches (`rest_do_request()`), WP-Cron and WP-CLI are not affected.

## BuddyPress and WordPress routes

BuddyPress and WordPress bring their own REST routes, such as `buddypress/v1` and `wp/v2`. This page does not list them. App uploads go through `iarf/v1/media/upload`.

## `iarf/v1`: groups and navigation

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/groups/{id}/settings` | Approved member + group access | Returns details, features, Drive roots, meeting Drive root, hierarchy, and forum themes. |
| `POST` | `iarf/v1/groups/{id}/settings` | Group admin/site admin | Partial settings body: optional `name`, `description`, `status`, `features`, `meeting_gdrive_parent`, compatibility `parent_group_id`. When supplied, `forum_themes` replaces the group's complete theme taxonomy; read first because changes affect navigation, subscriptions, and existing themed activity. Empty names and unsupported statuses are rejected. |
| `GET` | `iarf/v1/groups/{id}/parent-options` | Group admin/site admin | Candidate parent groups. |
| `GET` | `iarf/v1/groups/parent-options` | Logged in | Candidate parents when creating a group. |
| `GET` | `iarf/v1/groups/{id}/parents` | Group admin/site admin | Parent and incoming relationship data. |
| `POST` | `iarf/v1/groups/{id}/parents` | Group admin/site admin | `{ "parent_id": number }`. |
| `DELETE` | `iarf/v1/groups/{id}/parents/{parent_id}` | Logged in + internal relationship check | Remove/cancel relationship. |
| `POST` | `iarf/v1/groups/{id}/parents/{parent_id}/approve` | Logged in + internal relationship check | Approve a pending relationship. `{id}` is child group. |
| `POST` | `iarf/v1/groups/{id}/parents/{parent_id}/reject` | Logged in + internal relationship check | Reject/remove relationship. |
| `POST` | `iarf/v1/groups/{id}/invites` | Group member | `{ "user_id": number }`. |
| `POST` | `iarf/v1/groups/{id}/invites/bulk` | Group member | `{ "user_ids": [number] }`, up to 100 people. Each person is invited once and answered on their own: `{ "results": [{ "user_id", "name", "ok", "code" }] }`, where `code` is the reason for a refusal. |
| `POST` | `iarf/v1/groups/invites/{id}/accept` | Logged in | `{id}` is group ID in current frontend usage. |
| `POST` | `iarf/v1/groups/invites/{id}/reject` | Logged in | `{id}` is group ID in current frontend usage. |
| `POST` | `iarf/v1/groups/{id}/add-member` | Group admin/site admin | Directly add `{ "user_id": number }`. |
| `POST` | `iarf/v1/groups/{id}/add-members` | Group admin/site admin | Directly add `{ "user_ids": [number] }`, up to 100 people, answered as `iarf/v1/groups/{id}/invites/bulk` answers. |
| `POST` | `iarf/v1/groups/{id}/contact-entries/{entry_id}/restore` | Whoever may edit the entry; a deleted entry is a 404 to anyone who may not see it | Restores a history entry deleted with `DELETE` while the daily job has not purged it. `{ "expected_revision": number }` takes the `revision` the delete reply gave. A kept entry or a stale revision answers `contacts_conflict` (409). |
| `GET` | `iarf/v1/groups/{id}/rosters/{roster_id}/metadata` | Group access | Get network-owned roster metadata, currently the sanitized rich-HTML `description`. |
| `POST` | `iarf/v1/groups/{id}/rosters/{roster_id}/metadata` | Group admin/site admin | Save `{ "description": string }` as sanitized rich HTML without modifying the calendar plugin schema. |
| `DELETE` | `iarf/v1/groups/{id}/members/{user_id}` | Group admin/site admin | Remove member. |
| `POST` | `iarf/v1/groups/{id}/members/{user_id}/promote` | Group admin/site admin | `{ "role": "admin" }` or supported BuddyPress role. |
| `GET` | `iarf/v1/groups/{id}/pages` | Group access | List custom group pages. |
| `POST` | `iarf/v1/groups/{id}/pages` | Group admin/site admin | Create page: `title`, `content`, `page_type`, `custom_link`, `parent_id`, `code_mode`. |
| `POST` | `iarf/v1/group-pages/{id}` | Page's group admin/site admin | Update page using create fields. |
| `DELETE` | `iarf/v1/group-pages/{id}` | Page's group admin/site admin | Permanently delete page. |
| `POST` | `iarf/v1/groups/{id}/pages/reorder` | Group admin/site admin | Array of `{id, menu_order, parent_id}`. |
| `POST` | `iarf/v1/groups/{id}/nav-order` | Group admin/site admin | `{ "order": [slugs], "names": {slug: displayName} }`. |
| `POST` | `iarf/v1/groups/{id}/forum/move` | Group admin/site admin | `{ "old_slug": "theme-slug" }`; removes theme from matching activity. |
| `GET` | `iarf/v1/groups/{id}/gdrive/search?q=...` | Site admin | Search Google Drive folders. |
| `GET` | `iarf/v1/admin/groups-drive` | Site admin | List group Drive configuration. |
| `POST` | `iarf/v1/admin/groups/{id}/drive` | Site admin | Configure `gdrive_folders` and `docs_enabled`. |
| `POST` | `iarf/v1/admin/docs-access` | Site admin | `{ "open_to": "anyone|members" }`: who may open the group Documents of sites that follow the site. |

## `iarf/v1`: group documents

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/groups/{id}/docs?folder_id={id}` | Approved member + group access | List root or child folder. |
| `POST` | `iarf/v1/groups/{id}/docs/folder` | Group member | `{ "name": "...", "parent_id": "..." }`. |
| `POST` | `iarf/v1/groups/{id}/docs/create-file` | Group member | `{ "name": "...", "type": "doc|sheet", "parent_id": "..." }`. |
| `POST` | `iarf/v1/groups/{id}/docs/upload` | Group member | Multipart `file`, optional `parent_id`. |
| `DELETE` | `iarf/v1/groups/{id}/docs/{file_id}` | Group member; the folder's choice decides (see below) | Trash the Drive item. |
| `POST` | `iarf/v1/groups/{id}/docs/{file_id}/rename` | Group member; the folder's choice decides (see below) | `{ "name": "..." }`. |
| `POST` | `iarf/v1/groups/{id}/docs/{file_id}/move` | Group member; the choice of the folder it leaves and of the folder it goes to decides | `{ "new_parent_id": "..." }`. |
| `POST` | `iarf/v1/groups/{id}/docs/access` | Group admin or site admin | `{ "open_to": "anyone|members|" }`; a blank value follows the site. |
| `POST` | `iarf/v1/groups/{id}/docs/{file_id}/change-policy` | Group admin or site admin; folders only | `{ "policy": "admins|members_own|all_members|inherit" }`: who may change the items in the folder. |
| `POST` | `iarf/v1/groups/{id}/docs/sharing/retry` | Group admin or site admin | `{ "user_id": 12 }`: asks Google again for a member whose grant or removal was refused. A 404 when nothing waits for that member. |
| `POST` | `iarf/v1/groups/{id}/docs/{file_id}/share` | Group member; a reader link where links are open needs a manager | Returns the file's read-only link. Files only. |
| `DELETE` | `iarf/v1/groups/{id}/docs/{file_id}/share` | Group admin/moderator or site admin | Takes Google's public link off the item. |

## `iarf/v1`: meetings

Group meeting view access requires the meetings feature and membership. Group
admins/moderators/site admins can manage.

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/groups/{id}/meetings` | Meeting view access | Query `scope=all|upcoming|past`, optional `type_id`. |
| `POST` | `iarf/v1/groups/{id}/meetings` | Group manager | Create scheduled or polling meeting. See agent reference. |
| `GET` | `iarf/v1/groups/{id}/meetings/{meeting_id}` | Meeting view access | Full meeting with artifacts. |
| `PUT/PATCH/POST` | `iarf/v1/groups/{id}/meetings/{meeting_id}` | Group manager | Partial update. |
| `DELETE` | `iarf/v1/groups/{id}/meetings/{meeting_id}` | Group manager | Delete meeting and linked resources handled by service. |
| `POST` | `iarf/v1/groups/{id}/meeting-drafts/{draft_id}/publication/retry` | Group manager | Take a failed publication's draft again and queue it, when the draft has not changed. |
| `POST` | `iarf/v1/groups/{id}/meeting-drafts/{draft_id}/publication/resolve` | Group manager | Body `action`: `resume` runs the stopped step again; `abandon` removes what the publication made, keeps any Google Drive folder and e-mail already sent, and returns the draft to editing. |
| `GET` | `iarf/v1/groups/{id}/meeting-types` | Meeting view access | List group-local meeting types. |
| `POST` | `iarf/v1/groups/{id}/meeting-types` | Group manager | Create type. |
| `PUT/PATCH/POST` | `iarf/v1/groups/{id}/meeting-types/{type_id}` | Group manager | Update type. |
| `DELETE` | `iarf/v1/groups/{id}/meeting-types/{type_id}` | Group manager | Delete type and clear it from meetings. |
| `POST` | `iarf/v1/groups/{id}/meetings/{meeting_id}/artifacts` | Group manager | Create a Google file, copy a Drive file, create a Drive shortcut, link an existing Drive file in place with `gdrive_file_id` + `link_existing: true`, or add an external artifact. In-place links need no meeting Drive folder and retain the original permissions. |
| `POST` | `iarf/v1/groups/{id}/meetings/{meeting_id}/artifacts/upload` | Group manager | Multipart artifact upload. |
| `PUT/PATCH/POST` | `iarf/v1/groups/{id}/meetings/{meeting_id}/artifacts/{artifact_id}` | Group manager | Update `title`, `kind`, `shared_with_calendar`, `sort_order`. |
| `DELETE` | `iarf/v1/groups/{id}/meetings/{meeting_id}/artifacts/{artifact_id}` | Group manager | Delete artifact. |
| `GET` | `iarf/v1/groups/{id}/meetings/{meeting_id}/artifacts/{artifact_id}/download` | Meeting view access | Download local artifact. |
| `POST` | `iarf/v1/groups/{id}/meetings/{meeting_id}/calendar` | Group manager | Publish. Optional `calendar_audience`, `share_zoom_with_calendar`, `calendar_category_id`. |
| `PUT` | `iarf/v1/groups/{id}/meetings/{meeting_id}/calendar` | Group manager | Sync existing calendar event. |
| `DELETE` | `iarf/v1/groups/{id}/meetings/{meeting_id}/calendar` | Group manager | Unpublish calendar event. |
| `POST` | `iarf/v1/groups/{id}/meetings/{meeting_id}/activity` | Group manager | Republish or refresh the group feed meeting card. Optional `send_email_notifications`, default false; `disable_email_notifications` compatibility inverse. |

Meeting create fields:

```text
title                       required
description                 rich HTML
type_id                     optional
schedule_mode               date | poll
start_at                    required for date mode; UTC timestamp recommended
timezone                    IANA timezone
duration_minutes            default 60
storage_provider            gdrive | local
gdrive_parent_id            optional
create_agenda               boolean
generate_zoom               boolean, scheduled future meetings only
export_to_calendar           boolean
calendar_audience            network_members | public
share_zoom_with_calendar     boolean
calendar_category_id         optional number
notify_all                  boolean
send_email_notifications     boolean, default true
disable_email_notifications  compatibility inverse flag
poll                        required for poll mode
```

## `iarf/v1`: replies to meetings and events

The replies are the signed-in member's own answers to "Are you coming?" for a group meeting, a private meeting or a
calendar event that asks for them. `{kind}` is `meeting`, `private_meeting` or `event`; an event published from a meeting
answers as that meeting. Every route answers with the same body: `start_at` (the start the replies are for, in UTC), the
member's `answer` (or `null`), `earlier_answer` for an answer given for an earlier start, `counts` of `yes`, `maybe` and
`no` for everybody who may see the gathering, and `open`. Organisers also get `people` (name, picture and answer, in answer
order) and `waiting`, the number asked who have not answered yet. An unknown gathering, one the member may not see and one
with no replies give the same `404 attendance_not_found`.

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/attendance/{kind}/{id}` | Approved account who may see the gathering | Reads the body above. Nothing is changed. |
| `PUT` | `iarf/v1/attendance/{kind}/{id}` | Approved account who is asked to answer | `{ "answer": "yes" \| "maybe" \| "no", "start_at": RFC 3339 time }`, where `start_at` is the start the member saw. Replaces the member's answer for that start. Refusals: `403 attendance_not_asked`; `409 attendance_closed` once the gathering has started or was cancelled; `409 attendance_moved`, with `data.start_at` for the start that counts now; `503 attendance_unavailable`, when the replies could not be read or saved. |
| `DELETE` | `iarf/v1/attendance/{kind}/{id}` | Approved account who is asked to answer | Takes back the member's answer, for whichever start it was given. Nothing to take back is fine. A gathering that has started or was cancelled refuses it as `PUT` does. |

## `iarf/v1`: first steps and the groups for new members

Administrators choose the groups that a member joins when the account is approved. Joining is quiet: it sends no mail and no
notification, and a member is joined once, at approval. For 30 days after approval a member sees a short list of first steps:
a photo, a group, and how often group mail comes. `POST` marks a step done; `all` hides the list.

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/members/me/first-steps` | Approved account | Reads the first steps: `show`, `photo`, `groups` (`done` and `joined`, or `null` on a site without groups) and `email` (`done` and `frequency`). Nothing is changed. |
| `POST` | `iarf/v1/members/me/first-steps` | Approved account | `{ "done": "email" \| "all" }`. Marks the step done and answers with the same body. A save that fails answers `503`. |
| `GET` | `iarf/v1/admin/new-member-groups` | Administrators (`manage_options`) | Reads `chosen`, the group numbers in the order they are joined, and `groups`: every group of the site by name, with `id`, `name` and `status` (`public`, `private` or `hidden`). |
| `PUT` | `iarf/v1/admin/new-member-groups` | Administrators (`manage_options`) | `{ "group_ids": [19, 4] }`, at most 20 numbers; a repeated number counts once. Needs the REST nonce and an `Idempotency-Key` header of 16 to 128 letters, digits, dots, colons, underscores or hyphens. Goes through the administrative command `system.new-member-groups.update`. A group that does not exist refuses the whole list with `400`, and nothing is saved. Members already approved are not joined to anything. |

The answers on these routes are private and never cached.

## `iarf/v1`: sign-up review

Reviewers approve or reject the accounts that wait for approval. An administrator gives the `iarf_review_sign_ups` capability to approved members, and administrators review as well. Each new sign-up is mailed to the reviewers. A reviewer sees only accounts that are really waiting, and of each one's profile only the fields that are public or for logged-in members. Any other account, whether approved, suspended, an administrator's, the reviewer's own or one that has published something, answers `404 sign_up_not_found` with the same body, so nothing shows that it exists. A reviewer who is suspended or loses the capability loses every route at once. Approval sends the welcome mail; rejecting deletes the account.

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/sign-ups` | Reviewers and administrators | Query `page`, from 1. Reads `people`, 20 to a page, the longest wait first: `id`, `name`, `email`, `registered` and `address_state` (`unconfirmed`, `confirmed` or empty). Also `page`, `total` and `total_pages`. |
| `GET` | `iarf/v1/sign-ups/{id}` | Reviewers and administrators | Reads one waiting account: `name`, `email`, `registered`, `address_state`, `xprofile_groups` (the profile fields a reviewer may see, with their values) and `kept_private` (the names of filled-in fields a reviewer may not see, never their values). |
| `POST` | `iarf/v1/sign-ups/{id}/approve` | Reviewers and administrators | Approves the account and sends the welcome mail. Answers `success`, `email_sent` and `email_status`. If someone decided first, answers `409 sign_up_decided`. |
| `POST` | `iarf/v1/sign-ups/{id}/reject` | Reviewers and administrators | Deletes the account and answers `success`. If someone decided first, answers `409 sign_up_decided`. |
| `GET` | `iarf/v1/admin/sign-up-reviewers` | Administrators (`manage_options`) | Reads `reviewers`: the `id`, `name` and `avatar` of each reviewer. |
| `PUT` | `iarf/v1/admin/sign-up-reviewers` | Administrators (`manage_options`) | `{ "user_ids": [7, 12] }`, at most 20 numbers; a repeated number counts once. Needs the REST nonce and an `Idempotency-Key` header, as for the new-member groups. Goes through the administrative command `system.sign-up-reviewers.update`. An unknown account, one that is not approved, or an administrator or moderator refuses the whole list with `400 sign_up_reviewers_invalid`, and nothing changes. Holders left off the list lose the capability. |

The answers on these routes are private and never cached.

## `iarf-polls/v1`: scheduling polls

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `POST` | `iarf-polls/v1/polls` | Logged in; group members for group polls | Create a standalone scheduler poll and idempotent activity card. Optional `publish_activity: false`. Meeting-linked polls must be created through the meeting endpoint. Response includes `activity_id` or publication `warnings`. |
| `GET` | `iarf-polls/v1/polls/{id}` | Resource-level view check | Optional `participant_key`. |
| `PUT/PATCH` | `iarf-polls/v1/polls/{id}` | Creator, group manager, or site admin | Partial update. |
| `DELETE` | `iarf-polls/v1/polls/{id}` | Creator, group manager, or site admin | Delete standalone poll and responses. Meeting-linked poll deletion is owned by meeting deletion. |
| `POST` | `iarf-polls/v1/polls/{id}/responses` | Resource-level view check | `{participant_key?, participant_name?, selected_options: [values]}`. |
| `DELETE` | `iarf-polls/v1/polls/{id}/responses/{response_id}` | Poll manager | Delete response. |
| `POST` | `iarf-polls/v1/polls/{id}/call-date` | Poll manager | `{ "option_value": "..." }`. |
| `GET` | `iarf-polls/v1/public/{slug}/{token}` | Valid public token | Optional `participant_key`. Requires `require_login=false` for guests. |
| `POST` | `iarf-polls/v1/public/{slug}/{token}/responses` | Valid public token | Guest or logged-in response. |
| `GET` | `iarf/v1/groups/{id}/polls` | Group access + poll view checks | List visible scheduler poll summaries for group. |

Scheduler poll create fields:

```json
{
  "title": "required",
  "description": "rich HTML",
  "bp_group_id": 0,
  "publish_activity": true,
  "poll_options": ["YYYY-MM-DD HH:mm"],
  "settings": {
    "require_login": true,
    "allow_vote_editing": true,
    "timezone": "UTC",
    "duration_minutes": 60
  }
}
```

## `iarf/v1`: activity, topics, and inline polls

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `POST` | `iarf/v1/activity` | Logged in + context access | Preview or publish activity, reply, share, or inline poll. Root group posts use canonical `group_id`; `primary_item_id` is reply-only. Supports dedicated `title`, configured `theme`, tags, attachments, immutable `notification_audience`, `grant_guest_access` (only `true` counts: the author's yes to giving each mentioned non-member access to a private group discussion, past and future posts included; without it the text is posted and no one is granted), explicit `notification_mode=normal\|none\|notify_all`, caller-stable `idempotency_key`, and non-mutating `dry_run`. `grant_guest_access: true` is the author's answer to the guest question: each non-member mentioned in a private group discussion may read, reply and follow in it, past and future posts included. Without it the mention is text only and grants nothing. Only group admins and moderators can grant. A reply takes the same answer, and its mention scan grants under the root post's topic title. Unknown/ignored fields and conflicting targeting are rejected. A write returns resolved group/title/action/theme/notification/permalink plus `context_path`. Manual resource-owned cards remain restricted to their resource endpoint. |
| `POST` | `iarf/v1/activity/{id}` | Author or group/site admin | Update content and attachments (author only); topic, tags and theme. A theme change applies to this post; the other posts of its topic and the topic index follow only for a group or site admin. `notification_audience` cannot be changed after publication (`409`). `grant_guest_access` is the author's answer to the guest question for the mentions in this version: only `true` counts, and an edit without it clears the mark for mentions still to be processed. Grants already made stay. |
| `GET` | `iarf/v1/activity/{id}/context` | Logged in | Resolve and verify activity context, including owning group/topic. Read the returned `context_path` immediately after creation. |
| `POST` | `iarf/v1/media/upload` | Logged in approved app member | Multipart `file`; stores in the per-user app media folder, records Network media ownership metadata, queues Network-owned image/diagram derivatives, and returns a WordPress REST media item enriched with derivative and viewer metadata when ready. Static `.svg` diagrams are accepted and sanitized before storage. |
| `GET` | `iarf/v1/media/{id}/derivative/{profile}` | Internal check | Serves a Network-owned image or diagram derivative (`thumbnail`, `medium`, `large`, `card`) through visibility-aware access checks. Public sources may resolve anonymously; member/group/private sources require the matching app access. |
| `GET` | `iarf/v1/groups/{id}/topics` | Approved member + service filtering | List group topics. |
| `GET` | `iarf/v1/groups/{id}/topics/shared-thread` | Logged in | Query `topic`, optional `root_id`. The response `guests` lists active guests (`user_id`, `display_name`, `mention_name`, `since`) to group admins, moderators and site admins, oldest grant first; banned people are left out; other viewers get `[]`. `can_manage_guests` (boolean) is `true` only for those managers in a group that is not public; the client asks about guest access before a mention only then. |
| `POST` | `iarf/v1/groups/{id}/topics/move-theme` | Group admin/site admin | `{ "topic": "...", "theme": "..." }`; uses an exact configured group-theme slug (or General), reclassifies the complete topic, and never moves it between groups. |
| `POST` | `iarf/v1/groups/{id}/topics/notify-all` | Group admin/site admin | `{ "title": "...", "enabled": true }`. |
| `POST` | `iarf/v1/groups/{id}/topics/revoke-guest` | Group admin/moderator/site admin | `{ "topic": "...", "user_id": 42 }` removes one guest's access to that discussion and stops that person following its root posts. Other guests are unchanged. `404` when the person has no guest access. |
| `GET` | `iarf/v1/tags` | Approved member | List all activity tags. |
| `GET` | `iarf/v1/tags/{tag}/topics` | Approved member | Topics matching tag. |
| `GET` | `iarf/v1/activity/topics?heading={theme}` | Approved member | Global topic index. |
| `DELETE` | `iarf/v1/topics` | Topic author/group admin/site admin | JSON body `{ "title": "...", "group_id": number|null }`. |
| `POST` | `iarf/v1/activity/pin` | Context manager | `{ "activity_id": number, "context": "...", "group_id": number? }`. |
| `GET` | `iarf/v1/activity/pinned` | Approved member | Query `context`, optional `group_id`. |
| `POST` | `iarf/v1/activity/subscribe` | Logged in | `{ "id": activity_id }`; toggles. |
| `POST` | `iarf/v1/activity/{id}/move` | Group/site admin | `{ "topic": "...", "flatten": boolean }`; re-parents the activity subtree into an existing topic inside its current group/sitewide context. It never moves activity between groups. |
| `POST` | `iarf/v1/activity/{id}/notify-all` | Group/site admin | `{ "enabled": boolean }`. |
| `POST` | `iarf/v1/activity/{id}/change-theme` | Group/site admin | `{ "theme": "..." }`; validates an exact group/global configured slug (or General), resolves replies to their root, and reclassifies the same-context topic without changing group ownership or title. |
| `GET` | `iarf/v1/activity/{id}/likes` | Public | List activity likes. |
| `GET` | `iarf/v1/themes/subscriptions` | Logged in | List current user's theme subscriptions. |
| `POST` | `iarf/v1/themes/subscribe` | Logged in | `{ "slug": "...", "context": "..." }`; toggles. |
| `POST` | `iarf/v1/activity-polls/vote` | Logged in | `{ "poll_id": number, "option_ids": [number] }`. |
| `GET` | `iarf/v1/activity-polls/{id}` | Public route + group privacy check | Inline poll data. |

### Safe activity-authoring contract

The dedicated `title` is a separate field from the content and from BuddyPress's
generated `activity_action`. The legacy `iarf_topic_title` is accepted as an alias,
and it must match `title` when both are sent. Do not simulate a title with a
bold opening paragraph. For a root group post, `group_id` is the destination;
`primary_item_id` identifies the root activity only for
`type: "activity_comment"`. The compatibility pair
`component: "groups"`/`item_id` and alias `iarf_topic_title` remain available to
the Network frontend, but new MCP clients should use the canonical fields.

Themes are broad editorial lanes configured by administrators for navigation
and subscriptions. Titles name individual discussions; tags are narrower
cross-cutting labels. Read `GET /iarf/v1/groups/{group_id}/settings` and select
an exact `iarf_settings.forum_themes[].slug` for a group post, or read
`GET /iarf/v1/admin/settings/global` and select an exact
`forum_themes[].slug` for a sitewide post. Omit `theme` for General. Preview and
create reject stale or invented slugs and return the resolved theme label,
description, colour, and scope.

Pass `dry_run: true`, or use MCP `iarf_preview` at `/iarf/v1/activity`, to
validate/render the complete proposal without creating an activity, poll,
notification, rate-limit entry, or idempotency record. `notification_mode`
controls delivery explicitly: `normal` follows preferences and topic settings;
`none` suppresses initial, reply, and mention delivery for this activity only;
`notify_all` requires group-administrator or site-admin authority. Identical retries
with the same actor and 16–128 character `idempotency_key` return the original
activity; changed input conflicts. Verify the returned `context_path` rather
than retrying after an uncertain response.

### SVG diagram media

SVG is enabled only through the two Network-owned upload endpoints above. The generic WordPress upload MIME list deliberately excludes SVG so another upload path cannot bypass the sanitizer. Upload processing rejects active content, XML entities and document types, `foreignObject`, remote resources, animation, excessive complexity, invalid dimensions, and oversized embedded raster data. The sanitized static SVG—not the submitted bytes—becomes the canonical original.

The sanitizer is the `enshrined/svg-sanitize` package, installed in the plugin's `vendor` directory by `composer install --no-dev`.

Media responses identify these items with `iarf_media_kind: "diagram"` and expose a canonical `iarf_viewer_url` plus an attachment-forced `iarf_download_url`. Activity attachments carry the corresponding `media_kind`, `viewer_url`, `download_url`, dimensions, aspect ratio, alt text, and caption fields. Feed clients should contain rather than crop diagram previews and open the canonical viewer URL in the diagram viewer.

Raster versions (the `thumbnail`, `medium`, `large` and `card` profiles, and the e-mail profile) need the `resvg` renderer, version 0.40.0 or newer. Set its path with `IARF_RESVG_PATH`. Each render is limited to 12 million pixels and is stopped after 20 seconds (through `timeout` where that command is installed). A stopped or oversized render is refused, and the vector fallback is kept.

The sanitizer polices the document first, so the policy removes what it drops (`data-*` attributes, at-rules such as `@media` and `@keyframes` with their contents, and stylesheet text that fails the static checks), then resolves static CSS custom properties such as `fill="var(--paper)"` into literal values from what remains, and polices the result again whenever resolution changed it. A dark-mode block therefore cannot replace a light value, and the stored file is always the policed document. Resolution works on the parsed tree, so a value is only ever text. It is bounded to 1 MiB of expanded text, 10,000 substitutions and 16 levels of nesting; an SVG beyond those limits is refused. The derivative builder applies the same policy to each previously uploaded SVG before rasterizing it, in an empty directory of its own, and its vector profile is that policed copy. Rasterization explicitly maps generic families to DejaVu Sans, Serif, and Sans Mono on Linux (Arial, Times New Roman, and Courier New on Windows); the production preflight verifies that resvg can discover those fonts. Raster output from a non-trivial SVG must also pass a small-image entropy check. Paint fallback warnings, missing-font warnings for text-bearing SVGs, or a near-uniform PNG fall back to the safe vector profile instead of becoming a canonical/email raster. If a compatible `resvg` is unavailable, browser profiles remain SVG and email rendering substitutes an “available in the app” notice. SVG delivery includes `nosniff`, a restrictive Content Security Policy, same-origin resource policy, and the normal Network visibility/signature checks.
| `POST` | `iarf/v1/submit-article` | Logged in | `{ "title": string, "content": string, "featured_image"?: address }`. Stores a pending post and tells the address for articles (`iarf_network_article_review_address`). |

Network media CLI helpers:

- `wp iarf-network-media status`: report the active media backend, storage configuration, SVG sanitizer availability, and the detected `resvg` path/version/compatibility.
- `wp iarf-network-media audit-app-media --limit=50 --cursor=0`: dry-run classify existing `iarf-app-media`/legacy activity attachments by owner, usage, visibility, group, and linked object.
- Add `--write` to `audit-app-media` only after reviewing the dry-run output. Classified image attachments are then queued onto the Network-owned derivative pipeline instead of delegating primary image handling to the shared platform worker.
- A picture whose small versions could not be made after five attempts is `failed`, and looking at it does not try again. `wp iarf-network-media audit-app-media --write --derivative-status=failed` queues such pictures, and `wp iarf-network-media audit-meeting-artifacts --write --status=failed` those among the files of meetings. A row that is `queued` while its `queued` field is false has lost its job; add `--force` to queue it.

## `iarf-lms/v1`: courses

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf-lms/v1/courses` | Public route | Optional `scope`; service filters by current user and status. Explicit `first_session_time`, `last_session_time`, and `next_session_time` aliases are RFC 3339 UTC. With `scope=all` each course also carries `upcoming_occurrences`: one row per time slot from the published snapshot (for every reader, managers included), still running or starting within 12 months, at most 100 per course, without untimed sessions; fields `session_id`, `occurrence_id` (0 for a single session), `title`, `session_title`, `start_time` (RFC 3339 UTC), `duration_minutes` and `permalink`. The E-Learning Calendar view (`/network/courses/?view=calendar`) reads it. |
| `POST` | `iarf-lms/v1/courses` | LMS instructor | Create course. Requires non-empty `title`; validates `type`, `status`, and non-negative `max_enrollment`. Published courses ensure an idempotent activity card; optional `publish_activity: false`. Response includes `activity_id` and publication `warnings` when applicable. |
| `GET` | `iarf-lms/v1/courses/{id}` | Visibility policy | Returns published/archived overviews allowed for the viewer, redacts inherited child content without access, and includes `capabilities` plus `time_contract`. Syllabus `start_time` is canonical UTC; `start_time_local` is display-only in the course timezone. Drafts are owner/admin-only. |
| `PUT/PATCH/POST` | `iarf-lms/v1/courses/{id}` | Instructor/site-admin route check | Partial course update with validation. Published status ensures/synchronizes the publication card; moving out of published removes it. |
| `DELETE` | `iarf-lms/v1/courses/{id}` | Instructor/site-admin route check | Delete course, publication activity, and linked resources. |
| `POST` | `iarf-lms/v1/courses/{id}/image-import` | Instructor/site-admin route check | Import/select one cover from `attachment_id`, `gdrive_file_id`, HTTPS `source_url`, or `content_base64`; guarded assignment returns attachment metadata and the new course revision. |
| `GET` | `iarf-lms/v1/courses/{id}/syllabus?context=edit` | Instructor/site-admin route check | Exact writable syllabus snapshot with numeric course revision and syllabus SHA guards. Optional `include_schema=true`. |
| `GET` | `iarf-lms/v1/courses/{id}/syllabus/schema` | Instructor/site-admin route check | Focused replacement, single-item PATCH, bulk PATCH, item, occurrence, contributor, and attachment schemas. |
| `PATCH` | `iarf-lms/v1/courses/{id}/syllabus/items/{syllabus_id}` | Instructor/site-admin route check | Losslessly patch one item with direct writable fields or a `changes` envelope plus `expected_revision`; `dry_run` previews. |
| `PATCH` | `iarf-lms/v1/courses/{id}/syllabus/items` | Instructor/site-admin route check | Atomically apply `{patches:[{id,changes}]}` while preserving every untouched item and course material. |
| `POST` | `iarf-lms/v1/courses/{id}/syllabus/preview` | Instructor/site-admin route check | Strictly validate a full replacement and return create/update/delete, external-effect, and revision details without mutation. |
| `POST` | `iarf-lms/v1/courses/{id}/syllabus` | Instructor/site-admin route check | Intentional full replacement requiring both `{items, course_materials}` arrays. `dry_run: true` is equivalent to preview. Prefer focused item PATCH for small edits. |
| `POST` | `iarf-lms/v1/courses/{id}/publication-requests` | Instructor/site-admin route check | Preflight and queue an immutable candidate with `expected_revision`; `zoom_policy` is `required` (default) or explicit `defer`. |
| `GET` | `iarf-lms/v1/courses/{id}/publication` | Instructor/site-admin route check | Current revision publication status with `terminal`, `poll_after`, `current`, retry semantics, and `recommended_action`. |
| `GET` | `iarf-lms/v1/courses/{id}/publication-requests/{revision_id}` | Instructor/site-admin route check | Historical/current candidate and job status; superseded revisions are terminal and have no scheduled retries. |
| `GET` | `iarf-lms/v1/courses/{id}/enrollments` | Instructor/admin, otherwise enrolled user gets limited data | List enrollments. |
| `POST` | `iarf-lms/v1/courses/{id}/enrollments/{user_id}` | Instructor/site-admin route check | `{ "status": "active|pending|completed|dropped" }`. Changes the status of an existing enrollment and answers `{ "success": true, "status": … }`. It never creates one: a user with no enrollment gets `404 not_enrolled` (they enroll through `/enroll`), and a missing course gets `404 not_found`. |
| `POST` | `iarf-lms/v1/courses/{id}/management/enrollments` | Course manager or site administrator, published course | `{ "user_ids": [1, 2] }`, up to 100 approved members. Answers `{ results: [ { user_id, name, ok, code? } ] }`; each person added gets one email. Nobody who left or was removed is added again. |
| `GET` | `iarf-lms/v1/courses/{id}/management/registers` | Register access: the course manager, site administrators, and staff who may grade and see participant identities | The sessions of the published plan, each with its register state, totals and whether it is open. Anyone else gets 403 `register_forbidden`. |
| `GET` | `iarf-lms/v1/courses/{id}/management/registers/{session_id}` | Register access | One session's register: its people, their marks and minutes, and the `revision` to send back when saving. |
| `PUT` | `iarf-lms/v1/courses/{id}/management/registers/{session_id}` | Register access | `{ "revision": number, "marks": [{ "user_id": number, "present": true, false or null, "minutes": 0 to 1440 or null }] }`, 1 to 1000 marks. Only the people listed change; `present: null` takes a mark away; `minutes: null` means the planned length. Saves open an hour before the session starts (409 `register_not_open` before that); a stale `revision` answers 409 `register_changed`. |
| `DELETE` | `iarf-lms/v1/courses/{id}/management/registers/{session_id}` | Register access | Removes the session's register and its marks. Takes `revision` as a query parameter; a stale one answers 409 `register_changed`. |
| `GET` | `iarf-lms/v1/courses/{id}/activity` | Logged in + course discussion access | Query `page`, `per_page`, and `type=announcement` for the posts tagged `type:announcement`; finds activities tagged `course-{id}`. Answers `{ activities, has_more }`, where `has_more` is true when another page exists, even if the reader may not see some posts of this page. Public course content does not make discussions anonymous. |
| `GET` | `iarf-lms/v1/courses/{id}/attachments/{attachment_id}/download` | Inherited course access | Serves or redirects a course material after applying the parent course policy. |
| `GET` | `iarf-lms/v1/courses/{id}/syllabus/{syllabus_id}/download/{media\|subtitle}` | Inherited course access | Serves a syllabus recording or subtitle after applying the parent course policy. |
| `POST` | `iarf-lms/v1/courses/{id}/enroll` | Logged in | Enroll current user. |
| `POST` | `iarf-lms/v1/courses/{id}/progress` | Logged in | `{ "syllabus_id": number, "completed": boolean }`. |
| `GET` | `iarf-lms/v1/me/course-work` | Approved member, own data only | No arguments; never cached. `items` are the person's open activities across their courses, soonest due first: `kind` is `in_progress`, `start`, `retry` or `returned` (returned in the last 14 days), with `effective_due_at`, `timed`, `attempt_id` and `returned_at`. `grading` lists the courses the person may grade that have work waiting, with `waiting` and `oldest_submitted_at`; no learner is named. `incomplete` is true when a course could not be read and its items are left out. A failed database read answers 500. |
| `GET` | `iarf-lms/v1/import/candidates` | LMS instructor | List importable library courses. |
| `POST` | `iarf-lms/v1/import/execute` | LMS instructor | `{ "library_item_id": number }`. |
| `GET` | `iarf-lms/v1/settings` | Public | Returns `intro_html`. |
| `POST` | `iarf-lms/v1/settings` | Site admin | Update `intro_html`. |
| `POST` | `iarf-lms/v1/webhooks/zoom` | Public webhook | Zoom webhook handler. |
| `GET` | `iarf-lms/v1/admin/zoom-settings` | Site admin | Read Zoom settings. |
| `POST` | `iarf-lms/v1/admin/zoom-settings` | Site admin | Update Zoom settings. |
| `GET` | `iarf-lms/v1/admin/instructors` | Site admin | List designated LMS instructors. |
| `POST` | `iarf-lms/v1/admin/instructors` | Site admin | `{ "user_id": number }`. |
| `DELETE` | `iarf-lms/v1/admin/instructors/{id}` | Site admin | Remove instructor designation. |

Course detail responses recompute `download_available` for course, session and
occurrence materials from the same source selection used by the download
endpoint. When it is `false`, retain the material's title and description and
show an unavailable status. A projected `download_url` alone does not establish
availability. Document choices keep their independently resolved file actions;
downloads still enforce the course policy and source readiness at execution.
This metadata does not verify provider bytes.

LMS method semantics are route-specific:

- `PUT`, `PATCH`, and `POST` on `/courses/{id}` are partial metadata updates;
  omitted course fields are preserved.
- `/courses/{id}/syllabus/items/{id}` and `/syllabus/items` support focused
  PATCH. The collection `/courses/{id}/syllabus` still accepts `POST` only and
  replaces the ordered syllabus plus course materials.
- A supplied syllabus-item `contributors[]` is an ordered full replacement for
  that item. Omit it to preserve the exact assignment; send `[]` to restore
  parent/course fallback. There is no per-contributor PATCH route.
- Preview is always side-effect free: it does not write the database or call
  Zoom, calendar, library, or notification services.

Syllabus writes use canonical fields such as `start_time`, `duration`,
`manual_zoom_url`, and `publish_to_calendar`. Storage/generated GET fields such
as `start_date`, `duration_minutes`, `zoom_join_url`, `calendar_event_id`, and
`recording_url` are rejected with a field path and replacement hint. Attachment
row `id` is also read-only; use `library_item_id` when linking a library item.
Unknown nested fields, duplicate IDs, and IDs belonging to another course are
rejected before any deletion or external call.

Syllabus items expose exact `contributors[]` plus read-only
`effective_contributors[]`. Occurrences inherit their parent's effective team
when exact assignments are empty; top-level items inherit the course roster.
Every session contributor must already exist on that roster and reference a
canonical Library author. Course-level access and notification toggles are not
patchable through session assignments.

LMS timestamp contract:

- `start_time` is the canonical RFC 3339 UTC instant, for example
  `2026-07-18T17:00:00Z`. Round-trip it unchanged to preserve the meeting time.
- `start_time_local` is the same instant rendered in the course `timezone`,
  for example `2026-07-18T19:00:00+02:00` for `Europe/Berlin` during CEST.
- `start_date` is retained only for compatibility. It is UTC database text
  without an offset, not a local wall-clock value, and is rejected on writes.
- Each course response includes a machine-readable `time_contract`. Course
  list fields ending in `_time` are canonical UTC aliases for legacy `_date`
  fields.

Course fields accepted by create/update:

```text
title
description
type: live | self-paced | webinar | series | event
status: draft | published | archived
access_mode: enrollment | members | public
image_url
timezone
manager_user_id (private; administrator reassignment only)
contributors[] (ordered replacement; canonical library_author_id required)
organisers[] (ordered replacement; canonical library_author_id required)
instructor_id (deprecated projection; do not use for management)
instructor_name_override (deprecated projection)
instructor_bio_override (deprecated projection)
instructor_image_override (deprecated projection)
requires_enrollment (legacy write alias; prefer access_mode)
show_in_library
public_preview
content_locking
enable_reminders
is_completed
notify_participants
max_enrollment
```

Course metadata supports PATCH/merge semantics, except `contributors[]` and
`organisers[]`: if supplied, each array replaces that relationship group in
full. Omit an array to leave that group unchanged. Author creation is not
patchable and defaults to duplicate-preview mode; pass `apply=true` explicitly
to create.

`access_mode` controls the course/webinar/series and all of its syllabus nodes,
occurrences, recordings, Zoom credentials, links, and materials:

- `enrollment`: active/completed participants and course managers.
- `members`: any approved, logged-in Network member.
- `public`: anonymous visitors as well as members.

`public_preview` is independent: it exposes only the overview and redacted
syllabus outline for a non-public item. Discussions always require login;
participant lists and notification preferences require enrollment or course-management access, while progress requires enrollment.
Pending accounts are treated as anonymous for public/preview reads and cannot
enroll or use community interactions until approved. The account-containment
gate (see "Pending and suspended accounts" above) runs the public LMS reads
(GET, and HEAD on downloads: catalogue, course by ID or slug, course languages, localizations and
media tracks, downloads, LMS settings, content languages, partner learning,
certificate verification) as a signed-out visitor for a pending account, so the
response is the guest's. Draft-preview and translator grants do not apply while
an account is pending. Every other LMS route answers 403 `pending_approval`.
Existing `requires_enrollment = 1` courses migrate to `enrollment`, while all
other legacy courses migrate to `members` so no existing content is made public.

## `iarf/v1`: types

All routes in this section require site admin.

| Method | Path | Body/query summary |
| --- | --- | --- |
| `GET` | `iarf/v1/admin/member-types` | List member types. |
| `POST` | `iarf/v1/admin/member-types` | `{slug, name, singular_name?, show_label?}`. |
| `DELETE` | `iarf/v1/admin/member-types/{slug}` | Delete custom definition. |
| `GET` | `iarf/v1/admin/member-types/{slug}/members` | List assigned members. |
| `POST` | `iarf/v1/admin/member-types/{slug}/members` | `{user_id, action: "add"|"remove"}`. |
| `GET` | `iarf/v1/admin/group-types` | List group types. |
| `POST` | `iarf/v1/admin/group-types` | `{slug, name}`. |
| `DELETE` | `iarf/v1/admin/group-types/{slug}` | Delete custom definition. `archived` and `subgroup` are reserved. |
| `GET` | `iarf/v1/admin/group-types/{slug}/groups` | List assigned groups. |
| `POST` | `iarf/v1/admin/group-types/{slug}/groups` | `{group_id, action: "add"|"remove"}`. |

## `iarf/v1`: members

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/members/{slug}` | Approved member; `me`: any signed-in account | Full enriched profile. |
| `POST` | `iarf/v1/members/{id}/profile` | Self or admin | `{ "fields": ... }`. |
| `PUT` | `iarf/v1/members/{id}/cover` | Self | `{ "art": "tide" }` for one of the drawn covers, or `{ "position": { "x": 50, "y": 50 } }` (0 to 100) for the picture in use. |
| `POST` | `iarf/v1/members/{id}/cover/picture` | Self | Multipart `file` (JPEG, PNG or WebP by content, at most 10 MB, upright at least 1200×300, at most 50 megapixels for a JPEG and 25 for a PNG or WebP, still pictures only) and optional `x`, `y` (0 to 100, default 50). Keeps fresh WebP copies at 2400 (or the original width if smaller), 1200 and 640 without metadata; answers `{ "cover": <cover> }`. |
| `DELETE` | `iarf/v1/members/{id}/cover` | Self or site admin | Removes the cover picture and returns to the member's usual drawing; answers `{ "cover": null }`. |
| `PUT` | `iarf/v1/members/{id}/recommended-books` | Self | `{ "items": [...], "visibility": "loggedin" }`: up to six books, by Library number or in the member's own words. |
| `GET` | `iarf/v1/members/{id}/account` | Self or admin | `{ email, pending_email, pending_expires_at }`. |
| `POST` | `iarf/v1/members/{id}/account` | Self, or a user with `edit_user` on the target | `{ email, password?, current_password?, cancel_pending_email? }`, or `{ confirm_email_token }` from the link sent to a new address (self only; the link opens `/network/members/{slug}/settings?confirm_email=`, where the member confirms with a click). Self needs `current_password` to change either (checked before the taken-address check); a new email stays pending until confirmed; a new password ends other sessions and application passwords. Admin changes apply directly, clear reset keys and are audited. Members cannot change their own email or password through `/wp/v2/users`, `wp-admin/profile.php` or BuddyPress general settings (`IARF_Account_Credentials_Guard`). |
| `POST` | `iarf/v1/register` | Public | Registration body. |
| `GET` | `iarf/v1/bookmarks` | Logged in | Current user's bookmarks. |
| `POST` | `iarf/v1/bookmarks` | Logged in | Bookmark body. |
| `DELETE` | `iarf/v1/bookmarks/{id}` | Logged in | Delete bookmark. |
| `POST` | `iarf/v1/members/me/group-order` | Logged in | `{ "order": [group_ids] }`. |
| `POST` | `iarf/v1/friends/add` | Logged in | `{ "friend_id": number }`. |
| `POST` | `iarf/v1/friends/accept` | Logged in | `{ "friend_id": number }`. |
| `POST` | `iarf/v1/friends/remove` | Logged in | `{ "friend_id": number, "request_only"?: boolean }`. With `request_only` it declines a request or takes one back, and answers 409 `already_friends` when the friendship has begun. |
| `GET` | `iarf/v1/members/me/group-invites` | Logged in | Pending group invites. |
| `GET` | `iarf/v1/members/me/friend-requests` | Logged in | Friend requests waiting for the caller’s answer. |
| `GET` | `iarf/v1/members/me/topic-invitations` | Logged in | Pending topic invitations. |
| `GET` | `iarf/v1/members/me/notifications` | Logged in | Preference schema v5: top-level `email_frequency`, `push_enabled`, and `in_app_enabled`; message email/push fields; per-group overrides; course/Digest settings; and the `email_subscriptions` projection. Direct email controls exist for `conversation`, `activity`, `scheduling_poll`, Digest whole-envelope delivery, and Calendar delivery pause. Calendar criteria/reminder choices link to their owner; newsletter may be unavailable. Members edit these on `/network/members/{slug}/settings/notifications` (emails link `/network/members/me/settings/notifications`; the older `/notifications?view=settings` address redirects there and must keep working). |
| `POST` | `iarf/v1/members/me/notifications` | Logged in | Partial preference update. Global channel off is a hard ceiling over group overrides. Per-group fields are `email_frequency` (`inherit`, `immediate`, `daily`, `threedays`, `weekly`, or `none`) and nullable `push_enabled`/`in_app_enabled`. The old direct-message `in_app_enabled` field is ignored. `email_subscriptions` accepts boolean `global_optional` and directly configurable stream entries; mandatory `account`, `security`, and `operational_roster` mail cannot be disabled here. |
| `GET` | `iarf/v1/admin/users` | Site admin | Members. `status` is `all`, `pending`, or `address_overdue` (address not confirmed fourteen days after sign-up). |
| `POST` | `iarf/v1/admin/users/{id}/approve` | Site admin | Approve user. |
| `POST` | `iarf/v1/admin/users/{id}/reject` | Site admin | Reject user. |
| `DELETE` | `iarf/v1/admin/users/{id}` | Site admin | Reject/delete user. |

## `iarf/v1`: messaging

All normal messaging routes require login and perform participant/author checks
inside the service.

| Method | Path | Body/query summary |
| --- | --- | --- |
| `GET` | `iarf/v1/messages/thread-with/{ids}` | Find thread with comma-separated participant IDs. |
| `GET` | `iarf/v1/messages/all` | List current user's threads, newest first, fifty at a time. `before` (`updated_at|thread id` of the last thread on the previous page) returns the next page; `search` matches the subject, the last message or a member name. Without either, the first page. |
| `GET` | `iarf/v1/messages/unread-count` | Current user's unread count. |
| `POST` | `iarf/v1/messages` | Send with existing conversation `id` or non-empty `recipients: [user_id]`; `message` is a string, or empty/omitted with a valid positive `attachment_id`. Optional `idempotency_key` protects identical retries. `thread_id` and `recipient_ids` are not send aliases. |
| `GET` | `iarf/v1/messages/thread/{id}` | Read thread. Omit `before_id` or use `0` for the latest page; a positive `before_id` returns older messages, including through MCP query parameters. Omitted or `mark_read=1` also marks the latest page read, as before. `mark_read=0` reads without marking; the app then calls the read route below once the conversation is in view. |
| `DELETE` | `iarf/v1/messages/thread/{id}` | Delete thread for user. |
| `POST` | `iarf/v1/messages/thread/{id}/read` | Mark the thread read for the actor: unread count, read time, email cooldown and read receipt. A non-participant gets 403. |
| `POST` | `iarf/v1/messages/thread/{id}/subject` | `{ "subject": "..." }`. |
| `POST` | `iarf/v1/messages/thread/{id}/leave` | Leave thread. The others see a "left the conversation" line; when nobody else remains, sending to the thread gets 409 `conversation_closed`. |
| `POST` | `iarf/v1/messages/{id}/like` | Toggle message like. |
| `POST` | `iarf/v1/messages/{id}` | `{ "message": "..." }`; author-only edit. |
| `DELETE` | `iarf/v1/messages/{id}` | Author-only single-message delete. |
| `POST` | `iarf/v1/inbound-reply` | Public integration endpoint with internal address/hash validation. |

## `iarf/v1`: email administration and unsubscribe

The administrator routes require `manage_options`. They configure application
policy only; they do not create Workspace aliases/send-as identities, change
DNS, store provider credentials, or mutate the inbound reply mailbox.

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/admin/email/settings` | Site admin | Effective non-secret brand, four identities, ten stream mappings, output-only protected `locks`, and redacted diagnostics. Read before writing. |
| `POST` | `iarf/v1/admin/email/settings` | Site admin | Complete replacement containing `schema_version`, `brand`, `identities`, and `streams`. Never submit `locks`; mandatory streams remain enabled. |
| `PATCH` | `iarf/v1/admin/email/settings` | Site admin | Merge a narrow partial settings update. Protected host values remain authoritative. |
| `GET` | `iarf/v1/admin/email/status` | Site admin | Content-free schema, transport, identity, suppression, reply, bounded delivery/provider observations, and a sanitized notification-catalogue projection with version/validation/counts. Submission status is not inbox-delivery evidence. |
| `GET` | `iarf/v1/admin/email/suppressions` | Site admin | Aggregate readiness and counts only; no recipient hashes, rows, tokens, provider IDs, or mutation. |
| `POST` | `iarf/v1/admin/email/test` | Site admin | Sends one real test through the selected registered stream to the authenticated administrator only. Non-idempotent and limited to three attempts per administrator per hour; no recipient, subject, body, or headers are accepted. |
| `GET` | `iarf/v1/email/unsubscribe?token={opaque-token}` | Public | Non-mutating token inspection and browser confirmation page. It never unsubscribes merely because a scanner followed the URL. |
| `POST` | `iarf/v1/email/unsubscribe?token={opaque-token}` | Public | Idempotent RFC 8058 action. Form body must contain `List-Unsubscribe=One-Click`; login and cookies are not required. |
| `POST` | `iarf/v1/email/provider-events` | Signed service only | Exact-body HMAC-authenticated, replay-safe, rate-limited single normalized provider event. No cookies/admin authentication, no-store, redacted response, and processing disabled until the Google DSN adapter is deployed. |

## `iarf/v1`: system and analytics

| Method | Path | Access | Body/query summary |
| --- | --- | --- | --- |
| `GET` | `iarf/v1/admin/settings/global` | Logged in | Global feed image style and complete sitewide `forum_themes` entries (`slug`, `label`, `description`, `color`). Use exact returned slugs for sitewide activity. |
| `POST` | `iarf/v1/admin/settings/global` | Site admin | Partial top-level update of `feed_image_style`; when supplied, `forum_themes` replaces the complete sitewide theme taxonomy. Read first and do not change themes merely to fit one post. |
| `POST` | `iarf/v1/admin/notifications/bulk-set-groups` | Site admin | `{ "value": "immediate|daily|threedays|weekly|none" }`; sets the email frequency of members who still receive email and resets their per-group email choices. Members who have turned email off are skipped. Push and in-app settings, global and per group, are not changed. The preview returns `affected_user_count` and `skipped_user_count`. |
| `POST` | `iarf/v1/push/subscribe` | Logged in | Web Push subscription body; requires `endpoint`. |
| `GET` | `iarf/v1/directory/schema` | Approved member | Visible filter options with member counts, details, member types and administrator mention targets. |
| `GET` | `iarf/v1/directory/members` | Approved member | Filtered member page; each answer may repeat and multiple-choice answers match exact elements. |
| `GET` | `iarf/v1/link-preview?url=...` | Approved member | OpenGraph/link preview. |
| `GET` | `iarf/v1/admin/stats/overview?days=30` | Site admin | Analytics overview. |
| `GET` | `iarf/v1/admin/stats/activity` | Site admin | Query `page`, optional `exclude`. |
| `GET` | `iarf/v1/admin/stats/users` | Site admin | Query `page`, `search`, `orderby`. |
| `GET` | `iarf/v1/admin/stats/demographics` | Site admin | Demographic summary. |
| `GET/POST` | `iarf/v1/admin/stats/prefs` | Site admin | Read/update excluded user IDs. |
| `POST` | `iarf/v1/admin/stats/purge` | Site admin | Purge analytics. |
| `POST` | `iarf/v1/analytics/visit` | Approved member | Record a daily visit. |
| `POST` | `iarf/v1/analytics/search` | Approved member | Record a search term, as `{term, context}`. |
| `POST` | `iarf/v1/analytics/impressions` | Approved member | Record impressions. |

## Additional feature namespaces

The Calendar's routes are part of the Network. The Carlina Library brings its own routes, which are not listed here.

### Calendar

```text
GET    iarf-cal/v1/events
POST   iarf-cal/v1/events?_minimal=true
PUT    iarf-cal/v1/events/{id}?_minimal=true
DELETE iarf-cal/v1/events/{id}?force=true
GET    iarf-cal/v1/categories
GET    iarf-cal/v1/subscriptions/me
POST   iarf-cal/v1/subscriptions/reconciliation  { "email": "administrator-query" }
GET    iarf-cal/v1/groups/{group_id}/roster
POST   iarf-cal/v1/groups/{group_id}/roster
GET    iarf-cal/v1/groups/{group_id}/containers
POST   iarf-cal/v1/groups/{group_id}/containers
POST   iarf-cal/v1/containers/{id}
DELETE iarf-cal/v1/containers/{id}
POST   iarf-cal/v1/containers/{id}/generate-blocks
GET    iarf-cal/v1/rosters/{id}/items
POST   iarf-cal/v1/rosters/items
POST   iarf-cal/v1/rosters/items/{id}
DELETE iarf-cal/v1/rosters/items/{id}
POST   iarf-cal/v1/rosters/items/{id}/volunteer
POST   iarf-cal/v1/event-picture  multipart `picture` (JPEG, PNG, GIF or WebP); members with upload rights; answers attachment_id, width, height, mime_type; the picture is protected until an event that uses it is public
```

