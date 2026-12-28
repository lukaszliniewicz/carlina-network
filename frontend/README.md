# The frontend of Carlina Network

React 19 and Vite power the browser application embedded by the `iarf-network`
WordPress plugin. WordPress remains the authentication, authorization, REST, and
page-shell boundary; the frontend must treat every browser-provided identifier
and every API response as untrusted.

## Requirements and setup

- Node.js 24 or newer (the development baseline is Node 24)
- npm 11 or newer
- PHP 8.5 when running the repository contract tests, the version CI and the servers use (8.3 is the declared floor)

Install the exact lockfile:

```powershell
npm ci
```

Start Vite for local frontend work:

```powershell
npm run dev
```

## Entry points and structure

Vite builds three HTML entries:

- `index.html` / `src/main.tsx`: the main Network application and WordPress
  embed mounts.
- `shell.html` / `src/network-shell.tsx`: the lightweight global WordPress
  sidebar, notifications, messages, and realtime shell.
- `search.html` / `src/search/search-bootstrap.ts`: the standalone search
  surface.

The source tree is organized by product feature under `src/features`, shared UI
and runtime services under `src/shared`, REST clients under `src/api`, and
cross-feature types under `src/types`. Route modules are lazy loaded. Heavy
editor, calendar, chart, and HEIC dependencies are isolated into named chunks.
All entry points install guarded lazy-chunk recovery for deployments that replace
hashed assets while an older page is open.

TanStack Query policy lives in `src/shared/query`. Query keys must include every
value read by a query function; invalidation uses the v5 filters-object form:

```ts
queryClient.invalidateQueries({ queryKey: ['group', groupId] });
```

Do not use `"*"` as a query-key wildcard. Prefix keys already match related
queries.

## Security boundaries

- REST authentication uses same-origin cookies and the `X-WP-Nonce` header.
  Never put WordPress nonces, tokens, or passcodes in URLs.
- Imperative browser navigation must go through
  `src/shared/navigation/safeNavigation.ts`; only HTTP(S) destinations are
  allowed.
- React output is escaped by default. Any `dangerouslySetInnerHTML` use requires
  a server-side sanitization contract and explicit review.
- Public Google Drive links are reader-only. Folder/file IDs received from the
  browser are authorized against the group root on the server.
- PWA precaching is deliberately restricted to the public app shell. Do not add
  authenticated REST responses or private user content to Cache Storage.
- Repeated/offscreen images should use `loading="lazy"` and
  `decoding="async"`. Preserve eager loading and high fetch priority only for
  deliberate LCP candidates.

Authorization must always be enforced in PHP. UI visibility is a usability
feature, not an access-control boundary.

## Quality and build commands

```powershell
npm run typecheck
npm run check:type-debt
npm run lint
npm run check:cycles
npm test
npm run build
npm run test:e2e
```

`npm run verify` runs the repository-native frontend gate: full-strict
TypeScript, the zero-debt type invariant, zero-warning ESLint (including React
Hooks and TanStack Query), dependency cycles, all contract tests, the
production build, PWA generation, and manifest-based bundle budgets.

`npm run check:type-debt` rejects disabled strict-family compiler options,
compiler diagnostics, explicit `any` annotations, and TypeScript suppression
comments in application source. `npm run analyze:quality-debt` provides the
detailed lint and compiler-profile inventory. The lint and type budgets are
zero, and the cycle rule has no allowlist.

`npm run package` performs the verification needed by the WordPress deployment,
builds the three entries, validates the Mermaid worker bundle, and creates the
plugin zip through `build-zip.js`.
