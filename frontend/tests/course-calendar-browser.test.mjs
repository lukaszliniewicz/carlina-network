import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-calendar-'));
    await build({
        stdin: {
            contents: `
        import React from 'react';
        import {createRoot} from 'react-dom/client';
        import {MemoryRouter} from 'react-router';
        import {AppearanceContext} from '@/shared/appearance/owner';
        import CourseCalendarHeaderButton from './src/features/lms/components/CourseCalendarHeaderButton.tsx';
        import CourseGrid from './src/features/lms/pages/CourseCatalog/CourseGrid.tsx';
        const params = new URLSearchParams(location.search);
        const scenario = params.get('scenario') || 'header-multi';
        const mode = params.get('mode') || 'light';
        const day = 86400000;
        const now = Date.now();
        const iso = (offset) => new Date(now + offset).toISOString();
        const multiCourse = {
          id: 7, slug: 'autumn-series', title: 'Autumn Series', status: 'published', type: 'live',
          description: '<p>Public overview.</p>',
          permalink: location.origin + '/network/courses/autumn-series/',
          syllabus: [
            {id: 11, title: 'Opening night', description: '<p>Opening notes</p>', start_time: iso(day), duration_minutes: 60, zoom_join_url: 'https://zoom.us/j/111', zoom_passcode: 'code-111', permalink: '/network/courses/autumn-series/content/opening-night/'},
            {id: 12, title: 'Second session', description: 'Second blurb', start_time: iso(2 * day), duration_minutes: 90},
            {id: 13, title: 'Past session', start_time: iso(-2 * day), duration_minutes: 60},
            {id: 14, title: 'TBA session'},
            {id: 20, title: 'Parent container', description: 'Parent blurb', start_time: iso(3 * day), duration_minutes: 30, zoom_join_url: 'https://zoom.us/j/parent', zoom_passcode: 'parent-code', occurrences: [
              {id: 21, title: 'Child own room', start_time: iso(3 * day), duration_minutes: 60, zoom_join_url: 'https://zoom.us/j/child-own'},
              {id: 22, title: 'Child no zoom', start_time: iso(4 * day), duration_minutes: 60, zoom_mode: 'none', zoom_join_url: '', zoom_passcode: ''},
              {id: 23, title: 'Child past', start_time: iso(-day), duration_minutes: 60},
            ]},
          ],
        };
        const singleCourse = {
          id: 8, slug: 'single-night', title: 'Single Night', status: 'published', type: 'webinar',
          description: '<p>One night only.</p>',
          permalink: location.origin + '/network/courses/single-night/',
          syllabus: [{id: 31, title: 'Only session', start_time: iso(day), duration_minutes: 60, zoom_join_url: 'https://zoom.us/j/311'}],
        };
        const redactedCourse = {
          id: 9, slug: 'redacted-series', title: 'Redacted Series', status: 'published', type: 'live',
          description: '<p>Public overview.</p>',
          permalink: location.origin + '/network/courses/redacted-series/',
          capabilities: {can_view_content: false},
          syllabus: [{id: 41, title: 'Members session', description: '', start_time: iso(day), duration_minutes: 60}],
        };
        const hiddenCourse = (kind) => {
          if (kind === 'draft') return {id: 51, slug: 'draft-course', title: 'Draft Course', status: 'draft', type: 'live', syllabus: [{id: 52, title: 'Future', start_time: iso(day)}]};
          if (kind === 'tba') return {id: 53, slug: 'tba-course', title: 'TBA Course', status: 'published', type: 'live', syllabus: [{id: 54, title: 'Unscheduled'}]};
          return {id: 55, slug: 'past-course', title: 'Past Course', status: 'published', type: 'live', syllabus: [{id: 56, title: 'Old', start_time: iso(-2 * day)}]};
        };
        const thinCard = {
          id: 7, slug: 'autumn-series', title: 'Autumn Series', status: 'published', type: 'live', access_mode: 'public',
          description: '<p>Public overview.</p>', contributors: [], next_session_time: iso(day),
        };
        function Owner(props) {
          const ref = React.useRef(null);
          const [owner, setOwner] = React.useState(null);
          React.useEffect(() => { setOwner(ref.current); }, []);
          return <div ref={ref} data-iarf-appearance="v1" data-iarf-mode={mode}><AppearanceContext.Provider value={{owner: owner}}>{props.children}</AppearanceContext.Provider></div>;
        }
        function App() {
          if (scenario === 'header-single') return <Owner><h1>Single Night</h1><CourseCalendarHeaderButton course={singleCourse} /></Owner>;
          if (scenario === 'header-redacted') return <Owner><h1>Redacted Series</h1><CourseCalendarHeaderButton course={redactedCourse} /></Owner>;
          if (scenario === 'header-hidden') return <Owner><h1>Hidden states</h1><CourseCalendarHeaderButton course={hiddenCourse(params.get('kind') || 'draft')} /></Owner>;
          if (scenario === 'card') return <Owner><MemoryRouter><h1>Catalogue</h1><CourseGrid items={[thinCard]} scope="all" contentLanguage="en" contentLanguages={[]} lmsSettings={null} isApprovedMember={true} /></MemoryRouter></Owner>;
          return <Owner><h1>Autumn Series</h1><CourseCalendarHeaderButton course={multiCourse} /></Owner>;
        }
        createRoot(document.getElementById('root')).render(<App />);
      `,
            resolveDir: root,
            sourcefile: 'course-calendar-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const pathname = new URL(req.url, 'http://localhost').pathname;
            if (pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (pathname.startsWith('/css/') && names.includes(path.basename(pathname))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(pathname))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}</head><body><main class="iarf-network iarf-app--network" style="max-width:1000px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:0,rest_url:location.origin+'/wp-json/'};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

const DOWNLOAD_CAPTURE = () => {
    window.__icsDownloads = [];
    const originalCreate = URL.createObjectURL.bind(URL);
    URL.createObjectURL = (blob) => {
        const url = originalCreate(blob);
        window.__icsDownloads.push({ url, blob });
        return url;
    };
    const originalClick = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = function () {
        if (String(this.href || '').startsWith('blob:')) {
            window.__icsDownloads.push({ downloadClick: this.download, href: this.href });
        }
        return originalClick.call(this);
    };
};

async function fixture(
    browser,
    {
        scenario = 'header-multi',
        query = '',
        width = 1280,
        mode = 'light',
        failCourse = 0,
        colorScheme = 'light',
    } = {},
) {
    const context = await browser.newContext({ viewport: { width, height: 900 }, colorScheme });
    const page = await context.newPage();
    await page.addInitScript(DOWNLOAD_CAPTURE);
    const errors = [];
    const requests = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.includes('/iarf-lms/v1/courses/by-slug/')) {
            requests.push({
                method: route.request().method(),
                pathname: url.pathname,
                search: url.search,
            });
            if (failCourse && requests.length === 1) {
                return route.fulfill({
                    status: 500,
                    json: { message: 'Temporary calendar failure.' },
                });
            }
            const day = 86400000;
            const at = Date.now();
            return route.fulfill({
                json: {
                    id: 7,
                    slug: 'autumn-series',
                    title: 'Autumn Series',
                    status: 'published',
                    type: 'live',
                    description: '<p>Public overview.</p>',
                    permalink: `${origin}/network/courses/autumn-series/`,
                    syllabus: [
                        {
                            id: 11,
                            title: 'Opening night',
                            start_time: new Date(at + day).toISOString(),
                            duration_minutes: 60,
                            zoom_join_url: 'https://zoom.us/j/111',
                        },
                        {
                            id: 12,
                            title: 'Second session',
                            start_time: new Date(at + 2 * day).toISOString(),
                            duration_minutes: 90,
                        },
                    ],
                },
            });
        }
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto(`${origin}/?scenario=${scenario}${query}`, { waitUntil: 'domcontentloaded' });
    return { context, page, errors, requests };
}

async function downloadBlobs(page) {
    return page.evaluate(async () => {
        const blobs = (window.__icsDownloads || []).filter((entry) => entry.blob);
        const out = [];
        for (const entry of blobs) {
            out.push({
                url: entry.url,
                content: await entry.blob.text(),
                size: entry.blob.size,
                type: entry.blob.type,
            });
        }
        const names = (window.__icsDownloads || [])
            .filter((entry) => entry.downloadClick)
            .map((entry) => entry.downloadClick);
        return { blobs: out, names };
    });
}

const countEvents = (content) => (content.match(/BEGIN:VEVENT/g) || []).length;

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: header opens named dialog; batch count skips noise; provider hrefs follow selection; download fires on click`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { context, page, errors } = await fixture(browser, { scenario: 'header-multi' });
            await page.getByRole('heading', { name: 'Autumn Series' }).first().waitFor();
            const trigger = page.getByRole('button', { name: 'Add to calendar', exact: true });
            await trigger.click();
            const dialog = page.getByRole('dialog', { name: 'Autumn Series', exact: true });
            await dialog.waitFor();
            // Container parent, past and TBA rows are skipped: 11, 12, 21, 22 only.
            await dialog
                .getByRole('button', { name: 'Save all 4 upcoming sessions (.ics)', exact: true })
                .waitFor();
            const options = dialog.locator('#course-calendar-session option');
            assert.equal(await options.count(), 4);
            assert.match(await dialog.textContent(), /Saved events do not update automatically/);
            // Per-session provider link (the batch explainer links to the Google
            // Calendar homepage, so scope to the rendered event template URL).
            const google = dialog.locator('a[href*="calendar/render"]');
            const firstHref = await google.getAttribute('href');
            assert.match(firstHref, /calendar\.google\.com/);
            assert.match(firstHref, /action=TEMPLATE/);
            const firstUrl = new URL(firstHref);
            assert.match(firstUrl.searchParams.get('text'), /Opening night/);
            assert.match(firstUrl.searchParams.get('location'), /zoom\.us\/j\/111/);
            assert.match(firstUrl.searchParams.get('dates'), /^\d{8}T\d{6}Z\/\d{8}T\d{6}Z$/);
            const outlook = dialog.getByRole('link', { name: 'Outlook (personal)', exact: true });
            const outlookUrl = new URL(await outlook.getAttribute('href'));
            assert.equal(outlookUrl.hostname, 'outlook.live.com');
            assert.match(outlookUrl.searchParams.get('subject'), /Opening night/);
            assert.ok(outlookUrl.searchParams.get('startdt'));
            assert.ok(outlookUrl.searchParams.get('enddt'));
            // Switching the chooser retargets provider links to the selected session.
            await dialog.locator('#course-calendar-session').selectOption('22');
            const reselected = new URL(await google.getAttribute('href'));
            assert.match(reselected.searchParams.get('text'), /Child no zoom/);
            assert.equal(reselected.searchParams.get('location'), null);
            // Batch download fires synchronously from the click and carries every event.
            await dialog.locator('#course-calendar-session').selectOption('11');
            await dialog
                .getByRole('button', { name: 'Save all 4 upcoming sessions (.ics)', exact: true })
                .click();
            let captured = await downloadBlobs(page);
            assert.equal(captured.blobs.length, 1);
            assert.equal(captured.names[0], 'autumn-series-sessions.ics');
            assert.equal(countEvents(captured.blobs[0].content), 4);
            assert.match(captured.blobs[0].content, /UID:lms-course-7-session-11@/);
            assert.match(captured.blobs[0].content, /UID:lms-course-7-session-21@/);
            assert.doesNotMatch(captured.blobs[0].content, /ATTENDEE/);
            assert.doesNotMatch(captured.blobs[0].content, /ORGANIZER/);
            assert.doesNotMatch(captured.blobs[0].content, /zoom\.us\/j\/parent/);
            assert.match(captured.blobs[0].content, /zoom\.us\/j\/child-own/);
            // Single-session download carries exactly the selected session.
            await dialog.getByRole('button', { name: 'Apple / other (.ics)', exact: true }).click();
            captured = await downloadBlobs(page);
            assert.equal(captured.blobs.length, 2);
            assert.equal(captured.names[1], 'autumn-series-session-11.ics');
            assert.equal(countEvents(captured.blobs[1].content), 1);
            assert.match(captured.blobs[1].content, /UID:lms-course-7-session-11@/);
            // Escape closes and focus returns to the header trigger.
            await dialog.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
            assert.equal(await trigger.evaluate((el) => el === document.activeElement), true);
            assert.deepEqual(errors, []);
            await context.close();
        } finally {
            await browser.close();
        }
    });

    test(`${name}: single session skips chooser; draft/TBA/past stay hidden; redacted exports omit joining fields`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const single = await fixture(browser, { scenario: 'header-single' });
            await single.page.getByRole('button', { name: 'Add to calendar', exact: true }).click();
            const singleDialog = single.page.getByRole('dialog', {
                name: 'Single Night',
                exact: true,
            });
            await singleDialog.waitFor();
            assert.equal(await singleDialog.locator('#course-calendar-session').count(), 0);
            assert.equal(await singleDialog.getByRole('button', { name: /Save all/ }).count(), 0);
            await singleDialog
                .getByRole('button', { name: 'Apple / other (.ics)', exact: true })
                .click();
            const singleCaptured = await downloadBlobs(single.page);
            assert.equal(singleCaptured.blobs.length, 1);
            assert.equal(countEvents(singleCaptured.blobs[0].content), 1);
            assert.equal(singleCaptured.names[0], 'single-night-session-31.ics');
            assert.deepEqual(single.errors, []);
            await singleDialog.press('Escape');
            await singleDialog.waitFor({ state: 'hidden' });
            await single.context.close();

            for (const kind of ['draft', 'tba', 'past']) {
                const hidden = await fixture(browser, {
                    scenario: 'header-hidden',
                    query: `&kind=${kind}`,
                });
                await hidden.page.getByRole('heading', { name: 'Hidden states' }).waitFor();
                assert.equal(
                    await hidden.page
                        .getByRole('button', { name: 'Add to calendar', exact: true })
                        .count(),
                    0,
                    `${kind} must stay hidden`,
                );
                assert.deepEqual(hidden.errors, []);
                await hidden.context.close();
            }

            const redacted = await fixture(browser, { scenario: 'header-redacted' });
            await redacted.page
                .getByRole('button', { name: 'Add to calendar', exact: true })
                .click();
            const redactedDialog = redacted.page.getByRole('dialog', {
                name: 'Redacted Series',
                exact: true,
            });
            await redactedDialog.waitFor();
            assert.match(await redactedDialog.textContent(), /Joining details are not/);
            const redactedGoogle = new URL(
                await redactedDialog.locator('a[href*="calendar/render"]').getAttribute('href'),
            );
            assert.equal(redactedGoogle.searchParams.get('location'), null);
            await redactedDialog
                .getByRole('button', { name: 'Apple / other (.ics)', exact: true })
                .click();
            const redactedCaptured = await downloadBlobs(redacted.page);
            assert.equal(redactedCaptured.blobs.length, 1);
            assert.doesNotMatch(redactedCaptured.blobs[0].content, /Join online:/);
            assert.doesNotMatch(redactedCaptured.blobs[0].content, /Passcode:/);
            assert.doesNotMatch(redactedCaptured.blobs[0].content, /LOCATION:/);
            assert.match(redactedCaptured.blobs[0].content, /Public overview/);
            assert.deepEqual(redacted.errors, []);
            await redacted.context.close();
        } finally {
            await browser.close();
        }
    });

    test(`${name}: card fetches canonical by-slug once on click with retry; grid action avoids nested links; mobile dark/light stays overflow-free`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { context, page, errors, requests } = await fixture(browser, {
                scenario: 'card',
            });
            await page.getByRole('heading', { name: 'Catalogue' }).waitFor();
            const action = page.getByRole('button', { name: 'Add to calendar', exact: true });
            await action.waitFor();
            assert.equal(await action.evaluate((el) => el.closest('a') === null), true);
            assert.equal(requests.length, 0, 'cards must not fetch calendar details on render');
            await action.click();
            await page.getByRole('dialog', { name: 'Autumn Series', exact: true }).waitFor();
            assert.equal(requests.length, 1);
            assert.equal(requests[0].method, 'GET');
            assert.match(requests[0].pathname, /\/iarf-lms\/v1\/courses\/by-slug\/autumn-series$/);
            await page.getByRole('dialog', { name: 'Autumn Series', exact: true }).press('Escape');
            await context.close();

            const failing = await fixture(browser, { scenario: 'card', failCourse: 1 });
            await failing.page
                .getByRole('button', { name: 'Add to calendar', exact: true })
                .click();
            const retry = failing.page.getByRole('button', {
                name: 'Retry loading calendar details',
                exact: true,
            });
            await retry.waitFor();
            assert.equal(await failing.page.getByRole('dialog').count(), 0);
            assert.equal(failing.requests.length, 1);
            await retry.click();
            await failing.page
                .getByRole('dialog', { name: 'Autumn Series', exact: true })
                .waitFor();
            assert.equal(failing.requests.length, 2, 'retry issues exactly one follow-up request');
            assert.deepEqual(failing.errors, []);
            await failing.context.close();

            for (const mode of ['light', 'dark']) {
                // The portal boundary derives data-iarf-mode from the
                // prefers-color-scheme media query, so drive it via the context.
                const narrow = await fixture(browser, {
                    scenario: 'header-multi',
                    width: 390,
                    mode,
                    query: `&mode=${mode}`,
                    colorScheme: mode,
                });
                await narrow.page.setViewportSize({ width: 390, height: 844 });
                await narrow.page
                    .getByRole('button', { name: 'Add to calendar', exact: true })
                    .click();
                const narrowDialog = narrow.page.getByRole('dialog', {
                    name: 'Autumn Series',
                    exact: true,
                });
                await narrowDialog.waitFor();
                assert.equal(
                    await narrow.page.evaluate(
                        () => document.documentElement.scrollWidth > window.innerWidth,
                    ),
                    false,
                    `${mode} must not overflow at 390px`,
                );
                const appearance = await narrowDialog.evaluate((el) => {
                    const portal = el.closest('[data-iarf-appearance]');
                    const style = window.getComputedStyle(el);
                    return {
                        appearance: portal ? portal.getAttribute('data-iarf-appearance') : null,
                        mode: portal ? portal.getAttribute('data-iarf-mode') : null,
                        color: style.color,
                        background: style.backgroundColor,
                    };
                });
                assert.equal(appearance.appearance, 'v1');
                assert.equal(appearance.mode, mode);
                assert.notEqual(appearance.color, appearance.background);
                assert.doesNotMatch(appearance.background, /rgba\(0,\s*0,\s*0,\s*0\)/);
                assert.deepEqual(narrow.errors, []);
                await narrow.context.close();
            }
            assert.deepEqual(errors, []);
        } finally {
            await browser.close();
        }
    });

    test(`${name}: sync note links signed-in owners to their profile and guests through login`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const owned = await fixture(browser, { scenario: 'header-multi' });
            await owned.page.evaluate(() => {
                window.IARF_Settings = {
                    nonce: 'fixture',
                    user_id: 42,
                    user_slug: 'Jöhn Doe/Smith',
                    app_root: '/custom-root',
                    rest_url: `${window.location.origin}/wp-json/`,
                };
            });
            await owned.page.getByRole('button', { name: 'Add to calendar', exact: true }).click();
            const ownedDialog = owned.page.getByRole('dialog', {
                name: 'Autumn Series',
                exact: true,
            });
            await ownedDialog.waitFor();
            assert.match(await ownedDialog.textContent(), /Prefer automatic updates\?/);
            assert.equal(
                await ownedDialog
                    .getByRole('link', { name: 'Set up calendar sync once', exact: true })
                    .getAttribute('href'),
                '/custom-root/members/J%C3%B6hn%20Doe%2FSmith/calendar?sync=1',
            );
            await ownedDialog.press('Escape');
            await ownedDialog.waitFor({ state: 'hidden' });
            assert.deepEqual(owned.errors, []);
            await owned.context.close();

            const guest = await fixture(browser, { scenario: 'header-multi' });
            await guest.page.evaluate(() => {
                window.IARF_Settings = {
                    nonce: 'fixture',
                    user_id: 0,
                    app_root: '/custom-root',
                    login_url: '/custom-login',
                    rest_url: `${window.location.origin}/wp-json/`,
                };
            });
            await guest.page.getByRole('button', { name: 'Add to calendar', exact: true }).click();
            const guestDialog = guest.page.getByRole('dialog', {
                name: 'Autumn Series',
                exact: true,
            });
            await guestDialog.waitFor();
            const guestHref = await guestDialog
                .getByRole('link', {
                    name: 'Sign in to set up calendar sync once',
                    exact: true,
                })
                .getAttribute('href');
            const guestUrl = new URL(guestHref, origin);
            assert.equal(guestUrl.pathname, '/custom-login');
            assert.equal(
                guestUrl.searchParams.get('redirect_to'),
                `${origin}/custom-root/calendar?sync=1`,
            );
            await guestDialog.press('Escape');
            await guestDialog.waitFor({ state: 'hidden' });
            assert.deepEqual(guest.errors, []);
            await guest.context.close();
        } finally {
            await browser.close();
        }
    });
}
