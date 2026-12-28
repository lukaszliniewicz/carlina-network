import { wpI18nStubScript } from './wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { collectStaticAssets } from '../../scripts/bundle-report.mjs';

export const fixtureVersion = 'course-display-timezone-v1';
export const viewports = [
    { width: 1440, height: 1000 },
    { width: 390, height: 844 },
];
export const queries = [
    'e',
    'eu',
    'eur',
    'euro',
    'europ',
    'europe',
    'europe/',
    'europe/w',
    'europe/wa',
    'europe/war',
];
export const firstSessionDate = '2035-01-15T12:00:00Z';
export const course = {
    id: 1,
    slug: '1',
    title: 'Fixture course 1',
    description: '<p>Synthetic course description.</p>',
    status: 'published',
    type: 'live',
    source_language: 'en',
    content_revision: 7,
    published_revision: 7,
    access_mode: 'public',
    timezone: 'UTC',
    image_url: '',
    available_languages: [],
    media_tracks: [],
    organisers: [],
    contributors: [],
    course_materials: [],
    is_enrolled: true,
    capabilities: {
        can_manage_course: false,
        can_translate: false,
        can_publish: false,
        can_view_content: true,
        can_join_discussion: false,
    },
    feature_flags: {},
    syllabus: Array.from({ length: 25 }, (_, index) => ({
        id: index + 1,
        title: `Session ${index + 1}`,
        description: '<p>Synthetic lesson.</p>',
        sort_order: index,
        type: 'live',
        duration_minutes: 60,
        start_date:
            index < 20
                ? `2035-01-${String(index + 15).padStart(2, '0')}T12:00:00Z`
                : index < 24
                  ? '2020-01-15T12:00:00Z'
                  : null,
        attachments: [],
        occurrences: [],
        media_tracks: [],
    })),
};
// Keep every future date valid when the sequence crosses January's month boundary.
course.syllabus.slice(0, 20).forEach((session, index) => {
    session.start_date = new Date(Date.parse(firstSessionDate) + index * 86_400_000).toISOString();
});

