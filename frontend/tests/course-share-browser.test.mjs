/**
 * Sharing a course: the Share button and its dialog, links that open
 * content without signing in for those who may make them, and what a visitor who follows one
 * sees. The built app against the banner fixture; the server's own rules are in
 * `lms_share_access_test.php` and `lms_share_link_reads_test.php`.
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { at, MAIN, startBannerFixture } from './helpers/course-banner-fixture.mjs';

const dist = process.env.IARF_LMS_TEST_DIST || path.resolve(import.meta.dirname, '../dist');
const SESSION = '/network/courses/1/content/week-1-opening/';
const TOKEN = 'abcdefghijklm-_p0123456789abcdef0123456789abcdef';
const UNTIL = '2035-02-16T10:00:00Z';
const manager = { whole: true, units: [], live: true, manage: true };
let browser;
let fixture;

before(async () => {
    fixture = await startBannerFixture(dist, { layout: 'immersive' });
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations ?? [], []);
});

/** `opened` answers the opening of a link; `course` changes the course read. */
async function open(
    pathname,
    { signedIn = true, course: change = () => {}, opened = 200, whileOpening = () => {} } = {},
) {
    const context = await browser.newContext({
        viewport: { width: 1280, height: 900 },
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/Berlin',
        reducedMotion: 'reduce',
        permissions: ['clipboard-read', 'clipboard-write'],
    });
    context.setDefaultTimeout(15_000);
    await context.clock.install({ time: at(MAIN, -3 * 24 * 60) });
    const page = await context.newPage();
    const calls = [];
    const errors = [];
    const links = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    if (!signedIn)
        await page.route(
            (url) => url.pathname.startsWith('/network/'),
            async (route) => {
                const response = await route.fetch();
                const body = (await response.text()).replace('"user_id":7', '"user_id":0');
                await route.fulfill({ response, body });
            },
        );
    await page.route(
        (url) => url.pathname === '/wp-json/iarf-lms/v1/courses/1',
        async (route) => {
            calls.push('course');
            const response = await route.fetch();
            const course = await response.json();
            if (!signedIn) {
                course.is_enrolled = false;
                course.capabilities.can_view_content = false;
            }
            change(course);
            await route.fulfill({ response, json: course });
        },
    );
    await page.route(
        (url) => url.pathname.endsWith('/share-links/open'),
        async (route) => {
            calls.push({
                open: route.request().postDataJSON(),
                headers: route.request().headers(),
            });
            await whileOpening(page);
            await route.fulfill({
                status: opened,
                json: opened === 200 ? { course_id: 1, unit_id: 10 } : { code: 'closed' },
            });
        },
    );
    await page.route(
        (url) => /\/courses\/1\/share-links(\/\d+)?$/.test(url.pathname),
        async (route) => {
            const request = route.request();
            if (request.method() === 'GET') return route.fulfill({ json: links });
            if (request.method() === 'DELETE') {
                const id = Number(new URL(request.url()).pathname.split('/').pop());
                links.splice(0, links.length, ...links.filter((link) => link.id !== id));
                return route.fulfill({ json: { id, ended: true } });
            }
            const wanted = request.postDataJSON();
            calls.push({ made: wanted });
            const link = {
                id: links.length + 1,
                token: TOKEN,
                ...wanted,
                created_by: 'Fixture member',
                own: true,
                works: true,
                created_at: '2035-01-17T16:00:00Z',
                expires_at: UNTIL,
                open_count: 0,
                last_opened_at: null,
            };
            links.unshift(link);
            return route.fulfill({ status: 201, json: link });
        },
    );
    await page.goto(`${fixture.origin}${pathname}`);
    await page.locator('.course-hero h1').waitFor();
    return { context, page, calls, errors };
}

