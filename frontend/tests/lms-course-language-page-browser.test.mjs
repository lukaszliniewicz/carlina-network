import assert from 'node:assert/strict';
import { test } from 'node:test';
import path from 'node:path';
import { chromium, firefox } from 'playwright';
import { course, startCourseFixture } from './helpers/course-timezone-fixture.mjs';

const languages = [
    ['en', 'English'],
    ['de', 'German'],
    ['ja', 'Japanese'],
];
const tracks = languages.flatMap(([language], index) => [
    {
        id: index + 1,
        role: index ? 'dub' : 'main',
        dub_mode: 'separate_video',
        language_code: language,
        readiness_status: 'ready',
        timeline_group: 'original',
        sources: [
            {
                provider: 'library',
                readiness_status: 'ready',
                source_url: `/fixture-${language}.mp4`,
            },
        ],
    },
    {
        id: index + 11,
        role: 'subtitle',
        language_code: language,
        readiness_status: 'ready',
        timeline_group: 'original',
        sources: [
            {
                provider: 'library',
                readiness_status: 'ready',
                source_url: `/fixture-${language}.vtt`,
            },
        ],
    },
]);
function localizedCourse(language) {
    return {
        ...course,
        title: `${language} course`,
        description: `<p>${language} description</p>`,
        resolved_language: language,
        requested_language: language,
        feature_flags: { localized_public_reads: true },
        available_languages: languages.map(([code]) => ({
            language: code,
            source: code === 'en',
            has_translated_session: code !== 'en',
            learner_ready_session_count: 1,
            available_delivery_level: 'audio',
        })),
        syllabus: [
            {
                ...course.syllabus[0],
                slug: 'lesson',
                title: `${language} lesson`,
                description: `<p>${language} lesson description</p>`,
                start_date: '2020-01-15T12:00:00Z',
                media_tracks: tracks,
            },
        ],
    };
}