export async function startCourseFixture(dist, fixtureCourse = course, options = {}) {
    const manifestBytes = await readFile(path.join(dist, '.vite/manifest.json'));
    const manifest = JSON.parse(manifestBytes);
    const styles = collectStaticAssets(manifest, 'index.html').css;
    const requests = [];
    const violations = [];
    const settings = {
        root: '/wp-json/',
        rest_url: '/wp-json/',
        base_path: '/',
        app_root: '/network',
        user_id: 7,
        user_slug: 'fixture',
        user_name: 'Fixture member',
        approval_status: 'approved',
        is_site_admin: false,
        is_lms_instructor: false,
        locale: 'en',
        initial_groups: [],
        capabilities: { actions: {} },
        ...(options.settings || {}),
    };
    const server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            response.setHeader(
                'Content-Security-Policy',
                "default-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; frame-src 'none'",
            );
            if (url.pathname.startsWith('/wp-json/'))
                requests.push(`${request.method} ${url.pathname}`);
            if (await options.handleRequest?.(request, response, url)) return;
            if (request.method === 'POST' && url.pathname === '/wp-json/iarf/v1/analytics/visit') {
                response.setHeader('Content-Type', 'application/json');
                response.end('{"success":true}');
                return;
            }
            if (request.method !== 'GET') {
                violations.push(`${request.method} ${url.pathname}`);
                response.writeHead(405).end();
                return;
            }
            if (url.pathname.startsWith('/assets/')) {
                const filename = path.basename(url.pathname);
                response.setHeader(
                    'Content-Type',
                    filename.endsWith('.css')
                        ? 'text/css'
                        : filename.endsWith('.js')
                          ? 'text/javascript'
                          : 'application/octet-stream',
                );
                response.setHeader('Cache-Control', 'public, max-age=31536000, immutable');
                response.setHeader('Content-Encoding', 'gzip');
                response.end(gzipSync(await readFile(path.join(dist, 'assets', filename))));
                return;
            }
            response.setHeader('Cache-Control', 'no-store');
            if (url.pathname.startsWith('/wp-json/')) {
                let data;
                if (url.pathname === '/wp-json/iarf-lms/v1/courses/1')
                    data = url.searchParams.has('unused') ? null : fixtureCourse;
                else if (url.pathname === '/wp-json/iarf-lms/v1/courses') data = [fixtureCourse];
                else if (url.pathname.endsWith('/settings'))
                    data = {
                        localization_editor_enabled: false,
                        async_publication_enabled: false,
                        partner_learning_enabled: false,
                    };
                else if (
                    url.pathname.endsWith('/content-languages') ||
                    url.pathname.endsWith('/languages') ||
                    url.pathname.endsWith('/sidebar/groups')
                )
                    data = [];
                else if (url.pathname.endsWith('/partner-learning'))
                    data = { status: 'disabled', items: [] };
                else if (url.pathname.endsWith('/unread-count')) data = { count: 0 };
                else if (
                    url.pathname.endsWith('/work') ||
                    url.pathname.endsWith('/learning-record')
                )
                    data = { items: [] };
                else if (url.pathname.endsWith('/capabilities')) data = { actions: {} };
                else {
                    violations.push(`unspecified API ${url.pathname}`);
                    data = [];
                }
                response.setHeader('Content-Type', 'application/json');
                response.end(JSON.stringify(data));
                return;
            }
            // A language prefix the course is served under (options.prefixedLanguages): the
            // server accepted it, so the page carries it as its content language.
            const prefix = /^\/([a-z]{2,3})\/network\//.exec(url.pathname)?.[1] ?? '';
            const prefixed = Boolean(prefix) && (options.prefixedLanguages || []).includes(prefix);
            if (!url.pathname.startsWith('/network/') && !prefixed) {
                response.writeHead(404).end();
                return;
            }
            const pageSettings = prefixed
                ? {
                      ...settings,
                      content_language: prefix,
                      public_content_languages: options.prefixedLanguages,
                  }
                : settings;
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="/${file}">`).join('')}</head><body class="iarf-app-page">${options.hideSidebar ? '<style>#iarf-network-sidebar{display:none!important}</style>' : ''}<div id="iarf-network-app-root"></div><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(pageSettings)};</script><script type="module" src="/${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            violations.push(String(error));
            response.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    return {
        origin: `http://127.0.0.1:${server.address().port}`,
        manifestBytes,
        requests,
        violations,
        close: () => new Promise((resolve) => server.close(resolve)),
    };
}

export async function settle(page) {
    await page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
}

export async function ready(page) {
    await page.getByRole('heading', { name: course.title, exact: true }).first().waitFor();
    await page.locator('.course-syllabus-row').first().waitFor();
    await settle(page);
}

export async function expectedDate(page, timezone) {
    return page.evaluate(
        ({ date, timezone }) =>
            new Date(date).toLocaleString(undefined, {
                weekday: 'short',
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
                timeZoneName: 'short',
                timeZone: timezone,
            }),
        { date: firstSessionDate, timezone },
    );
}

export async function assertDates(page, timezone) {
    const expected = await expectedDate(page, timezone);
    assert.ok(
        (await page.locator('.course-syllabus-row').first().innerText()).includes(expected),
        `First session must display ${expected}`,
    );
}

export async function openPicker(page, control) {
    if (control === 'legacy') {
        await page.getByRole('button', { name: /^Change timezone from / }).click();
        return page.getByPlaceholder('Search timezone...');
    }
    const input = page.getByRole('combobox', { name: 'Times converted to your timezone:' });
    await input.click();
    return input;
}

export async function searchAndChoose(
    page,
    control,
    timezone = 'Europe/Warsaw',
    progressQueries = queries,
) {
    const input = await openPicker(page, control);
    for (const query of progressQueries) {
        await input.fill(query);
        await settle(page);
    }
    await assertDates(page, 'UTC');
    if (control === 'legacy')
        await page
            .getByRole('button', { name: timezone.replaceAll('_', ' '), exact: true })
            .click();
    else await input.press('Enter');
    await settle(page);
    await assertDates(page, timezone);
}
