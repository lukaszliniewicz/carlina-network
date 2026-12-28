# Interface translation

Member-facing text is translated through WordPress. English lives in the
source; `wp-content/plugins/iarf-network/languages/iarf-network.pot` records
every msgid and is checked in.

## Writing strings

Wrap text with the literal domain:

- `__( 'Save changes', 'iarf-network' )` in PHP, and in frontend modules via
  `__` from `@/shared/i18n/wordpress`.
- `_n( '%d member', '%d members', $count, 'iarf-network' )` whenever a number
  counts a word, even when the English reads the same for every number
  (`'%d selected'`): other languages inflect nouns, adjectives and participles
  by number. Labels where the number stands apart (`'Session %d'`) stay `__`.
  One msgid cannot be both singular-only and plural, so convert every use.
- `sprintf` for interpolation. With two or more placeholders use positional
  forms (`%1$s`, `%2$d`) and add a `/* translators: 1: … 2: … */` comment
  directly above the gettext call. PHP and JS share WordPress's `sprintf`.
  In a ternary, put each branch's comment inside its own `sprintf(` before the
  call; a comment after `?` or `:` does not reach the POT.
- `interpolate( text, { link: <a href="…" /> } )` in React when a sentence
  contains markup. Tags are one level deep and are never parsed as HTML.
- `_x( 'Poll', 'scheduling poll', 'iarf-network' )` when one English word names
  two things other languages keep apart, such as an opinion poll in the feed
  and a scheduling poll that picks a meeting date.

Write one whole sentence per string and never concatenate fragments: word order
differs between languages. Do not split a sentence around a variable.

Names, titles, dates and other data can be placeholders; words from a fixed set
cannot. Write `'Leave this series'` and `'Leave this course'` as separate
strings rather than `'Leave this %s'` with a translated noun, because articles,
demonstratives and adjectives agree with the noun in many languages.

The old `t`, `tn` and `format` helpers were removed; use the WordPress bridge.

## Catalogue and checks

- `npm run i18n:update` regenerates the POT and brings the six language files
  in step with it through the pinned WP-CLI's `i18n update-po`: new strings are
  added untranslated at the end, strings the template dropped are removed and
  references come from the template. Run it deliberately, review the diff and
  commit it with the strings that changed. Members see the English of a new
  string until it is translated.
- `npm run i18n:check` fails on wrappers, dynamic calls, PHP strings in another
  text domain, and a language file that is out of step with the template.
- `npm run i18n:missing -- --since origin/main --out <file>` writes the strings
  a branch added that a language file has not translated: each has a stable
  id, the translator notes, the files that use it and the languages that need
  it. Without `--since` it lists every untranslated string.
- `npm run i18n:merge -- --translations <folder>` writes the answers, one
  `<locale>.json` per language as the work file describes (a list of forms for
  a plural). It checks plural counts, placeholders (`%s`, `%1$d`, `{name}`),
  `interpolate()` tags and leading or trailing space, and writes nothing if a
  value fails. It fills untranslated entries only.
- `npm run i18n:merge -- --corrections <folder>` applies reviewed wording
  corrections to entries that are already translated, one `<locale>.json` per
  language in the shape below. Pass `--corrections` or `--translations`, not
  both. A correction file has this shape:

  ```json
  {
    "format": "iarf-catalogue-corrections/1",
    "product": "iarf-network",
    "locale": "pl_PL",
    "corrections": [
      {
        "id": "3f9a01c2be",
        "msgctxt": null,
        "msgid": "Access until",
        "expect": "Dostęp do",
        "replace": "Dostęp ważny do",
        "note": "Reviewed 12 December"
      },
      {
        "id": "…",
        "msgctxt": "comments",
        "msgid": "%d comment",
        "msgid_plural": "%d comments",
        "expect": ["%d komentarz", "%d komentarze", "%d komentarzy"],
        "replace": ["%d komentarz", "%d komentarze", "%d komentarzy w wątku"]
      }
    ]
  }
  ```

  `format` must be `iarf-catalogue-corrections/1`, `product` the text domain
  and `locale` the file name's locale, or the file is refused. An entry is
  named by its `msgctxt` (always present, `null` when there is none) and
  `msgid`; `id` is optional but must match the entry when given, and
  `msgid_plural`, when given, must be the entry's. `expect` must be the
  entry's current translation exactly (a string, or one form per plural
  form): anything else means the wording has changed since the correction
  was made. Only fully translated entries can be corrected; a fuzzy, empty
  or partly filled entry gets the normal `--translations` merge instead.
  `replace` passes the same checks as a merge value, and a `replace` equal
  to `expect` counts as unchanged. A correction changes only `msgstr` lines:
  comments, references and flags stay, and no entry is added or removed. Any
  error in any file writes nothing. `note` is for the reviewer's record and
  is ignored. For a one-off fix, editing the `msgstr` lines in the PO file by
  hand is still fine, keeping everything else as it is.

