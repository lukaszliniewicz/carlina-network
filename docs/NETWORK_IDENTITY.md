# Network identity

The app, its pages, its e-mails and its push messages call the network by the name the site gives it. The names, the
colour and the pictures are one option, `iarf_network_identity`. `inc/network-identity.php` is the only code that reads it.

| Key | Where it shows | When it is not stored |
| --- | --- | --- |
| `name` | "See how the … works", the installed app's name, and the other places that show the network's name | The site title, then "Network" |
| `short_name` | "Install the … app", the app's name on a home screen, "Search …", "… Library", "… newsletter", "… published a new course" | `name` |
| `site_label` | "Article for …" in the Post menu | The site's address without `www.` |
| `description` | The installed app's description | The site's tagline; left out when that is empty |
| `theme_color` | The installed app's colour and the page's `theme-color` (`#rrggbb`) | `#1F2937` |
| `icon_192`, `icon_512` | The installed app's icon, and the picture that a push message names as `app_icon` | The site icon, then the neutral mark |
| `maskable_192`, `maskable_512` | The icon Android crops to a circle or a rounded square; its mark must sit inside the centre circle | `icon_192` or `icon_512`, then the site icon, then the neutral mark |
| `badge` | The small monochrome icon that push messages show in the status bar (a white shape on transparent, 96 px), named as `app_badge` | The neutral badge |

The first set-up and the page Settings > {name of the network} have a form for the name, the short name and the colour. When
the site's own code answers the filter `iarf_network_identity`, they say so and show no form. WP-CLI sets every key, and each one is
optional:

```bash
wp option update iarf_network_identity '{"name":"Riverside Online","short_name":"Riverside","theme_color":"#0A7C86"}' --format=json
```

An icon or badge is an `https://` address or a path on the site. Any other value is ignored, and the next step of the
fallback applies. The filter `iarf_network_identity` receives the stored values before the fallbacks apply.

## Where the values go

- **PHP:** `iarf_network_name()`, `iarf_network_short_name()` and `iarf_network_identity()`. The values are plain text, so
  escape them where they are printed.
- **The app and the shell:** `window.IARF_Settings.identity`, read by `networkName()`, `networkShortName()` and
  `siteLabel()` in `frontend/src/shared/utils/networkIdentity.ts`.
- **Pages that load only the search dialog:** `window.IARF_Search_Settings.identity`, read by the same functions.
- **The web app manifest:** the build writes a neutral one, and `/manifest.webmanifest` fills in the names, the colour and
  the icons as it answers (`iarf_network_app_identity()`). A picture's address may be any path on the site or an
  `https://` address.
- **The page head:** `<meta name="theme-color">`, in the same colour as the manifest.
- **The service worker:** the server writes the worker's configuration in front of the file: the site's root, the built
  files and, when the site sets them, the app's icon and badge. A web server that serves the file as it stands gives the
  worker no configuration.
- **Push messages:** each carries `app_icon` and `app_badge` from the identity, and the worker shows those. A message
  without them gets the configured pictures, then the built ones. The worker never shows a message's `icon`, which chat,
  feed and mention messages use for the sender's photo. `iarf_send_web_push()` gives a message the network's name as its
  title when the caller gives none.
- **The neutral mark:** `frontend/public/pwa-icon.svg`, `pwa-maskable.svg` and `badge.svg` are the sources of the PNG files
  that the build makes (`pwa-192.png`, `pwa-512.png`, `pwa-maskable-192.png`, `pwa-maskable-512.png`, `badge.png`).
- **The calendar's script data:** `network_name`.
- **E-mails:** the sender's name comes from the e-mail brand (`IARF_Email_Brand`), which is set on the app's e-mail admin
  screen and defaults to "Network".

## What still names the organisation

`frontend/tests/network-identity.test.ts` reads every screen, script and built manifest of the app and fails when one of
them names the organisation. One exception is listed: the directory settings, whose note names the profile preset. The
preset's content is not in the package. `IARF_Profile_Presets` only checks whether a site has switched a preset on (the
option `iarf_profile_preset_v1`) and whether code on the site supplies one (the filter `iarf_profile_preset`).

Outside the app, the offline page (`frontend/public/offline.html`) still has the organisation's name in its title. The
test does not read that file.

## Addresses and sentences a site sets

Some pages and wording differ from site to site. Each has a neutral default, and a site sets its own through a filter,
usually from its own code:

- `iarf_events_page_url`: the public events page. The personal calendar's "Browse public events" link uses it; without one,
  the link is left out.
- `iarf_donation_url`: where visitors to the course catalogue can give. Without one, the block is left out.
- `iarf_library_page_url`: the Library's address, for a site whose Library has no page of its own. Without either, the
  Library's links are left out.
- `iarf_pandrator_review_url` (language, reference): the address of the review item that a subtitle track is linked to.
  Without one, no link is shown.
- `iarf_drive_source_label`: the name of the Drive source in search. Default: "Drive".
- `iarf_search_source_description` (text, key, scope): the sentence under each search source.
- `iarf_mcp_guidance_example` (default, key): an example value in the agent guidance.

An address must be a path on the site or an `https://` address. Any other value is left out.

## Writing text with a name in it

The app composes a recommendation in English as "Recommended from the … Library", with the short name. The feed recognises
that sentence whatever the name is (`frontend/src/features/activity/components/activityUtils.ts`).

Translated sentences take `%s` and a translator comment that says which name it is. A sentence whose subject is the network
needs its own context, because other languages give it an article or a gender that a member's name does not have. Avoid
"a %s" and "an %s": they depend on how the name starts.
