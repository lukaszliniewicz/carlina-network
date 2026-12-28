import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { chromium } from 'playwright';
import {
    course,
    startCourseFixture,
    viewports,
    openPicker,
} from './helpers/course-timezone-fixture.mjs';

let fixture, browser;
const occurrence = (id, slug, title, date, description, meeting = '') => ({
    id,
    slug,
    title,
    start_date: date,
    description,
    duration_minutes: 90,
    attachments: [],
    occurrences: [],
    media_tracks: [],
    zoom_join_url: meeting,
    zoom_passcode: meeting ? `fixture-${id}` : '',
});
const parent = {
    ...course.syllabus[0],
    id: 100,
    slug: 'shared-discussion',
    title: 'Shared discussion',
    start_date: '2020-01-15T12:00:00Z',
    description: '<p>Shared introduction for every occurrence.</p>',
    contributors: [
        {
            library_author_id: 901,
            role: 'speaker',
            name: 'Fixture speaker',
            bio: '<p>Speaker background.</p>',
        },
    ],
    attachments: [
        {
            id: 902,
            title: 'Shared reading',
            context: 'link',
            url: 'https://example.org/reading',
            download_available: false,
        },
    ],
    occurrences: [
        occurrence(
            101,
            'opening-discussion',
            'Opening discussion',
            '2035-01-15T12:00:00Z',
            '<p>Introduction and questions.</p>',
            'https://example.org/meeting/opening',
        ),
        occurrence(
            102,
            'advanced-discussion',
            'Advanced discussion',
            '2035-01-16T18:00:00Z',
            '<p>Different case studies.</p>',
            'https://example.org/meeting/advanced',
        ),
        occurrence(
            103,
            'past-discussion',
            'Past discussion',
            '2020-01-15T12:00:00Z',
            '<p>Earlier material.</p>',
            'https://example.org/meeting/past',
        ),
        occurrence(
            104,
            'additional-discussion',
            'Additional discussion',
            null,
            '<p>Joining details will follow.</p>',
        ),
    ],
};

before(async () => {
    fixture = await startCourseFixture(path.resolve(import.meta.dirname, '../dist'), {
        ...course,
        syllabus: [parent],
    });
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations, []);
});

