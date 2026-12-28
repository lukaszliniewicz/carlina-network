# Notification system

How the Network tells members about activity, messages, meetings, courses and digests, and how members control it.

## What a notification says

BuddyPress stores an event's identifiers and a reference to the item, not a label. `IARF_API_Enrichment::enrich_notification()`
adds `bp_formatted` to the REST responses:

- a label that BuddyPress already gives is kept;
- the Network's own formatter gives its destinations;
- any other event uses the callback of the BuddyPress component that owns it, or the shared
  `bp_notifications_get_notifications_for_user` filter. That filter receives eight arguments, including the canonical
  action, the component and the notification ID.

An action identifier that comes back unchanged is never shown as text. The member page, the app sidebar, the sidebar of
ordinary pages and the realtime toast all read the text through one resolver. It decodes the formatted text, removes
embedded markup so that cards hold no nested links, and falls back to the REST description. A notification with neither
says "Notification details are unavailable." Links pass the same safe-navigation checks as the rest of the app. Formatting
happens when the notification is read, so existing notifications need no backfill and no resend.

## Who is told

For each event, the Network decides the recipients and the channels in this order:

1. The recipient must be active and must still have access to the activity, group topic or course at delivery time.
2. System suppression, which a plugin sets with the `_iarf_suppress_email` flag, switches that channel off for the event.
3. An administrator's Notify All flag overrides the members' preferences and the selected audience, but never gives access.
4. A channel that is off for the whole site stays off. A group can narrow an enabled channel, but cannot switch on one that is
   off for the site.
5. An activity's audience follows its `notification_audience` mode: `normal`, `only` (notify only the listed users) or
   `except` (notify everyone except them). In `only` mode, a mention reaches a listed user only if that user was actually
   mentioned, so nobody is told of a mention that did not happen.
6. Email follows the member's cadence for activity: immediately, or in a digest. Time-sensitive reminders are sent unless
   the member's email setting is `none`.
7. A stream that the registry marks mandatory is not switched off by the member's preferences. An invalid address and a
   global safety suppression still stop it.

## Email

Application mail goes through one boundary. A registered stream selects the policy, the delivery service builds the
envelope, and the message is sent with `wp_mail()`. A mail provider may add its own sending for a site, and the site keeps
its credentials.

The streams are registered in `inc/notifications/email/class-email-stream-registry.php`: account, security, conversation,
activity, library_share, coursework, reminder, scheduling_poll, digest, calendar_subscription, newsletter and operational_roster.
Suppression is kept per scope: everything (`global_all`), optional mail (`global_optional`), or one stream
(`stream:<key>`). Optional mail checks the member's preferences and the suppression again when it is sent, so an opt-out
made after queueing still wins.

Members manage their e-mail subscriptions with `GET` and `POST /iarf/v1/members/me/notifications`. The unsubscribe link
goes to `GET /iarf/v1/email/unsubscribe`, which shows a confirmation and changes nothing, because mail scanners follow
links. The one-click `POST` on the same route, which RFC 8058 mail clients send, makes the change, and repeating it does no
harm. The confirmation pages send `Referrer-Policy: no-referrer`, so the token in the link is not passed on.

Replies to a notification by e-mail reach the Network only where a mail service posts them to
`POST /iarf/v1/inbound-reply` with a signed request. That service is not part of the package.

`IARF_Notification_Catalogue` lists each notification event with its producer, audience, channel, preference source and
mandatory policy. The administrators' e-mail status screen shows that list in a form without recipients or content.

## Coursework

The Coursework setting has email, push and in-app switches. Email and in-app are on by default; push is off. The
global channel switches remain ceilings, and a course with reminders suppressed sends none. The notices are the
`coursework` email stream and the catalogue events `lms.coursework_due.v1`, `lms.coursework_result.v1` and
`lms.coursework_to_grade.v1`. A member who uses a notice's one-click unsubscribe turns Coursework off and stops no other
mail; turning it on again lifts that unsubscribe.

## Digests

Daily, three-day and weekly digests run as single site-local cron events. Each run schedules its next occurrence before it
queues the work, so a missed run is scheduled again. A lock stops two runs of the same frequency from overlapping.
Recipients are read in ascending user ID, in chunks, so that a failed chunk can be retried without starting again.

Each source uses one window: items after the previous checkpoint, up to the time of the run. The checkpoint only moves
forward, so a late retry cannot send the same items twice.

The sections follow the preference that owns them:

- **Network:** the main feed, newly approved members, new courses and events, Library items, website posts and a short list
  of news.
- **Group:** new group activity, and meetings that start before the next digest.
- **Course:** course activity, and sessions that start before the next eligible digest.
- **Messages:** newly received messages that are still unread.

The member's Digest switch controls only the digest stream. Switching it off or on does not change the four cadences. An
upcoming course session or group meeting is announced once, in the last eligible digest before it. The `iarf_digest_sent`
action fires after each digest is sent.

## Selected audience

An activity accepts an audience with its publication:

```json
{
  "notification_audience": {
    "mode": "only",
    "user_ids": [12, 34]
  }
}
```

The server accepts at most 100 users, removes the author, checks that each selected user can already see the target, and
stores the result as versioned activity metadata. The audience cannot be changed after publication: the server answers
`409`, so a retry or an audit always sees the same audience.

## Queue and delivery records

Fan-out is queued with Action Scheduler, and WordPress Cron is the fallback. Work with the same arguments is not queued
twice. Each delivery is recorded per source event, recipient and channel, in the table `iarf_notification_deliveries`, with
its attempts, its status and its last error. Failed or stale work is claimed again later, up to the attempt limit. After
that the record is kept as a dead letter.

E-mail carries a `Message-ID` derived from the same delivery identity, so a repeated send carries the same ID. The delivery
check uses the access and preference rules at the moment of sending. A change made before sending therefore takes effect,
and a discussion that a member can no longer see is not revealed.

A daily job removes old delivery records: sent and skipped records after 180 days, failed records after 30 days, at most
5,000 rows per run.

## Translation work

The translation work plugin calls two actions, `iarf_translation_assignment_changed` and
`iarf_translation_assignment_due`. `IARF_Translation_Work_Notifications` listens to them. It checks the payload, works out
the recipients, and schedules `iarf_translation_work_deliver`, so that a lock on a piece never sends mail inline. The
notices are catalogue events on the operational roster stream. Each member gets the mail in the member's own language, and
the in-app text is built when it is read, from a snapshot stored with the notification.
