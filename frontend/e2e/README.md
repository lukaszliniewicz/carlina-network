# Browser smoke tests

This harness compiles and mounts the real LMS translation/player components and
the sibling Library player against deterministic fixtures. It does not use
a WordPress site or remote provider. Playwright intercepts every browser request:
only the local preview server is allowed, REST responses are supplied in-memory,
and media files are inert local fixtures.

The PWA update tests use PHP CLI to render the production registration script
and a local HTTP server to exercise real service worker updates. They check two
successive deployments for both fresh and existing versioned installations.

It also mounts the real local-time editor dialog inside an outer post form to
verify that inserting a time does not submit or close the surrounding composer.

The responsive-navigation fixture exercises the real disclosure and overflow
components with deep branches, active-item promotion, keyboard focus return,
viewport-edge fitting, and the catalogue's selection-bar semantics.

The sibling Library checkout defaults to
`../free_library_typescript` relative to the Network repository. Set
`IARF_FREE_LIBRARY_ROOT` to an absolute path when it lives elsewhere.

Run once per machine to install the browser engines, then run the suite:

```sh
npm run test:e2e:install
npm run test:e2e
```

The suite deliberately stays separate from the fast unit/contract `npm test`
command because CI and deployment builders must install all three browser
engines explicitly.

## Registration, newsletter settings, and LMS access previews

Run `npm exec vite -- --config e2e/vite.registration.config.ts` from `frontend`,
then open one of these local fixtures on `http://127.0.0.1:4193`:

- `/registration.html`: the real registration form, with POST payload capture
  and passwords redacted. Add `?failure=1` to fail the first submission, or
  `?mode=dark` to inspect dark mode.
- `/newsletter-settings.html`: the real email-subscriptions panel. It starts
  with an existing confirmed newsletter subscription. Use `?paused=1` to pause
  Network notifications without changing the newsletter, `?status=S` for
  pending confirmation, `?status=U` for unsubscribed, `?status=B` for a protected
  bounced address, `?status=P` for a protected complained address, or
  `?unavailable=1` for an unavailable provider.
- `/lms-access.html`: the real course page with anonymous-access notices.
- `/course-first-paint.html`: the production PHP critical CSS before the full
  styles load. `?mode=dark` and `?mode=light` select an explicit mode; no mode
  uses the system preference. The button loads the actual frontend styles.

REST adapters serve synthetic data in memory. These fixtures create no accounts,
write no real preferences, and send no email. The PHP newsletter tests separately
exercise the backend against a fake provider and WordPress/BuddyPress hooks.

The same server exposes `/theme-login.html?mode=dark` (or `mode=light`). It
renders the sibling theme's actual `page-template-login.php` using a small PHP
fixture and serves its built base CSS and current appearance CSS. It retains the
login hook as a security-widget placeholder, and refuses authentication POSTs.
The theme defaults to `../IARF2025/iarf-theme`; set `IARF_THEME_REPO` when using
another checkout. This allows checking the login button's real cascade and
contrast without signing anyone in or solving a security challenge.