- `npm run i18n:coverage` ratchets untranslated text in `frontend/src`. The
  baseline lives in `frontend/i18n-coverage.json` and counts may only fall.
  It counts JSX text, message-shaped attributes and object properties,
  conditional literals, template text and message-call literals. Markup-only
  text, CSS and ARIA state attributes (`aria-hidden`, `aria-controls`) are not
  counted.
  Label maps keyed by value (`{ agenda: 'Agenda' }`) and thrown error messages
  are not counted, so a zero count does not mean a file is finished.
- After translating strings, run `npm run i18n:coverage:update` and commit the
  lower baseline in the same change.
- `languages/iarf-network-<locale>.po` holds each language's translations and
  is checked in. Package generation compiles the MO and script catalogues from
  it; git ignores those compiled files.
- `npm run i18n:compile` builds `languages/iarf-network-<locale>.mo` and one
  script catalogue per handle from each PO, as JSON for WordPress and as a
  script file (`<handle>.js`) that pages link to, versioned by its content, in
  place of the copy WordPress would print inline (`inc/localisation.php`).
  `i18n.config.json` names each handle's entry file, and a handle's catalogue
  holds only the messages its modules can import, because every page that
  loads the script fetches it (the search script is on every page).
  `i18n:check` fails on gettext calls in a file no handle loads: remove the
  unused file or add the missing entry.
- `npm run i18n:compile` also writes one catalogue index per locale,
  `languages/iarf-network-<locale>.catalogue-index.json` (format
  `iarf-catalogue-index/1`): the translated, not fuzzy, entries with their
  context, translator comments, files, flags and wording, sorted by entry id.
  `npm run i18n:index` writes the indexes on their own. Like the MO and Jed
  files they are build output: git ignores them and every compile regenerates
  them. A reviewer on any site can use an index to find a string by the
  wording they saw and propose a correction.

Out-of-scope areas are listed in `frontend/i18n-coverage.json` under
`outOfScope`. They are counted and reported but not enforced until the area
is brought into translation.

## The review screens' shared wording

The review screens' wording comes from a vendored copy of a shared contract:
`inc/review-v1/ui/review.pot` and its six PO files, under the
`translation review` context. So that those strings are carried under this
product's own `iarf-network` domain, with their translations, a maintainer
runs, in order:

1. `node scripts/review-wording.mjs`, which writes
   `frontend/src/features/translations/reviewWording.ts`: one literal `_x` or
   `_nx` call per POT entry, with its context and translator note, through
   `@/shared/i18n/wordpress`. The generated `SINGLE` and `PLURAL` maps are
   what a screen calls, so neither the context nor the domain is repeated at
   each use. Do not edit the module by hand.
2. `npm run i18n:update`, which refreshes the POT from source, this module
   included, and brings the language files in step (the review entries arrive
   untranslated).
3. `node scripts/review-wording.mjs --merge-po <folder>`, which writes one
   `<locale>.json` answer file per vendored language into the folder, from
   the vendored translations. Then `npm run i18n:merge -- --translations
<folder>` fills the entries that have no translation yet. An entry already
   carrying a different wording is refused by both steps; resolve it by hand.
   No string is machine-translated here: every answer is a vendored
   translation.

`node scripts/review-wording.mjs --check` (part of `check:review`) fails when
the module differs from the POT or a language file does not carry a vendored
review translation. The merge goes through `i18n:merge`, which writes the
language files in the layout that `i18n:update` keeps. Other new strings go
through `i18n:update` and the normal merge.

## Limits

- `interpolate()` tags are lower-case names without attributes. Anything else
  falls back to the text with its markup removed.
- Text stored in the database must not be translated when it is written, or
  every reader sees the writer's language. Build it when it is read.
- Activity headlines: BuddyPress rebuilds an activity's `action` on every read
  through the format callback registered with `bp_activity_set_action()`, so a
  callback must build from data and never return the stored `action`. The app
  builds the headlines of Network's own types in
  `frontend/src/features/activity/components/activityHeadlineMessage.ts` from
  structured fields (`group_name`, `shared_activity`); other types show the
  server's headline unchanged. Never parse words out of a headline.
- REST answers: the app's requests carry `_locale=user`
  (`frontend/src/api/restLocale.ts`), so WordPress, BuddyPress and other
  plugins answer in a signed-in member's account language; signed-out visitors
  get the site's language. Network drops the flag before a route reads its
  parameters, so routes that refuse unknown parameters accept it. A new `fetch`
  to the REST API adds it with `addRestLocale()`; provider upload URLs never
  get it.
