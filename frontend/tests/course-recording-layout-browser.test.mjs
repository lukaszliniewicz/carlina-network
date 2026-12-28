import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { mkdir } from 'node:fs/promises';
import { chromium } from 'playwright';
import { course, startCourseFixture, viewports } from './helpers/course-timezone-fixture.mjs';

const material = {
    id: 902,
    title: 'Session reading',
    context: 'link',
    url: 'https://example.org/reading',
    download_available: false,
};
const session = (id, title, start_date, extra = {}) => ({
    ...course.syllabus[0],
    id,
    slug: `session-${id}`,
    title,
    start_date,
    description: '<p>Session introduction.</p>',
    occurrences: [],
    attachments: [material],
    media_tracks: [],
    ...extra,
});
const nativeTrack = {
    id: 707,
    entity_type: 'syllabus',
    entity_id: 2,
    role: 'main',
    language_code: 'en',
    timeline_group: 'original',
    readiness_status: 'ready',
    is_default: true,
    sources: [
        {
            provider: 'library',
            library_version_id: 41,
            readiness_status: 'ready',
            is_default: true,
            source_url: '/fixture-recording.mp4',
        },
    ],
};
const sessions = [
    session(1, 'Past cloud session', '2020-01-15T12:00:00Z', {
        recording_url: 'https://example.org/cloud-recording',
    }),
    session(2, 'Past video session', '2020-01-16T12:00:00Z', { media_tracks: [nativeTrack] }),
    session(3, 'Future session', '2035-01-15T12:00:00Z', {
        recording_url: 'https://example.org/future-recording',
        zoom_join_url: 'https://example.org/join',
    }),
    session(4, 'Single occurrence session', '2020-01-15T12:00:00Z', {
        occurrences: [
            session(41, 'Only occurrence', '2035-01-15T12:00:00Z', {
                zoom_join_url: 'https://example.org/only-occurrence',
            }),
        ],
    }),
    session(5, 'Past session without files', '2020-01-15T12:00:00Z', {
        attachments: [],
        recording_url: 'https://example.org/cloud-recording',
    }),
    // Three days ago: its recording may still come. The others are long past that.
    session(
        6,
        'Past session awaiting video',
        new Date(Date.now() - 3 * 86_400_000).toISOString().slice(0, 19).replace('T', ' '),
    ),
    session(7, 'Past session with two time slots', '2020-01-15T12:00:00Z', {
        occurrences: [
            session(71, 'Past first time slot', '2020-01-15T12:00:00Z'),
            session(72, 'Past second time slot', '2020-01-15T18:00:00Z'),
        ],
    }),
    session(8, 'Session with another time slot ahead', '2020-01-15T12:00:00Z', {
        occurrences: [
            session(81, 'Finished time slot', '2020-01-15T12:00:00Z'),
            session(82, 'Upcoming time slot', '2035-01-15T18:00:00Z'),
        ],
    }),
    session(9, 'Undated session', null),
    session(10, 'Ongoing session', new Date(Date.now() - 10 * 60_000).toISOString(), {
        duration_minutes: 60,
    }),
    session(11, 'Past session with processing video', '2020-01-15T12:00:00Z', {
        media_tracks: [{ ...nativeTrack, entity_id: 11, readiness_status: 'processing' }],
    }),
    session(12, 'Future session without a recording plan', '2035-01-15T12:00:00Z', {
        recording_plan: 'not_planned',
    }),
    session(13, 'Past session without a recording plan', '2020-01-15T12:00:00Z', {
        recording_plan: 'not_planned',
    }),
    session(14, 'Session with a recording exception', '2020-01-15T12:00:00Z', {
        recording_plan: 'not_planned',
        occurrences: [
            session(141, 'Inherited no recording', '2020-01-15T12:00:00Z'),
            session(142, 'Recording planned exception', '2020-01-15T12:00:00Z', {
                recording_plan: 'planned',
            }),
        ],
    }),
    session(15, 'Session with an available time-slot video', '2020-01-15T12:00:00Z', {
        occurrences: [
            session(151, 'Recorded first time slot', '2020-01-15T12:00:00Z', {
                media_tracks: [{ ...nativeTrack, entity_id: 151 }],
            }),
            session(152, 'Unrecorded second time slot', '2020-01-15T18:00:00Z'),
        ],
    }),
    session(16, 'Recording available despite changed plan', '2020-01-15T12:00:00Z', {
        recording_plan: 'not_planned',
        media_tracks: [{ ...nativeTrack, entity_id: 16 }],
    }),
    session(17, 'Recorded session with two time slots', '2020-01-15T12:00:00Z', {
        media_tracks: [{ ...nativeTrack, id: 717, entity_id: 17 }],
        occurrences: [
            session(171, 'Main time slot of a recorded session', '2020-01-15T12:00:00Z'),
            session(172, 'Second time slot with its own video', '2020-01-15T18:00:00Z', {
                media_tracks: [{ ...nativeTrack, id: 718, entity_id: 172 }],
            }),
        ],
    }),
    session(18, 'Session with two recorded times', '2020-01-15T12:00:00Z', {
        occurrences: [
            session(181, 'First recorded time', '2020-01-15T12:00:00Z', {
                media_tracks: [
                    {
                        ...nativeTrack,
                        id: 781,
                        entity_id: 181,
                        sources: [
                            {
                                ...nativeTrack.sources[0],
                                source_url: '/fixture-recording-first.mp4',
                            },
                        ],
                    },
                ],
            }),
            session(182, 'Second recorded time', '2020-01-15T18:00:00Z', {
                media_tracks: [
                    {
                        ...nativeTrack,
                        id: 782,
                        entity_id: 182,
                        sources: [
                            {
                                ...nativeTrack.sources[0],
                                source_url: '/fixture-recording-second.mp4',
                            },
                        ],
                    },
                ],
            }),
        ],
    }),
];
let fixture, browser;
before(async () => {
    fixture = await startCourseFixture(path.resolve(import.meta.dirname, '../dist'), {
        ...course,
        recording_plan: 'planned',
        syllabus: sessions,
    });
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations, []);
});