const openDialog = async (page) => {
    await page.getByRole('button', { name: 'Share', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Share' });
    await dialog.waitFor();
    return dialog;
};
const clipboard = (page) => page.evaluate(() => navigator.clipboard.readText());

test('anyone can share the session they are on, or the whole course', async () => {
    const { context, page, errors } = await open(`${SESSION}?lang=de&t=90`, { signedIn: false });
    try {
        const dialog = await openDialog(page);
        const address = dialog.getByRole('textbox', { name: 'Address of this page' });
        // The language stays in the address; the place in the recording does not.
        const session = `${fixture.origin}${SESSION}?lang=de`;
        assert.equal(await address.inputValue(), session);
        await dialog.getByRole('button', { name: 'Copy link' }).click();
        await dialog.getByRole('button', { name: 'Copied' }).waitFor();
        assert.equal(await clipboard(page), session);
        const facebook = dialog.getByRole('link', { name: 'Facebook' });
        assert.ok((await facebook.getAttribute('href')).endsWith(encodeURIComponent(session)));
        assert.match(await facebook.getAttribute('rel'), /noopener/);

        await dialog.getByRole('radio', { name: /The whole course/ }).check();
        assert.equal(await address.inputValue(), `${fixture.origin}/network/courses/1/?lang=de`);
        // Links that need no account are for those the server names.
        assert.equal(await dialog.getByText('Links that open without signing in').count(), 0);
        await page.keyboard.press('Escape');
        await dialog.waitFor({ state: 'detached' });
        assert.equal(
            await page.evaluate(() => document.activeElement?.getAttribute('aria-label')),
            'Share',
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a manager makes a link, copies it and ends it', async () => {
    const { context, page, calls, errors } = await open(SESSION, {
        course: (course) => {
            course.capabilities.share_links = manager;
        },
    });
    try {
        const dialog = await openDialog(page);
        assert.equal(
            await dialog.getByLabel('Opens').evaluate((box) => box.selectedOptions[0].text),
            'Week 1: Opening',
        );
        await dialog.getByLabel('Works for').selectOption('90');
        await dialog.getByLabel('Who it is for (optional)').fill('Sangha in Lisbon');
        // Joining the live meeting is a choice, never the default.
        assert.equal(await dialog.getByRole('checkbox').isChecked(), false);
        await dialog.getByRole('button', { name: 'Make a link' }).click();
        const row = dialog.getByRole('listitem').filter({ hasText: 'Sangha in Lisbon' });
        await row.waitFor();
        assert.deepEqual(calls.find((call) => call.made).made, {
            unit_id: 10,
            days: 90,
            include_live: false,
            note: 'Sangha in Lisbon',
        });
        await row.getByRole('button', { name: /^Copy/ }).click();
        await row.getByText('Copied', { exact: true }).waitFor();
        assert.equal(await clipboard(page), `${fixture.origin}${SESSION}#share=${TOKEN}`);
        await row.getByRole('button', { name: 'End link' }).click();
        await row.getByRole('button', { name: 'Yes, end it' }).click();
        await row.waitFor({ state: 'detached' });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a speaker is offered only their own sessions, no live meeting and at most 90 days', async () => {
    const { context, page } = await open(SESSION, {
        course: (course) => {
            course.capabilities.share_links = {
                whole: false,
                units: [20],
                live: false,
                manage: false,
            };
        },
    });
    try {
        const dialog = await openDialog(page);
        const options = (label) => dialog.getByLabel(label).locator('option').allInnerTexts();
        assert.deepEqual(await options('Opens'), ['Week 2: Practice']);
        assert.deepEqual(await options('Works for'), ['7 days', '30 days', '90 days']);
        assert.equal(await dialog.getByRole('checkbox').count(), 0);
    } finally {
        await context.close();
    }
});

test('a visitor with a link reads that session; the token leaves the address first', async () => {
    let shownWhileOpening = '';
    const { context, page, calls, errors } = await open(`${SESSION}#share=${TOKEN}`, {
        signedIn: false,
        course: (course) => {
            // They hold another link too, which ends sooner: each session has its own date.
            course.share_access = {
                whole: null,
                units: [
                    { id: 30, expires_at: '2035-01-05T10:00:00Z' },
                    { id: 10, expires_at: UNTIL },
                ],
            };
            // As the server sends it: text, and "0" for a session with no parent.
            for (const unit of course.syllabus) unit.parent_id = '0';
            course.syllabus.find((unit) => unit.id === 10).attachments = [
                {
                    id: 900,
                    title: 'A book for members',
                    download_url: '/wp-json/iarf-lms/v1/courses/1/attachments/900/download',
                    download_available: true,
                    members_only: true,
                },
            ];
        },
        whileOpening: async (opening) => {
            await opening.waitForTimeout(500);
            shownWhileOpening = await opening.locator('body').innerText();
        },
    });
    try {
        await page.getByText('Shared with you by link. Open until 16 February 2035.').waitFor();
        await page.locator('.course-session-content').waitFor();
        assert.doesNotMatch(
            shownWhileOpening,
            /not found/i,
            'a course being opened is not missing',
        );
        assert.match(shownWhileOpening, /Loading course/);
        // The Library keeps a members-only work for members: no link that would be refused.
        await page.getByText('This file is for members. Please sign in to open it.').waitFor();
        assert.equal(await page.locator('a[href*="/attachments/900/"]').count(), 0);
        assert.equal(new URL(page.url()).hash, '');
        // The link is opened once, before the course is read, and without the page's nonce.
        const at = calls.findIndex((call) => call.open);
        assert.ok(at >= 0 && at < calls.indexOf('course'), 'the course was read too early');
        assert.equal(calls.filter((call) => call.open).length, 1);
        assert.deepEqual(calls[at].open, { token: TOKEN });
        assert.equal(calls[at].headers['x-wp-nonce'], undefined);
        assert.equal(await page.getByText('This content is public.').count(), 0);

        // Any other session is still closed, and says which one the link opens.
        await page.locator('.course-unit-contents-back').click();
        await page
            .locator('.course-outline-list a', { hasText: 'Week 2: Practice' })
            .first()
            .click();
        await page.getByRole('heading', { name: 'Sign in and enrol' }).waitFor();
        await page.getByRole('link', { name: 'Week 1: Opening', exact: true }).first().waitFor();
        assert.match(
            await page.locator('.course-share-notice').innerText(),
            /Your link opens Week 1: Opening until 16 February 2035/,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a link that has ended says so, and one that could not be asked about can be retried', async () => {
    const ended = await open(`${SESSION}#share=${TOKEN}`, { signedIn: false, opened: 404 });
    const busy = await open(`${SESSION}#share=${TOKEN}`, { signedIn: false, opened: 503 });
    try {
        await ended.page.getByText('This link no longer works.').waitFor();
        assert.equal(new URL(ended.page.url()).hash, '');
        await busy.page.getByText('This link could not be opened just now.').waitFor();
        await busy.page.getByRole('button', { name: 'Try again' }).click();
        await busy.page.waitForFunction(() => document.querySelector('.course-share-notice'));
        assert.equal(busy.calls.filter((call) => call.open).length, 2);
    } finally {
        await Promise.all([ended.context.close(), busy.context.close()]);
    }
});

test('a member who has access anyway sees no notice about a link', async () => {
    const { context, page } = await open(`${SESSION}#share=${TOKEN}`, { opened: 404 });
    try {
        await page.locator('.course-session-content').waitFor();
        assert.equal(await page.locator('.course-share-notice').count(), 0);
    } finally {
        await context.close();
    }
});

test('the place for the appearance control takes no room while it is empty', async () => {
    const { context, page } = await open(SESSION, { signedIn: false });
    try {
        const height = await page.evaluate(() => {
            const box = document.createElement('div');
            box.className = 'network-anonymous-appearance';
            document.querySelector('.iarf-network').prepend(box);
            return box.getBoundingClientRect().height + (box.offsetParent ? 1 : 0);
        });
        assert.equal(height, 0);
    } finally {
        await context.close();
    }
});
