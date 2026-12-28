# Calendar event translations

Calendar events can be published in other languages, under a language prefix. The feature is off by default. Nothing is
served in another language until the feature is switched on, the launch languages are set, and at least one source of
translations is on: the translation store for events the calendar holds, or the switch for events a course publishes.

## Switching it on

- `iarf_event_translations_enabled` (option, default off) switches the feature on. While it is off, every route except the
  settings status answers `503` with `event_translations_unavailable`.
- The store is installed explicitly, by `POST /iarf-cal/v1/events/translations/settings` with `"install": true`, or by
  plugin activation. Installing adds the flag as off and never changes a flag that is already set. Reads never install
  anything. A table with unexpected columns, keys or a non-InnoDB engine is refused rather than migrated.
- The launch languages are the ones that `iarf_network_public_content_languages()` returns. The pages are served under the
  default calendar page (`iarf_cal_default_page`), which must exist and be published.
- For events that a course publishes, the option `iarf_cal_lms_event_equivalents_enabled` (default off, administrators
  only, set through the same settings route) switches on the course's translations. It needs no store.

## Storage

`{prefix}iarf_content_translations` holds one row per content key and target language: `source_kind` (`cal_event`),
`source_key` (`event:<id>` or `series:<recurrence_id>`), `target_language`, `working_revision`, `published_revision`,
`state_json` (the working and published copies, with bounded receipts) and `updated_at`.

## Sources

- A recurring series is one source, because every occurrence carries the same text: its key is `series:<recurrence_id>`.
  Every other event uses `event:<id>`. A parent with several sessions translates its own title and description; its
  sessions are not sources.
- Each event has a language. Authors set it with a "Written in" field in the event forms, which appears only while event
  translations are on. A language that the registry no longer offers stays selected, labelled "not enabled".
- One unit is translated: the title as plain text and the description as HTML. The description keeps its tags and
  attributes, and its `href` and `src` values. The location, the organiser, the contributors and the session titles are
  not translated.
- A source is refused with one of these errors: `event_source_not_found`, `event_source_not_approved` (the event, or every
  occurrence of a series, is not approved), `event_source_lms_owned` (a course owns its text), `event_source_session`,
  `event_source_language_mismatch` (the run's source language is not the event's language), `event_source_empty` (title and
  description are both empty) and `event_source_unsupported` (the description markup is not allowed).

## Translation runs

The translation run API takes event sources. A run starts with `POST /iarf/v1/translations/runs` and a `source_kind` of
`cal_event` with `event_ids`, or a selector naming the `event` kind. Each run freezes its manifest at start: the profile,
the language pair, the glossary and the packet size limit (`max_units`, from 1 to 32). Glossary terms come from the
`iarf_translation_glossary` filter, read once at start. A glossary the contract refuses fails the start with
`translation_run_glossary_invalid` (422).

The actions on a run are `claim`, `get_batch`, `renew`, `release`, `submit` and `cancel`, at
`POST /iarf/v1/translations/runs/{run_id}/{action}`. A repeated call with the same idempotency key returns the same reply.
A run whose manifest no longer matches its frozen `protocol_hash` answers `translation_run_protocol_changed` (409).

`GET /iarf/v1/translations/runs/overview?source_kind=cal_event&target_language=…` counts the events that a run could take:
`eligible`, `missing`, `draft`, `published` and `stale`. It looks at events that start on or after the current UTC day,
and a series counts once. The MCP server offers the same run actions as its `iarf_translation_runs` tool.

## Review and publication

Administrators use the calendar's routes:

- `GET /iarf-cal/v1/events/{id}/translations` lists the languages. The full HTML comes only with `?include=html`.
- `GET /iarf-cal/v1/events/{id}/translations/{lang}` returns one language in full.
- `POST /iarf-cal/v1/events/{id}/translations/{lang}/draft` saves a working copy.
- `POST /iarf-cal/v1/events/{id}/translations/{lang}/transition` moves a working copy to `in_review`, back to `draft`, to
  published, or to unpublished.

Publication is a human step. `publish` copies a working copy that is `in_review` and whose source hash still matches the
event. An edited event makes the working and published copies stale, and blocks publication until the draft is refreshed.
`unpublish` clears the published copy.

The same service is available from WP-CLI:

```
wp iarf-cal translations <list|show|review|publish|unpublish> <event-id> [<lang>] [--include=html]
```

## Deletion

Deleting an event removes its `event:<id>` rows. A series keeps its `series:<recurrence_id>` rows until its last occurrence
is deleted, and deleting the whole series removes them. Editing one date of a series changes only that date's row. A
rewrite of the whole series, or turning a dated occurrence into a multi-session event, is refused with `409`.

## Public pages

A translated event is served under a language prefix, for example `/pl/events/event/annual-lecture/` for the slug
`annual-lecture` in Polish. The bare URL stays as it was: `/<calendar page path>/<event base>/<slug>/`.

### When an equivalent exists

An event has an equivalent in a language when all of these hold:

1. The language is in the launch set, the store reports `ready` and `enabled`, and the default calendar page exists and is
   published.
2. The event is a manual public event: approved, with no allowed users and no working group, a single event or a parent,
   no source type, and a slug. Sessions, group events and meeting-sourced events have no equivalents.
3. The language differs from the primary language of the event's own content language.
4. The store holds a published translation for the event's key in that language, and its source hash equals the hash of the
   event's current title, description and language. A recurring occurrence is checked against its own text, so an
   occurrence that has diverged has no equivalent.

The rule is in one place: `iarf_cal_event_equivalents()` in
`inc/modules/events/calendar/includes/class-iarf-cal-equivalents.php`.

An event that a course publishes for one session follows its course instead. It has an equivalent when the switch above is
on, the event is approved, public, top level and has a slug, the course has an equivalent in the language (the rule is
`iarf_network_course_equivalents()` in `inc/course-equivalents.php`), the event still carries the title that the course
snapshot composes (`calendar_event_title()`), and the snapshot holds a published localisation of the session in the
language. The texts come from `iarf_network_lms_event_equivalent_texts()` in `inc/course-event-equivalents.php`.

### On the pages

- On the bare page, the canonical URL stays the bare one, `hreflang` lists the source, then each equivalent, then
  `x-default`, and the Open Graph locale is the source language's.
- On a prefixed page, the stored translation replaces the title and the description. The canonical is the prefixed URL,
  the `html lang` follows the language, the JSON-LD uses the prefixed `@id`, `url` and `mainEntityOfPage`, and the event's
  name and description are translated. The WebPage node carries `inLanguage`; the Event node does not.
- An unknown slug, a missing equivalent or a language outside the launch set answers `404`. A slug that is not canonical
  answers one `301` to the prefixed URL, and keeps the query string except `?lang`.
- The sitemap provider `IARF_Cal_Sitemap_Provider` adds an `event-translations` subtype when the launch set is not empty
  and either the store or the course switch is on. It lists one URL per equivalent. A stale or diverged occurrence is
  left out.

### What stays in the source language

The session titles and times, the location and the online link, the organisers, the contributors, the registration
details and every interface string. The prefix changes the event's text and the page's metadata only.