for (const viewport of viewports) {
    test(`Direct parent session lists distinct occurrences and their joining details at ${viewport.width}px`, async () => {
        const context = await browser.newContext({
            viewport,
            serviceWorkers: 'block',
            locale: 'en-US',
            timezoneId: 'UTC',
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        try {
            await page.goto(
                `${fixture.origin}/network/courses/1/content/shared-discussion/?lang=en`,
            );
            // The session's title leads the banner as the page's h1 (lessons plan 6.2).
            await page
                .getByRole('heading', { name: parent.title, exact: true, level: 1 })
                .waitFor();
            assert.match(page.url(), /\/content\/shared-discussion\//);
            // While any time is ahead, the times are rows in Meeting (P11); the "Time slots"
            // section appears at the end of the page only once every time is past.
            const list = page.getByRole('region', { name: 'Meeting', exact: true });
            await list.waitFor();
            assert.equal(
                await page.getByRole('region', { name: 'Time slots', exact: true }).count(),
                0,
            );
            assert.equal(
                await list
                    .getByText('Held at 4 times. Join the one that suits you.', {
                        exact: true,
                    })
                    .count(),
                1,
            );
            // One row per slot (lessons plan 6.2, P1b), not a card each.
            const rows = list.locator('.course-meeting-row');
            assert.equal(await rows.count(), 4);
            assert.equal(await list.getByRole('listitem').count(), 4);
            assert.equal(await list.getByRole('article').count(), 0);
            const slotRow = (title) =>
                rows.filter({ has: page.getByRole('heading', { name: title, exact: true }) });
            const introduction = page.getByText('Shared introduction for every occurrence.', {
                exact: true,
            });
            assert.equal(await introduction.count(), 1);
            const aboutHeading = await page
                .getByRole('heading', { name: 'About this session', exact: true, level: 2 })
                .boundingBox();
            const listBox = await list.boundingBox();
            assert.ok(aboutHeading.y >= listBox.y + listBox.height + 32);
            // Section headings are the h2s; the people's "Speaker" subheading inside About
            // carries the same class and is not a section.
            assert.deepEqual(
                await page
                    .locator('.course-session-content h2.course-session-section-heading')
                    .allTextContents(),
                ['Meeting', 'Resources', 'About this session'],
            );
            // The people are in About now, not a Speaker section of their own (P11).
            const about = page.getByRole('region', { name: 'About this session', exact: true });
            assert.ok(
                (await about.innerText()).includes('Shared introduction for every occurrence.'),
            );
            assert.ok((await about.innerText()).includes('Fixture speaker'));
            const headingStyles = await page
                .locator('.course-session-content h2.course-session-section-heading')
                .evaluateAll((headings) =>
                    headings.map((heading) => {
                        const style = getComputedStyle(heading);
                        return Object.fromEntries(
                            [
                                'fontFamily',
                                'fontSize',
                                'fontWeight',
                                'lineHeight',
                                'color',
                                'letterSpacing',
                                'marginTop',
                                'marginBottom',
                            ].map((property) => [property, style[property]]),
                        );
                    }),
                );
            for (const style of headingStyles) assert.deepEqual(style, headingStyles[0]);
            // The 20px gap under a heading's line now sits on the section header (P11),
            // which holds the icon, the heading and its lead; the heading itself has none.
            assert.equal(headingStyles[0].marginBottom, '0px');
            const headerMargins = await page
                .locator('.course-session-content .course-unit-section-header')
                .evaluateAll((headers) =>
                    headers.map((header) => getComputedStyle(header).marginBottom),
                );
            assert.deepEqual(
                headerMargins,
                headerMargins.map(() => '20px'),
            );
            assert.equal(
                await page
                    .getByText(
                        'Each occurrence has its own schedule, joining details and resources.',
                        { exact: true },
                    )
                    .count(),
                0,
            );
            assert.equal(
                await page
                    .getByRole('region', { name: 'Resources', exact: true })
                    .getByRole('link', { name: /Shared reading/ })
                    .getAttribute('href'),
                'https://example.org/reading',
            );
            const firstRow = await slotRow('Opening discussion').boundingBox();
            const secondRow = await slotRow('Advanced discussion').boundingBox();
            assert.ok(secondRow.y >= firstRow.y + firstRow.height - 1, 'rows stack');
            assert.equal(Math.round(secondRow.width), Math.round(firstRow.width));
            assert.equal(await list.getByRole('link', { name: /^Join: / }).count(), 2);
            for (const [title, slug, meeting, description] of [
                [
                    'Opening discussion',
                    'opening-discussion',
                    'opening',
                    'Introduction and questions.',
                ],
                [
                    'Advanced discussion',
                    'advanced-discussion',
                    'advanced',
                    'Different case studies.',
                ],
            ]) {
                const row = slotRow(title);
                const join = row.getByRole('link', { name: `Join: ${title}`, exact: true });
                assert.equal(
                    await join.getAttribute('href'),
                    `https://example.org/meeting/${meeting}`,
                );
                // Join is a quiet button, not a filled one, with the passcode beside it on
                // the same centre line.
                assert.equal(await join.getAttribute('class'), 'course-join-quiet');
                const passcode = row.locator('.course-meeting-passcode');
                assert.match(await passcode.innerText(), /^Passcode: fixture-10[12]$/);
                const [joinBox, passcodeBox] = await Promise.all([
                    join.boundingBox(),
                    passcode.boundingBox(),
                ]);
                assert.ok(
                    Math.abs(
                        joinBox.y + joinBox.height / 2 - (passcodeBox.y + passcodeBox.height / 2),
                    ) < 1,
                    `${title}: Join and the passcode share a centre line`,
                );
                assert.ok(
                    passcodeBox.x >= joinBox.x + joinBox.width,
                    `${title}: the passcode follows Join`,
                );
                assert.equal(
                    await row.getByRole('link', { name: title, exact: true }).getAttribute('href'),
                    `/network/courses/1/content/${slug}/?lang=en`,
                );
                // The row shows the first line of this time's own note, which differs from
                // the session's (P11), beside its time and joining details.
                assert.equal(
                    (await row.locator('.course-meeting-row-note').innerText()).trim(),
                    description,
                );
                assert.ok((await row.innerText()).includes('90 minutes'));
            }
            assert.equal(
                await slotRow('Past discussion')
                    .getByRole('link', { name: /^Join\b/ })
                    .count(),
                0,
            );
            assert.ok(
                (await slotRow('Additional discussion').innerText()).includes(
                    'Time to be confirmed',
                ),
            );
            assert.ok((await list.innerText()).includes('Meeting link not yet available.'));
            assert.equal(await page.getByText('Session Concluded', { exact: true }).count(), 0);
            const input = await openPicker(page, 'shared');
            await input.fill('New York');
            await page.getByRole('option', { name: /New York/ }).click();
            const expectedTime = (date) =>
                new Date(date).toLocaleTimeString('en-US', {
                    hour: 'numeric',
                    minute: '2-digit',
                    timeZoneName: 'short',
                    timeZone: 'America/New_York',
                });
            for (const item of parent.occurrences.slice(0, 2)) {
                const shown = await slotRow(item.title).innerText();
                assert.ok(shown.includes(expectedTime(item.start_date)), `${item.title}: ${shown}`);
            }
            assert.ok(
                await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            );
            await page.screenshot({
                path: `/tmp/iarf-session-occurrences-${viewport.width}.png`,
                fullPage: true,
            });
            await list.getByRole('link', { name: 'Advanced discussion', exact: true }).click();
            // A time slot's page leads with its session; the slot's name is the line under it.
            await page.waitForURL(/\/content\/advanced-discussion\//);
            await page
                .locator('.course-hero .course-next-session-when, .course-hero .course-unit-held')
                .getByText('Advanced discussion', { exact: true })
                .waitFor();
            await page.getByRole('region', { name: 'Time slots', exact: true }).waitFor({
                state: 'detached',
            });
            assert.equal(
                await page.getByRole('region', { name: 'Time slots', exact: true }).count(),
                0,
            );
            // The banner's quiet Join opens the slot's meeting; under the tabs the slot's row
            // has the time, the length, Join and the passcode together (9 December).
            const join = page
                .locator('.course-hero')
                .getByRole('link', { name: 'Join: Advanced discussion', exact: true });
            assert.equal(await join.getAttribute('href'), 'https://example.org/meeting/advanced');
            assert.equal(await join.getAttribute('class'), 'course-join-quiet');
            const meeting = page.getByRole('region', { name: 'Meeting', exact: true });
            assert.equal(
                await meeting
                    .getByText('One of the 4 times this session is held.', {
                        exact: true,
                    })
                    .count(),
                1,
            );
            // This time's own row leads the Meeting section; the other times follow inside
            // it now, so the row checks are scoped to its row (P11).
            const ownRow = meeting
                .locator('.course-meeting-row')
                .filter({ hasText: 'Advanced discussion' });
            assert.match(
                await ownRow.locator('.course-meeting-row-when').innerText(),
                /90 minutes/,
            );
            const rowJoin = ownRow.getByRole('link', {
                name: 'Join: Advanced discussion',
                exact: true,
            });
            assert.equal(
                await rowJoin.getAttribute('href'),
                'https://example.org/meeting/advanced',
            );
            assert.match(
                await ownRow.locator('.course-meeting-row-actions').innerText(),
                /^Join\s+Passcode: fixture-102$/,
            );
            assert.equal(await page.locator('.course-join-button').count(), 0, 'no filled Join');
            assert.equal(
                await page.getByText('Different case studies.', { exact: true }).count(),
                1,
            );
            assert.equal(
                await page
                    .getByText('Shared introduction for every occurrence.', { exact: true })
                    .count(),
                1,
            );
            assert.deepEqual(
                await page
                    .locator('.course-session-content h2.course-session-section-heading')
                    .allTextContents(),
                ['Meeting', 'Resources', 'About the session'],
            );
            // The other times follow this time's own row inside Meeting, under "Other
            // times": there is no "Other time slots" section any more (P11). Each other
            // time's name links to its own page; this time's own name does not link.
            assert.equal(
                await page.getByRole('region', { name: 'Other time slots', exact: true }).count(),
                0,
            );
            assert.equal(
                await meeting
                    .getByRole('heading', { name: 'Other times', exact: true, level: 3 })
                    .count(),
                1,
            );
            assert.equal(await meeting.locator('.course-meeting-row').count(), 4);
            assert.equal(
                await meeting
                    .getByRole('link', { name: 'Advanced discussion', exact: true })
                    .count(),
                0,
            );
            assert.equal(
                await meeting
                    .getByRole('link', { name: 'Opening discussion', exact: true })
                    .getAttribute('href'),
                '/network/courses/1/content/opening-discussion/?lang=en',
            );
            await page.screenshot({
                path: `/tmp/iarf-session-slot-${viewport.width}.png`,
                fullPage: true,
            });
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}