for (const viewport of viewports) {
    for (const item of sessions.slice(0, 2))
        test(`past recording is separate and first: ${item.title}, ${viewport.width}px`, async () => {
            const context = await browser.newContext({
                viewport,
                serviceWorkers: 'block',
                locale: 'en-US',
                timezoneId: 'UTC',
            });
            const page = await context.newPage(),
                errors = [];
            page.on('pageerror', (error) => errors.push(String(error)));
            try {
                await page.goto(
                    `${fixture.origin}/network/courses/1/content/${item.slug}/?lang=en`,
                );
                const recording = page.getByRole('region', { name: 'Recording', exact: true });
                await recording.waitFor();
                assert.equal(await page.locator('.course-recording-placeholder').count(), 0);
                assert.deepEqual(
                    await page
                        .locator('.course-session-content .course-session-section-heading')
                        .allTextContents(),
                    ['Recording', 'Resources', 'About this session'],
                );
                const resources = page.getByRole('region', { name: 'Resources', exact: true });
                assert.equal(
                    await resources.getByRole('link', { name: /Session reading/ }).count(),
                    1,
                );
                assert.equal(await resources.locator('video').count(), 0);
                assert.equal(
                    await resources.getByRole('link', { name: /View Zoom Recording/ }).count(),
                    0,
                );
                if (item.id === 1)
                    assert.equal(
                        await recording
                            .getByRole('link', { name: 'View Zoom Recording' })
                            .getAttribute('href'),
                        item.recording_url,
                    );
                else {
                    await recording.locator('video').waitFor();
                    assert.match(
                        await recording.locator('video').getAttribute('src'),
                        /fixture-recording\.mp4$/,
                    );
                }
                // Once it is over the banner says when it was held; the date does not repeat.
                assert.equal(
                    await page.getByRole('region', { name: 'Date', exact: true }).count(),
                    0,
                );
                assert.equal(
                    await page
                        .locator('.course-session-column')
                        .getByRole('link', { name: /^Join\b/ })
                        .count(),
                    0,
                );
                const boxes = await Promise.all([recording.boundingBox(), resources.boundingBox()]);
                assert.ok(boxes[0].y < boxes[1].y);
                assert.ok(
                    await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
                );
                if (process.env.IARF_RECORDING_SCREENSHOTS) {
                    await mkdir(process.env.IARF_RECORDING_SCREENSHOTS, { recursive: true });
                    await page.screenshot({
                        path: path.join(
                            process.env.IARF_RECORDING_SCREENSHOTS,
                            `session-${item.id}-${viewport.width}.png`,
                        ),
                        fullPage: true,
                    });
                }
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });

    test(`future and single-occurrence schedules stay prominent: ${viewport.width}px`, async () => {
        const context = await browser.newContext({
            viewport,
            serviceWorkers: 'block',
            locale: 'en-US',
            timezoneId: 'UTC',
        });
        const page = await context.newPage();
        try {
            for (const item of sessions.slice(2, 4)) {
                await page.goto(
                    `${fixture.origin}/network/courses/1/content/${item.slug}/?lang=en`,
                );
                // The banner carries the time and a quiet Join; under the tabs the meeting's row
                // has the time, the length and Join together (lessons plan 6.2, zone 1; changed
                // 9 December, when a passcode there without its Join read as broken).
                const href = item.id === 3 ? item.zoom_join_url : item.occurrences[0].zoom_join_url;
                const join = page.locator('.course-hero').getByRole('link', {
                    // The banner names a session's only time slot by the slot.
                    name: `Join: ${item.id === 3 ? item.title : item.occurrences[0].title}`,
                    exact: true,
                });
                await join.waitFor();
                assert.equal(await join.getAttribute('href'), href);
                // Quiet on the page's own meeting, a text link while another is live (step 1).
                assert.match(await join.getAttribute('class'), /^course-join-(quiet|link)$/);
                const meeting = page.getByRole('region', { name: 'Meeting', exact: true });
                await meeting.waitFor();
                assert.match(
                    await meeting.locator('.course-meeting-row-when').innerText(),
                    /60 minutes/,
                );
                const rowJoin = meeting.getByRole('link', { name: /^Join\b/ });
                assert.equal(await rowJoin.count(), 1);
                assert.equal(await rowJoin.getAttribute('href'), href);
                assert.equal(await rowJoin.getAttribute('class'), 'course-join-quiet');
                // Before the session, whether it will be recorded is said in the Meeting
                // footer, not as a separate line outside it (P11).
                const planNote = meeting.locator(
                    '.course-meeting-footer .course-meeting-plan-note',
                );
                assert.equal(await planNote.count(), 1);
                assert.equal(
                    (await planNote.innerText()).trim(),
                    'A recording is planned for this session.',
                );
                assert.equal(
                    await page.locator('.course-recording-plan-note').count(),
                    1,
                    'the plan line is the Meeting footer one, with no separate copy',
                );
                for (const region of ['Recording', 'Time slots', 'Date'])
                    assert.equal(
                        await page.getByRole('region', { name: region, exact: true }).count(),
                        0,
                        region,
                    );
            }
        } finally {
            await context.close();
        }
    });

    test(`a recording alone does not create an empty Resources section: ${viewport.width}px`, async () => {
        const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
        const page = await context.newPage();
        try {
            await page.goto(`${fixture.origin}/network/courses/1/content/session-5/?lang=en`);
            await page.getByRole('region', { name: 'Recording', exact: true }).waitFor();
            assert.equal(
                await page.getByRole('region', { name: 'Resources', exact: true }).count(),
                0,
            );
            assert.deepEqual(
                await page
                    .locator('.course-session-content .course-session-section-heading')
                    .allTextContents(),
                ['Recording', 'About this session'],
            );
        } finally {
            await context.close();
        }
    });

    for (const mode of ['light', 'dark']) {
        test(`missing videos are explained only after sessions end: ${mode}, ${viewport.width}px`, async () => {
            const context = await browser.newContext({
                viewport,
                serviceWorkers: 'block',
                locale: 'en-US',
                timezoneId: 'Europe/Warsaw',
                colorScheme: mode,
            });
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', (error) => errors.push(String(error)));
            try {
                for (const id of [6, 7, 71, 81, 11, 142]) {
                    await page.goto(
                        `${fixture.origin}/network/courses/1/content/session-${id}/?lang=en`,
                    );
                    const placeholder = page.locator('.course-recording-placeholder');
                    await placeholder.waitFor();
                    assert.match(
                        await placeholder.innerText(),
                        id === 6
                            ? /Video not yet available\.\s+Please check back later\./
                            : /No recording has been added\.\s+One was planned for this session/,
                    );
                    const recording = page.getByRole('region', { name: 'Recording', exact: true });
                    assert.equal(await recording.locator('video, iframe').count(), 0);
                    const appearance = await placeholder.evaluate((element) => {
                        const style = getComputedStyle(element);
                        return {
                            color: style.color,
                            background: style.backgroundColor,
                            height: element.getBoundingClientRect().height,
                            overflow: document.documentElement.scrollWidth > innerWidth,
                        };
                    });
                    const luminance = (color) => {
                        const rgb = color
                            .match(/[\d.]+/g)
                            .slice(0, 3)
                            .map(Number)
                            .map((value) => {
                                const channel = value / 255;
                                return channel <= 0.04045
                                    ? channel / 12.92
                                    : ((channel + 0.055) / 1.055) ** 2.4;
                            });
                        return rgb[0] * 0.2126 + rgb[1] * 0.7152 + rgb[2] * 0.0722;
                    };
                    const foreground = luminance(appearance.color),
                        background = luminance(appearance.background);
                    assert.ok(
                        (Math.max(foreground, background) + 0.05) /
                            (Math.min(foreground, background) + 0.05) >=
                            4.5,
                        JSON.stringify(appearance),
                    );
                    assert.ok(appearance.height < 160, 'The notice should remain a small panel');
                    assert.equal(appearance.overflow, false);
                }
                for (const id of [3, 8, 82, 9, 10, 12, 13, 14, 141]) {
                    await page.goto(
                        `${fixture.origin}/network/courses/1/content/session-${id}/?lang=en`,
                    );
                    // The banner's h1 is the session's title, on a time slot's page too
                    // (lessons plan 6.2).
                    const item = sessions.find(
                        (session) =>
                            session.id === id ||
                            session.occurrences.some((occurrence) => occurrence.id === id),
                    );
                    await page
                        .locator('.course-hero')
                        .getByRole('heading', { name: item.title, exact: true, level: 1 })
                        .waitFor();
                    assert.equal(
                        await page.locator('.course-recording-placeholder').count(),
                        0,
                        `No missing-video notice for session ${id}`,
                    );
                    assert.equal(
                        await page.getByRole('region', { name: 'Recording', exact: true }).count(),
                        0,
                    );
                }
                await page.goto(`${fixture.origin}/network/courses/1/content/session-15/?lang=en`);
                const recorded = page.getByRole('region', { name: 'Recording', exact: true });
                await recorded
                    .getByRole('link', {
                        name: 'Open the page for Recorded first time slot',
                        exact: true,
                    })
                    .waitFor();
                await recorded.locator('video').waitFor();
                // One recorded time needs no switch between them (P11).
                assert.equal(
                    await recorded
                        .getByRole('group', { name: 'Recorded times', exact: true })
                        .count(),
                    0,
                );
                assert.equal(await page.locator('.course-recording-placeholder').count(), 0);
                await page.goto(`${fixture.origin}/network/courses/1/content/session-16/?lang=en`);
                await page
                    .getByRole('region', { name: 'Recording', exact: true })
                    .locator('video')
                    .waitFor();
                assert.equal(await page.locator('.course-recording-placeholder').count(), 0);
                await page.goto(`${fixture.origin}/network/courses/1/content/session-3/?lang=en`);
                await page
                    .getByText('A recording is planned for this session.', { exact: true })
                    .waitFor();
                await page.goto(`${fixture.origin}/network/courses/1/content/session-12/?lang=en`);
                await page
                    .getByText('No recording is planned for this session.', { exact: true })
                    .waitFor();
                await page.goto(`${fixture.origin}/network/courses/1/?lang=en`);
                await page
                    .locator('.course-recording-summary')
                    .filter({ hasText: 'Recordings available.' })
                    .waitFor();
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });
    }
}

test("a time slot without a video of its own shows its session's recording", async () => {
    const context = await browser.newContext({
        viewport: viewports[0],
        serviceWorkers: 'block',
        locale: 'en-US',
        timezoneId: 'UTC',
    });
    const page = await context.newPage(),
        errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const open = (id) =>
        page.goto(`${fixture.origin}/network/courses/1/content/session-${id}/?lang=en`);
    try {
        // The session's own page plays its recording under "Recording".
        await open(17);
        await page
            .getByRole('region', { name: 'Recording', exact: true })
            .locator('video')
            .waitFor();
        // The slot that has none of its own shows the session's, and says whose it is.
        await open(171);
        const ofSession = page.getByRole('region', { name: 'Session recording', exact: true });
        await ofSession.locator('video').waitFor();
        assert.match(
            await ofSession.locator('video').getAttribute('src'),
            /fixture-recording\.mp4$/,
        );
        assert.equal(await page.getByRole('region', { name: 'Recording', exact: true }).count(), 0);
        assert.equal(await page.locator('.course-recording-placeholder').count(), 0);
        // A slot with its own video keeps it under "Recording".
        await open(172);
        await page
            .getByRole('region', { name: 'Recording', exact: true })
            .locator('video')
            .waitFor();
        assert.equal(
            await page.getByRole('region', { name: 'Session recording', exact: true }).count(),
            0,
        );
        // Where only another slot was recorded, this slot shows that recording under
        // "Session recording" and links to the page it belongs to (P11).
        await open(152);
        const elsewhere = page.getByRole('region', { name: 'Session recording', exact: true });
        await elsewhere.locator('video').waitFor();
        assert.match(
            await elsewhere.locator('video').getAttribute('src'),
            /fixture-recording\.mp4$/,
        );
        const elsewhereLink = elsewhere.getByRole('link', {
            name: 'Open the page for Recorded first time slot',
            exact: true,
        });
        assert.equal(await elsewhereLink.count(), 1);
        assert.match(await elsewhereLink.getAttribute('href'), /\/content\/session-151\//);
        // A session with nothing recorded gives its slots nothing to fall back on.
        await open(71);
        await page
            .locator('.course-hero')
            .getByText('Past first time slot', { exact: true })
            .waitFor();
        assert.equal(
            await page.getByRole('region', { name: 'Session recording', exact: true }).count(),
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

for (const viewport of viewports) {
    test(`the recording switch plays the chosen time's recording: ${viewport.width}px`, async () => {
        const context = await browser.newContext({
            viewport,
            serviceWorkers: 'block',
            locale: 'en-US',
            timezoneId: 'UTC',
        });
        const page = await context.newPage(),
            errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        try {
            await page.goto(`${fixture.origin}/network/courses/1/content/session-18/?lang=en`);
            const recording = page.getByRole('region', { name: 'Recording', exact: true });
            await recording.waitFor();
            const recordedTimes = recording.getByRole('group', {
                name: 'Recorded times',
                exact: true,
            });
            const first = recordedTimes.getByRole('button', {
                name: 'First recorded time',
                exact: true,
            });
            const second = recordedTimes.getByRole('button', {
                name: 'Second recorded time',
                exact: true,
            });
            await first.waitFor();
            await second.waitFor();
            await recording.locator('video').waitFor();
            assert.equal(await first.getAttribute('aria-pressed'), 'true');
            assert.equal(await second.getAttribute('aria-pressed'), 'false');
            assert.match(
                await recording.locator('video').getAttribute('src'),
                /fixture-recording-first\.mp4$/,
            );
            assert.equal(
                await recording
                    .getByRole('link', {
                        name: 'Open the page for First recorded time',
                        exact: true,
                    })
                    .count(),
                1,
            );
            await second.click();
            await recording.locator('video[src*="fixture-recording-second.mp4"]').waitFor();
            assert.equal(await first.getAttribute('aria-pressed'), 'false');
            assert.equal(await second.getAttribute('aria-pressed'), 'true');
            assert.match(
                await recording.locator('video').getAttribute('src'),
                /fixture-recording-second\.mp4$/,
            );
            assert.equal(
                await recording
                    .getByRole('link', {
                        name: 'Open the page for Second recorded time',
                        exact: true,
                    })
                    .count(),
                1,
            );
            assert.equal(await page.locator('.course-recording-placeholder').count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}

test('a neutral installation makes no recording promise or missing-video placeholder', async () => {
    const neutral = await startCourseFixture(path.resolve(import.meta.dirname, '../dist'), {
        ...course,
        syllabus: [session(600, 'Unspecified recording policy', '2020-01-15T12:00:00Z')],
    });
    const page = await browser.newPage({ serviceWorkers: 'block' });
    try {
        await page.goto(`${neutral.origin}/network/courses/1/content/session-600/`);
        await page
            .locator('.course-hero')
            .getByRole('heading', { name: 'Unspecified recording policy', exact: true, level: 1 })
            .waitFor();
        assert.equal(await page.getByRole('region', { name: 'Recording', exact: true }).count(), 0);
        assert.equal(await page.locator('.course-recording-plan-note').count(), 0);
        await page.goto(`${neutral.origin}/network/courses/1/`);
        await page.getByRole('heading', { name: course.title, exact: true }).first().waitFor();
        assert.equal(await page.locator('.course-recording-summary').count(), 0);
        assert.deepEqual(neutral.violations, []);
    } finally {
        await page.close();
        await neutral.close();
    }
});
