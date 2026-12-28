# Audience statistics

How many people opened a course, its sessions, texts and files, and how far they got in its recordings. The numbers are
totals. No list of who opened what is kept.

Code: `inc/audience/` (server), `frontend/src/features/lms/audience/` (counting and the course screen),
`frontend/src/features/directory/admin-stats/` (the administrators' screen).

## What is counted

| Object | Id | Metrics |
| --- | --- | --- |
| `course` | course id | `open` |
| `session` | syllabus id | `open` |
| `text` | course text (page) id | `open` |
| `resource` | attachment id | `open` |
| `video` | syllabus id of the session that owns the recording | `start`, `reached_25`, `reached_50`, `reached_75`, `finished` |

- An **open** is counted once per object and page load, after the page has been in view for a moment, and again if the
  object is opened more than 30 minutes later in the same page load.
- A **play** (`start`) is counted after five seconds of playback. `reached_25`, `reached_50` and `reached_75` mean that the
  person played the recording from a point past that share of it. Someone who skips ahead and watches from there has reached
  it. `finished` is 90%. Every earlier step is counted with a later one, so the steps never rise.
- **Members** are signed-in, approved accounts. **Visitors** are signed out (public courses, share links).
- **Not counted:** the course's own staff, anyone who can manage it, administrators, the accounts excluded in the statistics
  settings, drafts and working-draft previews, content the person cannot open, and requests from known crawlers. Counts
  follow the course's published version. A share link counts only for what it
  opens.

## People in a month

For members the server also counts *people*: each member once per object, metric and calendar month (site time). To tell
whether somebody was already counted it keeps a marker, not a name:

    marker = first 16 bytes of HMAC-SHA256( key of the month, "object|id|metric|user id" )

The object is part of the message, so the markers of one person cannot be linked to each other. The key is random, made for
one month, and deleted with that month's markers when the next month's first member is counted or by the daily clean-up,
whichever comes first. From then on only the totals are left. While the month runs, somebody with the database could test a
known account against the markers; afterwards only a backup taken during the month allows that, until it expires.

Totals can still say something about a person when there was only one: the site's own statistics keep each member's daily
visits for thirteen months, so on a day when a single member came, the opens counted for members that day were theirs.

People of different months cannot be added up (the same person may be in both), so an all-time view shows opens and plays only.
Visitors are never identified: they have opens and plays, and no people.

## Tables

`{prefix}iarf_audience_daily`: `course_id`, `date`, `object_type`, `object_id`, `metric`, `audience` (`member` or `visitor`),
`total`. Primary key in that order without `total`; second key `date_course (date, course_id)`.

`{prefix}iarf_audience_monthly`: `course_id`, `month` (first day, `DATE`), `object_type`, `object_id`, `metric`, `people`.
Primary key in that order without `people`; second key `month_course (month, course_id)`.

`{prefix}iarf_audience_markers`: `month` (`DATE`), `marker` (`BINARY(16)`). Primary key on both.

The month's key is the option `iarf_audience_key_YYYY_MM`, never autoloaded, created with `INSERT IGNORE` and read back, so two
first visitors of a month agree on one key.

`course` rows also carry the metric `watched` in the monthly table: people who started any recording of the course. The server
derives it from `video` / `start`; clients cannot send it.

The schema version is the option `iarf_audience_db_version`. It is written only after all three tables verify, and nothing is
counted or reported until then.

## Routes

### `POST /iarf-lms/v1/courses/{id}/audience`

Public. Body: `{ "events": [ { "object": "session", "id": 12, "metric": "open" } ] }`, 1 to 20 events.
Answer: `{ "counted": 1 }`. What is not counted is not explained. 400 for a wrong shape, 429 over the route policy's limit
(`public-count`: 120 requests a minute for one member or one visitor's address, which the rate limiter keeps only hashed).

### `GET /iarf-lms/v1/courses/{id}/management/audience?period=2026-12|all`

For those who may see the course's learning analytics. The default period is the current month.

```json
{
  "period": "2026-12",
  "periods": ["2026-12"],
  "measured_since": "2026-12-24",
  "course": {
    "opens": { "member": 40, "visitor": 9 },
    "people": 21,
    "people_watched": 12,
    "video": { "plays": { "member": 18, "visitor": 3 }, "reached": { "25": 15, "50": 11, "75": 9, "finished": 7 }, "people": null }
  },
  "trend": [ { "date": "2026-12-24", "member": 12, "visitor": 2 } ],
  "items": [
    {
      "object": "session", "id": 12, "title": "Opening", "position": 1, "parent_id": null, "removed": false,
      "opens": { "member": 14, "visitor": 1 }, "people": 9,
      "video": { "plays": { "member": 8, "visitor": 1 }, "reached": { "25": 7, "50": 6, "75": 5, "finished": 4 }, "people": { "started": 7, "finished": 4 } }
    }
  ]
}
```

- `trend` has a row for every day from the later of the month's start and `measured_since` to the earlier of the month's end and
  today. For `all` it has a row for every month, with `date` as `YYYY-MM`.
- `measured_since` is the day counting began on the site, the same for every course; null while nothing has been counted, and then
  `trend` is empty.
- `items` lists the published sessions in course order, with zeros where nothing was counted, then the texts and files that were
  opened. `object` is `session`, `text` or `resource`. An item with counts that is no longer in the course has `removed: true`.
  `video` is null where nothing was played and the session has no recording.
- For `all`, every `people` and `people_watched` is null.

### `GET /iarf/v1/admin/stats/courses?period=2026-12|all`

Administrators. `{ "period", "periods", "measured_since", "courses": [ { "id", "slug", "title", "status", "opens": { "member", "visitor" },
"people", "people_watched", "plays": { "member", "visitor" }, "finished" } ] }`, most opened first. Published courses with nothing counted
are listed with zeros.

In both reports a step of a play is never larger than the one before it, and no more people finish than started: a play that began on the last evening of a month and
ended in the next would otherwise make more ends than plays.

## Switching it off

`iarf_audience_enabled` (option, default on) or the filter of the same name. Courses carry the result as `feature_flags.audience`.

Switching the statistics off leaves the tables, the current month's key and
its markers in place. To remove the keys and markers for good, delete the
options `iarf_audience_key_*` and empty `{prefix}iarf_audience_markers`.

## How long statistics are kept

| Data | Kept |
| --- | --- |
| Audience totals | Until the course is deleted or the statistics are purged |
| Monthly markers and their key | Until the next month's first member is counted, or the daily clean-up after the month ends |
| Player events of enrolled people (`iarf_lms_learning_events`) | 90 days; their progress and watch totals stay |
| Daily activity per member (`iarf_analytics_daily`) | 13 months by member, then as totals without a member |
| Search terms per day (`iarf_analytics_search`), never with a member | 13 months |
| Activity log (`iarf_analytics_events`) | The number of days in the statistics settings |