// Firefox starts and renders the built page several times slower than Chromium while the gate
// runs six suites at once: on 14 December 2026 it missed 10 s and 30 s limits in three gates in a
// row, then passed alone in about 10 s. The limits catch a page that never answers, not a slow one.
function stepTimeout(name) {
    return name === 'firefox' ? 30_000 : 10_000;
}

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: built course page offers Try again after a failed read`, async () => {
        // The course query retries once, so the read fails until the test lets it through.
        let failing = true;
        const fixture = await startCourseFixture(
            process.env.IARF_LMS_TEST_DIST || path.resolve(import.meta.dirname, '../dist'),
            localizedCourse('en'),
            {
                async handleRequest(request, response, url) {
                    if (url.pathname !== '/wp-json/iarf-lms/v1/courses/1') return false;
                    response.setHeader('Content-Type', 'application/json');
                    if (failing) {
                        response.statusCode = 503;
                        response.end(JSON.stringify({ message: 'Temporarily unavailable' }));
                    } else {
                        response.end(JSON.stringify(localizedCourse('en')));
                    }
                    return true;
                },
            },
        );
        const browser = await engine.launch({ headless: true });
        try {
            const page = await browser.newPage({ serviceWorkers: 'block', locale: 'en-US' });
            page.setDefaultTimeout(stepTimeout(name));
            const errors = [];
            page.on('pageerror', (error) => errors.push(error.message));
            await page.goto(`${fixture.origin}/network/courses/1/?lang=en`);
            // Nothing loaded before, so the failure names no language. The error waits for
            // the query's one retry, which a cold Firefox in a busy gate took over 30 s to reach.
            await page
                .getByRole('heading', { name: 'Could not load this course', exact: true })
                .waitFor({ timeout: 2 * stepTimeout(name) });
            assert.equal(await page.getByText('Course not found.').count(), 0);
            failing = false;
            await page.getByRole('button', { name: 'Try again', exact: true }).click();
            await page.getByRole('heading', { name: 'en course', exact: true }).waitFor();
            assert.equal(
                await page.getByRole('alert').filter({ hasText: 'Could not load' }).count(),
                0,
            );
            assert.deepEqual(errors, []);
            assert.deepEqual(fixture.violations, []);
        } finally {
            await browser.close();
            await fixture.close();
        }
    });

    test(`${name}: built course page switches text and player defaults without refresh`, async () => {
        const requests = [];
        const fixture = await startCourseFixture(
            process.env.IARF_LMS_TEST_DIST || path.resolve(import.meta.dirname, '../dist'),
            localizedCourse('en'),
            {
                async handleRequest(request, response, url) {
                    if (url.pathname === '/wp-json/iarf-lms/v1/courses/1') {
                        const language = url.searchParams.get('lang') || 'en';
                        requests.push(language);
                        response.setHeader('Content-Type', 'application/json');
                        response.end(JSON.stringify(localizedCourse(language)));
                        return true;
                    }
                    if (url.pathname.startsWith('/fixture-')) {
                        response.setHeader(
                            'Content-Type',
                            url.pathname.endsWith('.vtt') ? 'text/vtt' : 'video/mp4',
                        );
                        response.end(url.pathname.endsWith('.vtt') ? 'WEBVTT\n\n' : '');
                        return true;
                    }
                    return false;
                },
            },
        );
        const browser = await engine.launch({ headless: true });
        try {
            const page = await browser.newPage({ serviceWorkers: 'block', locale: 'en-US' });
            page.setDefaultTimeout(stepTimeout(name));
            const errors = [];
            page.on('pageerror', (error) => errors.push(error.message));
            await page.goto(`${fixture.origin}/network/courses/1/?lang=en`);
            await page.getByRole('heading', { name: 'en course', exact: true }).waitFor();
            await page.evaluate(() => {
                window.languageTestDocument = true;
            });
            for (const [code, label] of languages.slice(1)) {
                await page.getByRole('button', { name: /^Course language:/ }).click();
                await page.getByRole('radio', { name: new RegExp(`^${label}`) }).check();
                await page.getByRole('button', { name: `Use ${label}`, exact: true }).click();
                await page.getByRole('heading', { name: `${code} course`, exact: true }).waitFor();
                await page.getByText(`${code} description`, { exact: true }).waitFor();
                await page
                    .getByRole('button', { name: `Course language: ${label}`, exact: true })
                    .waitFor();
                assert.equal(new URL(page.url()).searchParams.get('lang'), code);
            }
            await page.getByRole('link', { name: 'Course Content', exact: true }).click();
            await page.getByRole('heading', { name: 'ja lesson', exact: true }).waitFor();
            for (const [code, label] of [languages[2], languages[1], languages[0]]) {
                if (code !== 'ja') {
                    await page.getByRole('button', { name: /^Course language:/ }).click();
                    await page.getByRole('radio', { name: new RegExp(`^${label}`) }).check();
                    await page.getByRole('button', { name: `Use ${label}`, exact: true }).click();
                }
                await page.getByRole('heading', { name: `${code} lesson`, exact: true }).waitFor();
                await page.waitForFunction((language) => {
                    const labels = [...document.querySelectorAll('label')];
                    const audio = document.getElementById(
                        labels.find((x) => x.textContent.trim() === 'Spoken language')?.htmlFor,
                    );
                    const captions = document.getElementById(
                        labels.find((x) => x.textContent.trim() === 'Subtitles')?.htmlFor,
                    );
                    return (
                        audio?.value === String(['en', 'de', 'ja'].indexOf(language)) &&
                        captions?.value === language
                    );
                }, code);
            }
            assert.equal(await page.evaluate(() => window.languageTestDocument), true);
            assert.ok(requests.includes('de') && requests.includes('ja'));
            assert.deepEqual(errors, []);
            assert.deepEqual(fixture.violations, []);
        } finally {
            await browser.close();
            await fixture.close();
        }
    });
}
