import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';
import { settle } from './helpers/course-timezone-fixture.mjs';
import { inPlaceBody, startTextsFixture } from './helpers/course-texts-fixture.mjs';

// The reading side of course texts (lessons plan P3, session page P11) in the release build:
// Readings rows on a unit's page, the reading page, recording times, material references, the
// teaser and the fallback line. Every body goes through the real page policy; the fixture is
// invented text.

const dist = path.resolve(import.meta.dirname, '../dist');
const desktop = { width: 1440, height: 900 };
const phone = { width: 375, height: 812 };
const narrow = { width: 320, height: 640 };
const unitPath = (slug) => `/network/courses/1/content/${slug}/`;
const textPath = (slug, id) => `${unitPath(slug)}text/${id}/`;

let browser;
const fixtures = [];
before(async () => {
    browser = await chromium.launch({
        headless: true,
        args: ['--autoplay-policy=no-user-gesture-required'],
    });
});
after(async () => {
    await browser?.close();
    for (const fixture of fixtures) {
        await fixture.close();
        assert.deepEqual(fixture.violations, []);
    }
});

const fixtureWith = async (options) => {
    const fixture = await startTextsFixture(options);
    fixtures.push(fixture);
    return fixture;
};

async function open(fixture, address, { viewport = desktop, ...contextOptions } = {}) {
    const context = await browser.newContext({
        viewport,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'UTC',
        ...contextOptions,
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${fixture.origin}${address}`);
    return { context, page, errors };
}

async function done({ context, page, errors }) {
    assert.equal(await page.evaluate(() => window.__iarfPwned), undefined);
    assert.ok(
        await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
        'the page never scrolls sideways',
    );
    assert.deepEqual(errors, []);
    await context.close();
}

const media = (page) => page.locator('#recording video, #recording audio').first();
const playingNear = (page, seconds) =>
    page.waitForFunction(
        (target) => {
            const element = document.querySelector('#recording video, #recording audio');
            return (
                element instanceof HTMLMediaElement &&
                !element.paused &&
                Math.abs(element.currentTime - target) < 5
            );
        },
        seconds,
        { timeout: 15_000 },
    );
// Scrolls may be smooth: wait until the element has arrived in view.
const arrives = (page, selector) =>
    page.waitForFunction((target) => {
        const box = document.querySelector(target)?.getBoundingClientRect();
        return Boolean(box && box.bottom > 0 && box.top < innerHeight);
    }, selector);
const focused = (page) =>
    page.evaluate(() => {
        const element = document.activeElement;
        return element
            ? `${element.tagName.toLowerCase()}${element.id ? `#${element.id}` : ''}:${(element.textContent || '').trim().slice(0, 40)}`
            : '';
    });

for (const viewport of [desktop, phone])
    test(`one text is a Readings row, its place makes it Continue, and a time plays the recording and Back returns, ${viewport.width}px`, async () => {
        const fixture = await fixtureWith();
        const session = await open(fixture, unitPath('unit-10'), { viewport });
        const { page } = session;
        const readings = page.getByRole('region', { name: 'Readings', exact: true });
        await readings.waitFor();

        // Readings sits after the recording, before the materials; the text itself is not read
        // in place on this page.
        const order = await page.evaluate(() =>
            [
                ...document.querySelectorAll(
                    '.course-session-content .course-session-section-heading',
                ),
            ].map((heading) => heading.textContent?.trim()),
        );
        assert.deepEqual(order, ['Recording', 'Readings', 'Resources', 'About this session']);
        assert.equal(await page.locator('.course-text-body').count(), 0);
        assert.equal(fixture.pageRequests.length, 0, 'the session page reads no text body');
        const row = readings.getByRole('link', { name: /Before we meet/ });
        assert.equal(await row.getAttribute('href'), textPath('unit-10', 501));
        assert.equal(
            (await row.locator('.course-reading-title').textContent()).trim(),
            'Before we meet',
        );
        assert.equal(
            (await row.locator('.course-reading-meta').textContent()).trim(),
            '3 min read',
        );
        assert.equal((await row.locator('.course-reading-action').textContent()).trim(), 'Read');
        await row.click();
        await page.waitForURL(`**${textPath('unit-10', 501)}`);
        const body = page.locator('.course-text-body');
        await body.locator('p').first().waitFor();

        // A material reference opens like the material's own "Read": the reader, at the page.
        const material = body.locator('a.iarf-lms-material');
        assert.equal(
            await material.getAttribute('href'),
            `${fixture.origin}/library/reader/41?reader_page=16`,
        );
        assert.equal(await material.getAttribute('target'), '_blank');
        assert.match(await material.getAttribute('rel'), /noopener/);

        // Stopping part way through keeps a place on this device; back on the session page the
        // row says Continue, with how far, instead of Read. Stop short of the end, which clears
        // the place; going back up to the reader's Back keeps it.
        await page.evaluate(() => {
            const heading = document.getElementById('h-a-first-encounter');
            if (heading)
                window.scrollTo(
                    0,
                    Math.max(0, heading.getBoundingClientRect().top + window.scrollY - 100),
                );
        });
        await page.waitForFunction(
            () => localStorage.getItem('iarf-learner-place:text:1:501:en') !== null,
        );
        await page.locator('.course-reader-back').click();
        await page.waitForURL(`**${unitPath('unit-10')}`);
        const continued = page
            .getByRole('region', { name: 'Readings', exact: true })
            .getByRole('link', { name: /Before we meet/ });
        assert.match(
            (await continued.locator('.course-reading-place').textContent())
                .replace(/\s+/g, ' ')
                .trim(),
            /^You stopped (near the start|about halfway|near the end)$/,
        );
        assert.equal(
            (await continued.locator('.course-reading-action').textContent()).trim(),
            'Continue',
        );
        const saved = await page.evaluate(
            () =>
                JSON.parse(localStorage.getItem('iarf-learner-place:text:1:501:en') || '{}').value,
        );
        await continued.click();
        await page.waitForURL(`**${textPath('unit-10', 501)}`);
        await page.locator('.course-text-body p').first().waitFor();
        // Continue opens at the kept place, with no offer to resume as Read would make.
        await page.waitForFunction(
            (index) => {
                const box = document
                    .querySelector('.course-text-body')
                    ?.children[index]?.getBoundingClientRect();
                return Boolean(box && box.bottom > 0 && box.top < innerHeight);
            },
            saved,
            { timeout: 15_000 },
        );
        assert.equal(await page.locator('.course-text-resume').count(), 0);

        const seek = page.getByRole('link', { name: 'Play the recording from 05:00' });
        await seek.scrollIntoViewIfNeeded();
        await seek.click();
        await page.waitForURL(`**${unitPath('unit-10')}?t=300`);
        await playingNear(page, 300);
        assert.match(await focused(page), /^section#recording/);
        await arrives(page, '#recording');
        const back = page.getByRole('button', { name: 'Back to where I was' });
        await back.waitFor();
        const box = await back.boundingBox();
        assert.ok(box.height >= 44 && box.height < 56, `Back is ${box.height}px high, one line`);
        await back.click();
        await page.waitForFunction(
            () => document.activeElement?.getAttribute('data-iarf-seek') === '300',
        );
        await arrives(page, 'a[data-iarf-seek="300"]');
        await back.waitFor({ state: 'detached' });

        // Seeking again from another time plays from there.
        const last = page.getByRole('link', { name: 'Play the recording from 09:00' });
        await last.scrollIntoViewIfNeeded();
        await last.click();
        await page.waitForURL(`**${unitPath('unit-10')}?t=540`);
        await playingNear(page, 540);
        await done(session);
    });

test('two texts are Readings rows; the reading page renders every construct through the page policy', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, unitPath('unit-20'), {
        permissions: ['clipboard-read', 'clipboard-write'],
    });
    const { page } = session;
    const list = page.getByRole('region', { name: 'Readings', exact: true });
    await list.waitFor();
    assert.deepEqual(
        await list
            .getByRole('link')
            .evaluateAll((rows) =>
                rows.map((row) => [
                    row.querySelector('.course-reading-title')?.textContent?.trim(),
                    row.querySelector('.course-reading-meta')?.textContent?.trim(),
                    row.querySelector('.course-reading-action')?.textContent?.trim(),
                ]),
            ),
        [
            ['Reading the sources', '2 min read', 'Read'],
            ['Practice notes', '1 min read', 'Read'],
        ],
    );
    assert.equal(await page.locator('.course-text-body').count(), 0);
    assert.equal(fixture.pageRequests.length, 0, 'the rows read no body');

    await list.getByRole('link', { name: /Reading the sources/ }).click();
    await page.waitForURL(`**${textPath('unit-20', 502)}`);
    const title = page.getByRole('heading', { level: 1, name: 'Reading the sources' });
    await title.waitFor();
    const body = page.locator('.course-text-body');
    await body.locator('p').first().waitFor();

    // The slim bar: back to the session; the reading time sits under the title.
    const bar = page.locator('.course-reader-bar');
    assert.equal(await bar.getByRole('link').first().getAttribute('href'), unitPath('unit-20'));
    assert.match(await bar.innerText(), /Session 2\s+·\s+Practices/);
    assert.doesNotMatch(await bar.innerText(), /min read/);
    assert.equal(
        await page.locator('.course-reader-header .course-text-meta').innerText(),
        '2 min read',
    );

    // On this page: the outline, the current section marked.
    const contents = page.getByRole('navigation', { name: 'On this page' });
    assert.equal(await contents.getByRole('link').count(), 5);
    await page.evaluate(() =>
        document.getElementById('h-reading-the-sources-2')?.scrollIntoView({ block: 'start' }),
    );
    await page.waitForFunction(
        () =>
            document
                .querySelector('.course-text-contents [aria-current="location"]')
                ?.getAttribute('href') === '#h-reading-the-sources-2',
    );
    await contents.getByRole('link', { name: 'Café conversations' }).click();
    await page.waitForFunction(() => document.activeElement?.id === 'h-cafe-conversations');
    assert.equal(new URL(page.url()).hash, '#h-cafe-conversations');

    // Every construct, through the real sanitiser.
    // Diagrams render as they come near the viewport.
    await body.locator('figure.iarf-mermaid').scrollIntoViewIfNeeded();
    await body.locator('figure.iarf-mermaid .iarf-mermaid-rendered svg').waitFor();
    // The diagram opens in the existing viewer, from the keyboard as from a click on it.
    await body.getByRole('button', { name: /^Open diagram viewer/ }).focus();
    await page.keyboard.press('Enter');
    await page.getByRole('dialog').waitFor();
    await page.keyboard.press('Escape');
    await page.getByRole('dialog').waitFor({ state: 'detached' });
    // Both tables fit the column here, so neither is a scrolling region.
    assert.equal(await body.locator('.tableWrapper').count(), 2);
    assert.equal(await body.locator('.tableWrapper[role], .tableWrapper[tabindex]').count(), 0);
    // A document of another site is asked for only after a press, and keeps the policy's sandbox.
    assert.equal(await body.locator('iframe').count(), 0);
    await body.locator('.iarf-iframe-wrapper button').click();
    assert.equal(
        await body.locator('.iarf-iframe-wrapper iframe').getAttribute('sandbox'),
        'allow-downloads allow-forms allow-popups allow-presentation allow-same-origin allow-scripts',
    );
    await page.waitForFunction(() =>
        document.querySelector('.course-text-body time.iarf-local-time')?.getAttribute('title'),
    );
    const newTabLinks = await body.locator('a[target="_blank"]').all();
    assert.ok(newTabLinks.length > 0, 'the text has links that open a new tab');
    for (const link of newTabLinks) assert.match(await link.getAttribute('rel'), /noopener/);

    // Recording times: 09:42 opens the unit's recording; 1:18:02 names a slot this unit lacks.
    const seek = body.getByRole('link', { name: 'Play the recording from 09:42' });
    assert.equal(await seek.getAttribute('href'), `${unitPath('unit-20')}?t=582`);
    assert.equal(await body.locator('.iarf-lms-seek-plain').innerText(), '1:18:02');
    assert.equal(await body.locator('a[data-iarf-seek="4682"]').count(), 0);
    // Materials: the reader at its page, the handout as a link.
    assert.deepEqual(
        await body
            .locator('a.iarf-lms-material')
            .evaluateAll((links) => links.map((link) => link.href)),
        [`${fixture.origin}/library/reader/41?reader_page=16`, 'https://example.org/handout'],
    );

    // Copy link beside a heading, shown on focus; the heading's name is its title alone, and the
    // id stays on the heading.
    const heading = body.getByRole('heading', { name: 'Café conversations', exact: true });
    assert.equal(await heading.getAttribute('id'), 'h-cafe-conversations');
    assert.equal(await heading.locator('button').count(), 0);
    const copy = body.getByRole('button', { name: 'Copy a link to “Café conversations”' });
    assert.equal(
        await copy.evaluate((button) => button.previousElementSibling?.id),
        'h-cafe-conversations',
    );
    assert.equal(await copy.evaluate((element) => getComputedStyle(element).opacity), '0');
    // By keyboard: after a mouse click, focus set by a script is not always shown.
    await heading.focus();
    await page.keyboard.press('Tab');
    assert.ok(await copy.evaluate((element) => element === document.activeElement));
    assert.equal(await copy.evaluate((element) => getComputedStyle(element).opacity), '1');
    await copy.click();
    assert.equal(
        await page.evaluate(() => navigator.clipboard.readText()),
        `${fixture.origin}${textPath('unit-20', 502)}#h-cafe-conversations`,
    );

    // Previous and next: through the unit's texts, then to the unit and the next unit.
    const pager = page.getByRole('navigation', { name: 'Previous and next' });
    assert.equal(
        await pager.getByRole('link', { name: /Previous/ }).getAttribute('href'),
        unitPath('unit-20'),
    );
    await pager.getByRole('link', { name: /Next/ }).click();
    await page.waitForURL(`**${textPath('unit-20', 503)}`);
    await page.waitForFunction(() => document.activeElement?.tagName === 'H1');
    assert.match(await focused(page), /^h1(#[^:]+)?:Practice notes$/);
    assert.equal(
        await pager.getByRole('link', { name: /Next/ }).getAttribute('href'),
        unitPath('unit-30'),
    );
    await pager.getByRole('link', { name: /Previous/ }).click();
    await page.waitForURL(`**${textPath('unit-20', 502)}`);
    await page.waitForFunction(() => document.activeElement?.textContent === 'Reading the sources');
    await done(session);
});

test('markup the page policy forbids never reaches the page', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, textPath('unit-20', 503));
    const { page } = session;
    const body = page.locator('.course-text-body');
    await body.locator('p').first().waitFor();
    for (const selector of [
        'script',
        'style',
        'img',
        'circle',
        'iframe',
        'a[href^="javascript"]',
        '[onerror]',
    ])
        assert.equal(await body.locator(selector).count(), 0, selector);
    // The only drawing left is the heading's own copy-link icon.
    assert.equal(
        await body
            .locator('svg')
            .evaluateAll(
                (icons) => icons.filter((icon) => !icon.closest('.course-text-anchor')).length,
            ),
        0,
    );
    assert.match(await body.innerText(), /a bad link and @someone\./);
    assert.notEqual(await page.evaluate(() => getComputedStyle(document.body).display), 'none');
    await done(session);
});

test('an address the page cannot decode, or an outline entry without an id, leaves the text readable', async () => {
    const fixture = await fixtureWith({
        extraOutline: [{ id: '', level: 2, text: 'Nowhere to go' }],
    });
    for (const hash of ['#%', '#%E0%A4']) {
        const session = await open(fixture, `${textPath('unit-20', 502)}${hash}`);
        const { page } = session;
        await page.getByRole('heading', { level: 1, name: 'Reading the sources' }).waitFor();
        await page.locator('.course-text-body p').first().waitFor();
        const contents = page.getByRole('navigation', { name: 'On this page' });
        assert.equal(
            await contents.getByRole('link').count(),
            5,
            'the entry without an id is left out',
        );
        assert.equal(await contents.getByRole('link', { name: 'Nowhere to go' }).count(), 0);
        await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
        await page.waitForFunction(() =>
            document.querySelector('.course-text-contents [aria-current="location"]'),
        );
        await done(session);
    }
});

test('"Back to where I was" is one control: a later time replaces the earlier one', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, textPath('unit-10', 501));
    const { page } = session;
    // From the text's own page a time opens the session's page, with the way back.
    const first = page.getByRole('link', { name: 'Play the recording from 05:00' });
    await first.waitFor();
    await first.scrollIntoViewIfNeeded();
    await first.click();
    await page.waitForURL(`**${unitPath('unit-10')}?t=300`);
    await playingNear(page, 300);
    const back = page.getByRole('button', { name: 'Back to where I was' });
    await back.waitFor();
    assert.equal(await back.count(), 1);
    await back.click();
    await page.waitForFunction(
        () => document.activeElement?.getAttribute('data-iarf-seek') === '300',
    );
    await back.waitFor({ state: 'detached' });
    // A later time from the text back in the reader offers exactly one way back, to that time.
    const later = page.getByRole('link', { name: 'Play the recording from 09:00' });
    await later.scrollIntoViewIfNeeded();
    await later.click();
    await page.waitForURL(`**${unitPath('unit-10')}?t=540`);
    await playingNear(page, 540);
    await arrives(page, '#recording');
    await back.first().waitFor();
    assert.equal(await back.count(), 1, 'exactly one way back');
    await back.click();
    await page.waitForFunction(
        () => document.activeElement?.getAttribute('data-iarf-seek') === '540',
    );
    assert.equal(new URL(page.url()).pathname, textPath('unit-10', 501));
    await back.waitFor({ state: 'detached' });
    assert.equal(await back.count(), 0);
    await done(session);
});

test('the place is kept with the address and its language, and used for that address only', async () => {
    const fixture = await fixtureWith({ language: 'de' });
    const address = `${textPath('unit-20', 502)}?lang=de`;
    const session = await open(fixture, address);
    const { page } = session;
    const seek = page.getByRole('link', { name: 'Play the recording from 09:42' });
    await seek.waitFor();
    await seek.scrollIntoViewIfNeeded();
    await seek.click();
    await page.waitForURL((url) => url.pathname === unitPath('unit-20'));
    assert.deepEqual(
        await page.evaluate(() =>
            Object.keys(sessionStorage).filter((key) => key.startsWith('iarf-reading-place:')),
        ),
        [`iarf-reading-place:${address}`],
    );
    await page.goBack();
    await page.waitForURL((url) => `${url.pathname}${url.search}` === address);
    await page.waitForFunction(
        () => document.activeElement?.getAttribute('data-iarf-seek') === '582',
    );
    await done(session);
});

test('arriving by a link forgets a kept place, so a reload does not jump to it', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, textPath('unit-20', 502));
    const { page } = session;
    const seek = page.getByRole('link', { name: 'Play the recording from 09:42' });
    await seek.waitFor();
    await seek.scrollIntoViewIfNeeded();
    await seek.click();
    await page.waitForURL(`**${unitPath('unit-20')}?t=582`);
    const kept = () =>
        page.evaluate(() =>
            Object.keys(sessionStorage).filter((key) => key.startsWith('iarf-reading-place:')),
        );
    assert.equal((await kept()).length, 1);
    // Back to the text by its Readings row, not by Back: the place is forgotten.
    await page
        .getByRole('region', { name: 'Readings', exact: true })
        .getByRole('link', { name: /Reading the sources/ })
        .click();
    await page.waitForURL(`**${textPath('unit-20', 502)}`);
    await page.locator('.course-text-body p').first().waitFor();
    await page.waitForFunction(() =>
        Object.keys(sessionStorage).every((key) => !key.startsWith('iarf-reading-place:')),
    );
    await page.reload();
    await page.locator('.course-text-body p').first().waitFor();
    await settle(page);
    assert.notEqual(
        await page.evaluate(() => document.activeElement?.getAttribute('data-iarf-seek')),
        '582',
    );
    assert.ok(await page.evaluate(() => scrollY < 200), 'the page opens at the top');
    await done(session);
});

// seekTo clamps as the resume path does; Chromium already stopped at the end without it, so this
// guards the outcome (the end, no error), not the clamp itself.
test('a time past the end of the recording lands at its end, from the reader and at ?t=', async () => {
    const fixture = await fixtureWith({
        texts: {
            501: {
                syllabus_id: 10,
                title: 'Before we meet',
                body: `${inPlaceBody}<p>Long after the end, at <a class="iarf-lms-seek" data-iarf-seek="99999" href="#recording">27:46:39</a>.</p>`,
                minutes: 3,
            },
        },
    });
    const atEnd = (page) =>
        page.waitForFunction(() => {
            const element = document.querySelector('#recording video, #recording audio');
            return (
                element instanceof HTMLMediaElement &&
                Number.isFinite(element.duration) &&
                element.currentTime > element.duration - 1
            );
        });
    let session = await open(fixture, textPath('unit-10', 501));
    let { page } = session;
    // From the reader: an ordinary time first, then one past the end, through Back.
    const early = page.getByRole('link', { name: 'Play the recording from 05:00' });
    await early.waitFor();
    await early.scrollIntoViewIfNeeded();
    await early.click();
    await page.waitForURL(`**${unitPath('unit-10')}?t=300`);
    await playingNear(page, 300);
    const back = page.getByRole('button', { name: 'Back to where I was' });
    await back.waitFor();
    await back.click();
    await page.waitForFunction(
        () => document.activeElement?.getAttribute('data-iarf-seek') === '300',
    );
    const late = page.getByRole('link', { name: 'Play the recording from 27:46:39' });
    await late.scrollIntoViewIfNeeded();
    await late.click();
    await page.waitForURL(`**${unitPath('unit-10')}?t=99999`);
    await atEnd(page);
    await done(session);

    session = await open(fixture, `${unitPath('unit-10')}?t=99999`);
    ({ page } = session);
    await atEnd(page);
    await done(session);
});

test('a move to another unit carries no way back with it', async () => {
    const fixture = await fixtureWith({
        texts: {
            501: { syllabus_id: 10, title: 'Before we meet', body: inPlaceBody, minutes: 3 },
            505: {
                syllabus_id: 50,
                title: 'After the groups',
                body: '<p>Both groups came back to one question at <a class="iarf-lms-seek" data-iarf-seek="60" href="#recording">01:00</a>.</p>',
                minutes: 1,
            },
        },
    });
    const session = await open(fixture, textPath('unit-10', 501));
    const { page } = session;
    const seek = page.getByRole('link', { name: 'Play the recording from 05:00' });
    await seek.waitFor();
    await seek.scrollIntoViewIfNeeded();
    await seek.click();
    await page.waitForURL(`**${unitPath('unit-10')}?t=300`);
    await playingNear(page, 300);
    const back = page.getByRole('button', { name: 'Back to where I was' });
    await back.waitFor();
    // The drilled outline's back button shows the whole list; a row there moves to the
    // other unit in the app.
    await page.locator('.course-unit-contents-back').click();
    await page.locator('.course-outline-list').waitFor();
    await page
        .locator('.course-session-outline')
        .getByRole('link', { name: /Recorded in two groups/ })
        .click();
    await page.waitForURL(`**${unitPath('unit-50')}`);
    const row = page
        .getByRole('region', { name: 'Readings', exact: true })
        .getByRole('link', { name: /After the groups/ });
    await row.waitFor();
    assert.equal(await row.getAttribute('href'), textPath('unit-50', 505));
    await settle(page);
    assert.equal(await back.count(), 0, 'no way back to the other unit');
    await done(session);
});

test('a table is a scrolling region only when it is wider than the column, numbered when more than one is', async () => {
    const wide = (caption) =>
        `<div class="tableWrapper"><table style="width: 1200px;"><colgroup><col style="width: 600px;"><col style="width: 600px;"></colgroup><tbody><tr><th colspan="1" rowspan="1" colwidth="600"><p>${caption}</p></th><th colspan="1" rowspan="1" colwidth="600"><p>Year</p></th></tr><tr><td colspan="1" rowspan="1" colwidth="600"><p>An invented row</p></td><td colspan="1" rowspan="1" colwidth="600"><p>1900</p></td></tr></tbody></table></div>`;
    const fixture = await fixtureWith({
        texts: {
            501: {
                syllabus_id: 10,
                title: 'Before we meet',
                body: `<p>Three tables follow.</p>${wide('First')}<p>Between them.</p><div class="tableWrapper"><table style="width: 200px;"><colgroup><col style="width: 200px;"></colgroup><tbody><tr><td colspan="1" rowspan="1" colwidth="200"><p>Small</p></td></tr></tbody></table></div>${wide('Second')}`,
                minutes: 1,
            },
        },
    });
    let session = await open(fixture, textPath('unit-10', 501));
    let { page } = session;
    const body = page.locator('.course-text-body');
    await body.locator('table').first().waitFor();
    const labels = () =>
        body
            .locator('.tableWrapper')
            .evaluateAll((wrappers) =>
                wrappers.map((wrapper) => [
                    wrapper.getAttribute('role'),
                    wrapper.getAttribute('tabindex'),
                    wrapper.getAttribute('aria-label'),
                ]),
            );
    await page.waitForFunction(() => document.querySelectorAll('.tableWrapper[role]').length === 2);
    assert.deepEqual(await labels(), [
        ['region', '0', 'Table 1; scroll horizontally to see more columns'],
        [null, null, null],
        ['region', '0', 'Table 2; scroll horizontally to see more columns'],
    ]);
    await done(session);

    // Fixture F on a phone: only the 350px table overflows, and it is not numbered. Wider, it fits.
    session = await open(await fixtureWith(), textPath('unit-20', 502), { viewport: phone });
    ({ page } = session);
    const phoneBody = page.locator('.course-text-body');
    await phoneBody.locator('table').first().waitFor();
    await page.waitForFunction(() => document.querySelectorAll('.tableWrapper[role]').length === 1);
    assert.deepEqual(
        await phoneBody
            .getByRole('region', { name: /scroll horizontally/ })
            .evaluateAll((regions) => regions.map((region) => region.getAttribute('aria-label'))),
        ['Table; scroll horizontally to see more columns'],
    );
    await page.setViewportSize(desktop);
    await page.waitForFunction(() => document.querySelectorAll('.tableWrapper[role]').length === 0);
    assert.equal(
        await phoneBody.locator('.tableWrapper[tabindex], .tableWrapper[aria-label]').count(),
        0,
    );
    await done(session);
});

test('under a language prefix the reading side keeps the prefix on every address', async () => {
    const fixture = await fixtureWith({ language: 'de', prefixedLanguages: ['de'] });
    const prefixed = (path) => `/de${path}`;
    const session = await open(fixture, prefixed(unitPath('unit-20')), {
        permissions: ['clipboard-read', 'clipboard-write'],
    });
    const { page } = session;
    const row = page
        .getByRole('region', { name: 'Readings', exact: true })
        .getByRole('link', { name: /Reading the sources/ });
    await row.waitFor();
    assert.equal(await row.getAttribute('href'), prefixed(textPath('unit-20', 502)));
    await page.evaluate(() => {
        window.__iarfSameDocument = true;
    });
    await row.click();
    await page.waitForURL((url) => url.pathname === prefixed(textPath('unit-20', 502)));
    const body = page.locator('.course-text-body');
    await body.locator('p').first().waitFor();
    assert.equal(await page.evaluate(() => window.__iarfSameDocument), true, 'no document load');
    assert.ok(
        fixture.pageRequests.every((search) => new URLSearchParams(search).get('lang') === 'de'),
    );

    // The recording time's href, the copied heading link and the pager keep the prefix.
    const seek = body.getByRole('link', { name: 'Play the recording from 09:42' });
    assert.equal(await seek.getAttribute('href'), `${prefixed(unitPath('unit-20'))}?t=582`);
    await body.getByRole('button', { name: 'Copy a link to “Café conversations”' }).click();
    assert.equal(
        await page.evaluate(() => navigator.clipboard.readText()),
        `${fixture.origin}${prefixed(textPath('unit-20', 502))}#h-cafe-conversations`,
    );
    assert.equal(
        await page
            .getByRole('navigation', { name: 'Previous and next' })
            .getByRole('link', { name: /Next/ })
            .getAttribute('href'),
        prefixed(textPath('unit-20', 503)),
    );

    // The time opens the session's recording under the prefix, in the same document.
    await seek.scrollIntoViewIfNeeded();
    await seek.click();
    await page.waitForURL(
        (url) => url.pathname === prefixed(unitPath('unit-20')) && url.search === '?t=582',
    );
    await playingNear(page, 582);
    assert.equal(await page.evaluate(() => window.__iarfSameDocument), true, 'no document load');
    await page.getByRole('button', { name: 'Back to where I was' }).click();
    await page.waitForURL((url) => url.pathname === prefixed(textPath('unit-20', 502)));
    await done(session);

    // Opened directly, the prefixed text page stays where it is.
    const direct = await open(fixture, prefixed(textPath('unit-20', 503)));
    await direct.page.getByRole('heading', { level: 1, name: 'Practice notes' }).waitFor();
    await settle(direct.page);
    assert.equal(new URL(direct.page.url()).pathname, prefixed(textPath('unit-20', 503)));
    await done(direct);
});

for (const viewport of [desktop, phone, narrow])
    test(`a time on the text's own page opens the recording and Back returns to the place, ${viewport.width}px`, async () => {
        const fixture = await fixtureWith();
        const session = await open(fixture, textPath('unit-20', 502), { viewport });
        const { page } = session;
        const seek = page.getByRole('link', { name: 'Play the recording from 09:42' });
        await seek.waitFor();
        await seek.scrollIntoViewIfNeeded();
        await seek.click();
        await page.waitForURL(`**${unitPath('unit-20')}?t=582`);
        await playingNear(page, 582);
        await arrives(page, '#recording');
        // The focus moves to the recording section.
        await page.waitForFunction(() => document.activeElement?.id === 'recording');
        const back = page.getByRole('button', { name: 'Back to where I was' });
        await back.click();
        await page.waitForURL(`**${textPath('unit-20', 502)}`);
        await page.waitForFunction(
            () => document.activeElement?.getAttribute('data-iarf-seek') === '582',
        );
        await arrives(page, 'a[data-iarf-seek="582"]');
        await done(session);
    });

test("a time slot's page lists its session's texts; a slot's time opens that slot", async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, unitPath('unit-30'));
    const { page } = session;
    const row = page
        .getByRole('region', { name: 'Readings', exact: true })
        .getByRole('link', { name: /For both groups/ });
    await row.waitFor();
    assert.equal(await row.getAttribute('href'), textPath('unit-30', 504));
    await row.click();
    await page.waitForURL(`**${textPath('unit-30', 504)}`);
    await page.locator('.course-text-body p').first().waitFor();
    const seek = page.getByRole('link', { name: 'Play the recording from 02:00' });
    assert.equal(await seek.getAttribute('href'), `${unitPath('unit-31')}?t=120`);
    await seek.click();
    await page.waitForURL(`**${unitPath('unit-31')}?t=120`);
    await playingNear(page, 120);
    const list = page.getByRole('region', { name: 'Readings', exact: true });
    assert.equal(await list.getByRole('link').count(), 1);
    assert.equal(await list.getByRole('link').getAttribute('href'), textPath('unit-30', 504));
    assert.equal(
        await list.locator('.course-unit-section-lead').innerText(),
        'From the session: the same at every time.',
    );
    await page.getByRole('button', { name: 'Back to where I was' }).click();
    await page.waitForURL(`**${textPath('unit-30', 504)}`);
    await page.waitForFunction(
        () => document.activeElement?.getAttribute('data-iarf-seek') === '120',
    );
    assert.equal(new URL(page.url()).pathname, textPath('unit-30', 504));
    await done(session);
});

test("a time slot without a video shows the session's, and a time opens it there", async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, `${unitPath('unit-51')}?t=200`);
    const { page } = session;
    const recording = page.getByRole('region', { name: 'Session recording', exact: true });
    await recording.waitFor();
    assert.equal(await recording.getAttribute('id'), 'recording');
    await playingNear(page, 200);
    await arrives(page, '#recording');
    assert.equal(await page.getByRole('region', { name: 'Recording', exact: true }).count(), 0);
    await done(session);
});

const box = (locator) => locator.boundingBox();

for (const viewport of [desktop, phone, narrow])
    test(`the bar is one quiet row: back, the next time and Join as a text link, ${viewport.width}px`, async () => {
        const fixture = await fixtureWith({ joinUrl: 'https://meet.example.org/fixture' });
        const session = await open(fixture, textPath('unit-20', 502), { viewport });
        const { page } = session;
        const title = page.getByRole('heading', { level: 1, name: 'Reading the sources' });
        await title.waitFor();
        await page.locator('.course-text-body p').first().waitFor();
        const bar = page.locator('.course-reader-bar');
        const height = (await box(bar)).height;
        assert.ok(height <= (viewport.width >= 640 ? 56 : 48), `bar ${height}px`);

        // Back: one line, its name the unit's label and its full title.
        const back = bar.getByRole('link', { name: /^Session 2\s+Practices$/ });
        assert.equal(await back.count(), 1);
        assert.ok((await box(back)).height >= 44);

        // The next meeting: the time and a quiet Join; no filled button, no other times.
        assert.equal(await bar.locator('.course-join-button').count(), 0);
        assert.equal(await bar.locator('.course-join-link').count(), 1);
        assert.equal(
            await bar.locator('.course-next-session-times, .course-next-session-more').count(),
            0,
        );
        const full = bar.locator('.course-next-session-full');
        const short = bar.locator('.course-next-session-short');
        assert.equal(await short.getAttribute('aria-hidden'), 'true');
        assert.match(
            await bar.locator('.course-next-session').ariaSnapshot(),
            /Next: Sat 20 Jan, 16:00 UTC/,
        );
        if (viewport.width >= 640) {
            assert.ok(await full.isVisible());
            assert.ok(!(await short.isVisible()));
        } else {
            assert.ok(await short.isVisible());
            assert.equal(await short.innerText(), '20 Jan, 16:00');
            assert.ok((await box(full)).width <= 1, 'the full time is off screen, still read');
        }

        // The reading time sits under the title and above the text.
        const time = page.locator('.course-reader-header .course-text-meta');
        assert.equal(await time.innerText(), '2 min read');
        assert.equal(await bar.getByText('min read').count(), 0);
        const [titleBox, timeBox, bodyBox] = await Promise.all([
            box(title),
            box(time),
            box(page.locator('.course-text-body')),
        ]);
        assert.ok(timeBox.y >= titleBox.y + titleBox.height, 'below the title');
        assert.ok(timeBox.y - (titleBox.y + titleBox.height) <= 12, 'about 0.5rem under it');
        assert.ok(timeBox.y + timeBox.height <= bodyBox.y, 'above the text');
        await done(session);
    });

for (const viewport of [desktop, phone])
    test(`while the meeting is live the bar's Join is filled, with "Live now", ${viewport.width}px`, async () => {
        const fixture = await fixtureWith({
            joinUrl: 'https://meet.example.org/fixture',
            liveNow: true,
        });
        const session = await open(fixture, textPath('unit-20', 502), { viewport });
        const { page } = session;
        const bar = page.locator('.course-reader-bar');
        const join = bar.locator('.course-join-button');
        await join.waitFor();
        assert.equal(await join.count(), 1);
        assert.equal(await page.locator('.course-join-button').count(), 1, 'one filled Join');
        assert.ok(await bar.locator('.course-live-badge').isVisible());
        assert.equal(await bar.locator('.course-join-link').count(), 0);
        const joinHeight = (await box(join)).height;
        assert.ok(Math.abs(joinHeight - 36) <= 1, `Join ${joinHeight}px`);
        const height = (await box(bar)).height;
        assert.ok(height <= (viewport.width >= 640 ? 56 : 48), `bar ${height}px`);
        await done(session);
    });

// Diagrams (Reading polish B). A wide one, invented: five steps from left to right.
const wideDiagramBody =
    `<p>The order of a gathering, from first to last.</p>` +
    `<figure class="iarf-mermaid"><div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span><strong class="iarf-mermaid-title">The order of a gathering</strong></div>` +
    `<div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">flowchart LR\n  A[Arrival and welcome] --&gt; B[Opening words] --&gt; C[First reading] --&gt; D[Conversation in pairs] --&gt; E[Closing words]</code></pre></div>` +
    `<figcaption class="iarf-mermaid-caption">Five steps, left to right.</figcaption></figure>`;
const wideDiagramTexts = {
    502: { syllabus_id: 20, title: 'Reading the sources', body: wideDiagramBody, minutes: 1 },
};

const renderedDiagram = async (page) => {
    const figure = page.locator('.course-text-body figure.iarf-mermaid').first();
    await figure.scrollIntoViewIfNeeded();
    await figure.locator('.iarf-mermaid-rendered svg').waitFor();
    return figure;
};

/** The stage's background, the first node's fill and the drawing's own background, as rgb. */
const diagramColours = (figure) =>
    figure.evaluate((element) => {
        const context = document.createElement('canvas').getContext('2d', {
            willReadFrequently: true,
        });
        const rgb = (colour) => {
            context.clearRect(0, 0, 1, 1);
            context.fillStyle = colour;
            context.fillRect(0, 0, 1, 1);
            const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;
            return `rgb(${red}, ${green}, ${blue})`;
        };
        const svg = element.querySelector('.iarf-mermaid-rendered svg');
        const shape = svg.querySelector('g.node :is(rect, path, polygon, circle)');
        return {
            stage: rgb(
                getComputedStyle(element.querySelector('.iarf-mermaid-stage')).backgroundColor,
            ),
            node: rgb(getComputedStyle(shape).fill),
            drawing: rgb(svg.style.backgroundColor),
        };
    });

const stageScroll = (stage) =>
    stage.evaluate((element) => ({
        scrollWidth: element.scrollWidth,
        clientWidth: element.clientWidth,
        scrollLeft: element.scrollLeft,
    }));

const inStage = (node, stage) =>
    node.x >= stage.x - 0.5 && node.x + node.width <= stage.x + stage.width + 0.5;

for (const viewport of [desktop, phone])
    test(`a wide diagram is never drawn below three quarters of its size: its stage scrolls from the left, ${viewport.width}px`, async () => {
        const fixture = await fixtureWith({ texts: wideDiagramTexts });
        const session = await open(fixture, textPath('unit-20', 502), { viewport });
        const { page } = session;
        const figure = await renderedDiagram(page);
        const svg = figure.locator('.iarf-mermaid-rendered svg');
        const scale = await svg.evaluate(
            (element) => element.getBoundingClientRect().width / element.viewBox.baseVal.width,
        );
        assert.ok(scale >= 0.75 - 0.005, `drawn at ${scale.toFixed(3)} of its natural size`);

        const stage = figure.locator('.iarf-mermaid-stage');
        const scroll = await stageScroll(stage);
        assert.ok(scroll.scrollWidth > scroll.clientWidth, JSON.stringify(scroll));
        assert.equal(scroll.scrollLeft, 0);
        const first = figure.locator('svg g.node').filter({ hasText: 'Arrival' });
        assert.ok(inStage(await box(first), await box(stage)), 'the first step is in view');

        const last = figure.locator('svg g.node').filter({ hasText: 'Closing words' });
        assert.ok(!inStage(await box(last), await box(stage)), 'the last step starts out of view');
        await last.scrollIntoViewIfNeeded();
        assert.ok((await stageScroll(stage)).scrollLeft > 0);
        assert.ok(inStage(await box(last), await box(stage)), 'the last step scrolls into view');

        await figure.locator('.iarf-mermaid-rendered').click({ position: { x: 12, y: 12 } });
        await page.getByRole('dialog', { name: 'Diagram viewer' }).waitFor();
        await page.keyboard.press('Escape');
        await done(session);
    });

test('a diagram that fits does not scroll and stays centred, 1440px', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, textPath('unit-20', 502));
    const figure = await renderedDiagram(session.page);
    const stage = figure.locator('.iarf-mermaid-stage');
    const scroll = await stageScroll(stage);
    assert.ok(scroll.scrollWidth <= scroll.clientWidth, JSON.stringify(scroll));
    const stageBox = await box(stage);
    const drawing = await box(figure.locator('.iarf-mermaid-rendered svg'));
    const centre = (rect) => rect.x + rect.width / 2;
    assert.ok(Math.abs(centre(drawing) - centre(stageBox)) <= 2, 'the drawing is centred');
    await done(session);
});

for (const [start, other] of [
    ['light', 'dark'],
    ['dark', 'light'],
])
    test(`a diagram is drawn in the page's colours and again when ${start} turns ${other}, without a reload`, async () => {
        const fixture = await fixtureWith();
        const session = await open(fixture, textPath('unit-20', 502), { colorScheme: start });
        const { page } = session;
        const figure = await renderedDiagram(page);
        const white = 'rgb(255, 255, 255)';
        const lightFill = 'rgb(232, 242, 255)';
        const before = await diagramColours(figure);
        assert.equal(before.drawing, before.stage, 'the drawing carries the stage colour');
        if (start === 'dark') {
            assert.notEqual(before.stage, white);
            assert.notEqual(before.node, lightFill);
        }

        // The figure never goes back to its source block while it is drawn again.
        await figure.evaluate((element) => {
            window.__diagramStates = [];
            new MutationObserver(() =>
                window.__diagramStates.push(element.dataset.iarfMermaidState),
            ).observe(element, { attributes: true, attributeFilter: ['data-iarf-mermaid-state'] });
        });
        await page.emulateMedia({ colorScheme: other });
        await page.locator(`[data-iarf-mode="${other}"]`).first().waitFor({ state: 'attached' });
        await page.waitForFunction((node) => {
            const shape = document.querySelector(
                '.course-text-body .iarf-mermaid-rendered svg g.node :is(rect, path, polygon, circle)',
            );
            return (
                shape && getComputedStyle(shape).fill.replace(/\s/g, '') !== node.replace(/\s/g, '')
            );
        }, before.node);
        const after = await diagramColours(figure);
        assert.notEqual(after.node, before.node);
        assert.notEqual(after.stage, before.stage);
        assert.equal(after.drawing, after.stage);
        const dark = start === 'dark' ? before : after;
        assert.notEqual(dark.stage, white, 'the dark stage is not white');
        assert.notEqual(dark.node, lightFill, 'dark nodes are not the light blue');
        const states = await page.evaluate(() => window.__diagramStates);
        assert.ok(
            states.length > 0 && states.every((state) => state === 'rendered'),
            String(states),
        );
        await done(session);
    });

test('a teaser shows the title, the reading time and the way in, never an error', async () => {
    const enrol = await fixtureWith({ viewer: false });
    let session = await open(enrol, textPath('unit-10', 501));
    let { page } = session;
    await page.getByRole('heading', { level: 1, name: 'Before we meet' }).waitFor();
    await page.getByRole('button', { name: 'Enrol now' }).waitFor();
    assert.equal(
        await page.locator('.course-reader-header .course-text-meta').innerText(),
        '3 min read',
    );
    assert.equal(await page.locator('.course-text-body, [role="alert"]').count(), 0);
    // Enrolling reads the text again: the body appears without a reload.
    await page.getByRole('button', { name: 'Enrol now' }).click();
    await page.locator('.course-text-body p').first().waitFor();
    assert.equal(await page.getByRole('button', { name: 'Enrol now' }).count(), 0);
    await done(session);

    const signIn = await fixtureWith({ viewer: false, signedIn: false });
    session = await open(signIn, textPath('unit-10', 501));
    ({ page } = session);
    await page.getByRole('heading', { level: 1, name: 'Before we meet' }).waitFor();
    const link = page.getByRole('link', { name: 'Sign in', exact: true }).last();
    assert.match(
        decodeURIComponent(await link.getAttribute('href')),
        new RegExp(textPath('unit-10', 501).replaceAll('/', '\\/')),
    );
    assert.equal(await page.locator('.course-text-body, [role="alert"]').count(), 0);
    await done(session);
});

test("the fallback line follows the read's fallback as given; the read asks with lang", async () => {
    // A course whose language is en-US: the app asks with lang=en-US and shows the line exactly
    // when the read says fallback (the rule lives on the server).
    for (const fallback of [false, true]) {
        const fixture = await fixtureWith({ sourceLanguage: 'en-US', fallback });
        const session = await open(fixture, unitPath('unit-10'));
        const { page } = session;
        await page
            .getByRole('region', { name: 'Readings', exact: true })
            .getByRole('link', { name: /Before we meet/ })
            .click();
        await page.locator('.course-text-body p').first().waitFor();
        assert.ok(fixture.pageRequests.length > 0);
        for (const search of fixture.pageRequests)
            assert.equal(new URLSearchParams(search).get('lang'), 'en-US', search);
        assert.equal(await page.locator('.course-text-fallback').count(), fallback ? 1 : 0);
        await done(session);
    }

    // Read in German, the text exists only in English: the line names both languages.
    const fixture = await fixtureWith({ language: 'de' });
    const session = await open(fixture, `${unitPath('unit-10')}?lang=de`);
    const { page } = session;
    await page
        .getByRole('region', { name: 'Readings', exact: true })
        .getByRole('link', { name: /Before we meet/ })
        .click();
    const line = page.locator('.course-text-fallback');
    await line.waitFor();
    assert.equal(
        await line.innerText(),
        'Not yet available in German. Showing the English original.',
    );
    assert.equal(await line.getAttribute('role'), 'status');
    assert.ok(
        fixture.pageRequests.every((search) => new URLSearchParams(search).get('lang') === 'de'),
    );
    assert.equal(await page.locator('.course-text-body').getAttribute('lang'), 'en');
    await done(session);
});

test('the working draft is asked for exactly when the course read previews it', async () => {
    const fixture = await fixtureWith();
    let session = await open(fixture, `${textPath('unit-20', 502)}?view=working_draft`);
    await session.page.locator('.course-text-body p').first().waitFor();
    assert.equal(new URLSearchParams(fixture.pageRequests.at(-1)).get('view'), 'working_draft');
    // Links inside the preview stay in the preview.
    assert.match(
        await session.page
            .getByRole('link', { name: 'Play the recording from 09:42' })
            .getAttribute('href'),
        /view=working_draft/,
    );
    await done(session);
    session = await open(fixture, textPath('unit-20', 502));
    await session.page.locator('.course-text-body p').first().waitFor();
    assert.equal(new URLSearchParams(fixture.pageRequests.at(-1)).get('view'), null);
    await done(session);
});

test('a working-draft preview reads the text in the language it names, even one the course does not offer yet', async () => {
    // The translation editor's Preview (P5) opens ?view=working_draft&lang=de on a course still
    // read in English: the text is asked for in German. A learner's ?lang=de on that course keeps
    // the course's language.
    const fixture = await fixtureWith();
    let session = await open(fixture, `${textPath('unit-20', 502)}?view=working_draft&lang=de`);
    await session.page.locator('.course-text-body p').first().waitFor();
    assert.equal(new URLSearchParams(fixture.pageRequests.at(-1)).get('lang'), 'de');
    await done(session);
    session = await open(fixture, `${textPath('unit-20', 502)}?lang=de`);
    await session.page.locator('.course-text-body p').first().waitFor();
    assert.equal(new URLSearchParams(fixture.pageRequests.at(-1)).get('lang'), 'en');
    await done(session);
});

test('a course without texts has no Readings and loads nothing for them', async () => {
    const fixture = await fixtureWith({ withTexts: false });
    const session = await open(fixture, unitPath('unit-10'));
    const { page } = session;
    await page.getByRole('region', { name: 'Recording', exact: true }).waitFor();
    await page.getByRole('region', { name: 'Resources', exact: true }).waitFor();
    await settle(page);
    assert.deepEqual(
        await page
            .locator('.course-session-content .course-session-section-heading')
            .allTextContents(),
        ['Recording', 'Resources', 'About this session'],
    );
    assert.equal(await page.getByRole('region', { name: 'Readings', exact: true }).count(), 0);
    assert.equal(await page.locator('.course-reading-row, .course-text-body').count(), 0);
    assert.deepEqual(fixture.pageRequests, []);
    await done(session);

    // The control: the same course with its texts shows a Readings row on the session page,
    // and reads the body only once the row opens the reader.
    const withTexts = await fixtureWith();
    const control = await open(withTexts, unitPath('unit-10'));
    const row = control.page
        .getByRole('region', { name: 'Readings', exact: true })
        .getByRole('link', { name: /Before we meet/ });
    await row.waitFor();
    assert.equal(await control.page.locator('.course-text-body').count(), 0);
    assert.deepEqual(withTexts.pageRequests, []);
    await row.click();
    await control.page.locator('.course-text-body p').first().waitFor();
    assert.ok(withTexts.pageRequests.length > 0);
    await done(control);
});

test("the course page's static imports leave the page vocabulary out", async () => {
    const manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    const courseView = collectStaticAssets(manifest, 'src/features/lms/pages/CourseView/index.tsx');
    const vocabulary = Object.entries(manifest)
        .filter(([source]) =>
            /shared\/security\/(sanitizePageHtml|pageVocabulary)\.ts$/.test(source),
        )
        .map(([, entry]) => entry.file);
    // Either module may be inlined into the texts chunks; neither may be statically loaded here.
    for (const file of vocabulary) assert.ok(!courseView.javascript.includes(file), file);
    const staticJs = await Promise.all(
        courseView.javascript.map((file) => readFile(path.join(dist, file), 'utf8')),
    );
    assert.ok(
        staticJs.every((source) => !source.includes('iarf-lms-material')),
        'the vocabulary is not in the course page’s static code',
    );
});

test("the reading column keeps its own spacing under the theme's margins, light and dark", async () => {
    const fixture = await fixtureWith();
    const colours = {};
    for (const colorScheme of ['light', 'dark']) {
        const session = await open(fixture, textPath('unit-10', 501), { colorScheme });
        const { page } = session;
        await page.addStyleTag({
            content: 'body p, body h2, body h3, body li { margin-bottom: 40px; margin-top: 0 }',
        });
        const body = page.locator('.course-text-body');
        await body.locator('p').first().waitFor();
        const measures = await body.evaluate((element) => {
            const paragraphs = [...element.querySelectorAll(':scope > p')];
            const style = getComputedStyle(paragraphs[1]);
            return {
                bottom: getComputedStyle(paragraphs[0]).marginBottom,
                gap:
                    paragraphs[1].getBoundingClientRect().top -
                    paragraphs[0].getBoundingClientRect().bottom,
                fontSize: style.fontSize,
                lineHeight: style.lineHeight,
                width: element.getBoundingClientRect().width,
                color: style.color,
                background: getComputedStyle(
                    document.querySelector('.iarf-course-view-shell') || document.body,
                ).backgroundColor,
            };
        });
        assert.equal(measures.bottom, '0px');
        assert.ok(Math.abs(measures.gap - 18 * 1.15) < 1, `gap ${measures.gap}`);
        assert.equal(measures.fontSize, '18px');
        assert.ok(Math.abs(parseFloat(measures.lineHeight) - 18 * 1.7) < 0.1, measures.lineHeight);
        assert.ok(measures.width <= 44 * 16 + 0.5, `column ${measures.width}px`);
        colours[colorScheme] = measures.color;
        // A quoted post inside a text reads in the column's colours, not the feed's fixed grey.
        await page.goto(`${fixture.origin}${textPath('unit-20', 502)}`);
        const quote = page.locator('.course-text-body .iarf-quote-content p').first();
        await quote.waitFor();
        colours[`${colorScheme} quote`] = await quote.evaluate(
            (element) => getComputedStyle(element).color,
        );
        await done(session);
    }
    assert.notEqual(colours.light, colours.dark);
    const luminance = (rgb) => {
        const [r, g, b] = rgb.match(/\d+(\.\d+)?/g).map(Number);
        return (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
    };
    assert.ok(luminance(colours.dark) > 0.6, `dark text ${colours.dark}`);
    assert.ok(luminance(colours.light) < 0.4, `light text ${colours.light}`);
    assert.ok(luminance(colours['dark quote']) > 0.45, `dark quote ${colours['dark quote']}`);
    assert.ok(luminance(colours['light quote']) < 0.55, `light quote ${colours['light quote']}`);
});

test("the reader's loading shimmer stops under reduced motion", async () => {
    const fixture = await fixtureWith({ pageDelayMs: 1500 });
    for (const reducedMotion of ['reduce', 'no-preference']) {
        const session = await open(fixture, textPath('unit-10', 501), { reducedMotion });
        const line = session.page.locator('.course-text-skeleton span').first();
        await line.waitFor();
        const animation = await line.evaluate((element) => getComputedStyle(element).animationName);
        if (reducedMotion === 'reduce') assert.equal(animation, 'none');
        else assert.notEqual(animation, 'none');
        await session.page.locator('.course-text-body p').first().waitFor();
        await done(session);
    }
});

test('touch targets on a phone are at least 44px, and the column is 17px with 20px gutters', async () => {
    const fixture = await fixtureWith();
    let session = await open(fixture, unitPath('unit-20'), {
        viewport: phone,
        hasTouch: true,
        isMobile: true,
    });
    let { page } = session;
    const sizes = async (selector) =>
        page.locator(selector).evaluateAll((elements) =>
            elements.map((element) => {
                const box = element.getBoundingClientRect();
                return { selector: element.className, height: box.height, width: box.width };
            }),
        );
    await page.locator('.course-reading-row').first().waitFor();
    for (const size of await sizes('.course-reading-row'))
        assert.ok(size.height >= 44, JSON.stringify(size));
    await done(session);

    session = await open(fixture, textPath('unit-20', 502), {
        viewport: phone,
        hasTouch: true,
        isMobile: true,
    });
    ({ page } = session);
    await page.locator('.course-text-body p').first().waitFor();
    const toggle = page.locator('.course-text-contents-toggle');
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
    // Without hover, "Copy a link" is always there, quietly, at a size a finger can use.
    assert.deepEqual(
        await page
            .locator('.course-text-anchor')
            .evaluateAll((buttons) => [
                ...new Set(buttons.map((button) => getComputedStyle(button).opacity)),
            ]),
        ['1'],
    );
    for (const selector of [
        '.course-text-contents-toggle',
        '.course-text-contents-list a',
        '.course-reader-back',
        '.course-reader-pager-link',
        '.course-text-anchor',
    ])
        for (const size of await sizes(selector))
            assert.ok(size.height >= 44 && size.width >= 44, `${selector} ${JSON.stringify(size)}`);
    const column = await page.locator('.course-text-body').evaluate((element) => {
        const box = element.getBoundingClientRect();
        return {
            left: box.left,
            right: innerWidth - box.right,
            fontSize: getComputedStyle(element.querySelector('p')).fontSize,
        };
    });
    assert.equal(column.fontSize, '17px');
    assert.ok(column.left >= 19.5 && column.right >= 19.5, JSON.stringify(column));
    await done(session);
});

test("under the browser's default autoplay policy a time lands at its place, playing or paused, without errors", async (t) => {
    // No autoplay switch here (the other tests allow autoplay). Playwright's own evaluate calls
    // count as a user gesture, so the page reports play() itself and nothing is evaluated before.
    const strict = await chromium.launch({ headless: true });
    try {
        const fixture = await fixtureWith();
        const run = async (address, follow) => {
            const context = await strict.newContext({
                viewport: desktop,
                serviceWorkers: 'block',
                locale: 'en-GB',
                timezoneId: 'UTC',
            });
            await context.addInitScript(() => {
                window.__iarfRejections = [];
                window.addEventListener('unhandledrejection', (event) =>
                    window.__iarfRejections.push(String(event.reason)),
                );
                const play = HTMLMediaElement.prototype.play;
                HTMLMediaElement.prototype.play = function reportedPlay() {
                    const result = play.call(this);
                    result?.then(
                        () => console.log('iarf-play played'),
                        (error) => console.log(`iarf-play refused ${error.name}`),
                    );
                    return result;
                };
            });
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', (error) => errors.push(String(error)));
            const played = () =>
                page.waitForEvent('console', {
                    predicate: (message) => message.text().startsWith('iarf-play'),
                    timeout: 15_000,
                });
            let outcome;
            if (follow) {
                await page.goto(`${fixture.origin}${address}`);
                outcome = await follow(page, played);
            } else {
                const settled = played();
                await page.goto(`${fixture.origin}${address}`);
                outcome = await settled;
            }
            const state = await media(page).evaluate((element) => ({
                time: element.currentTime,
                paused: element.paused,
            }));
            assert.ok(Math.abs(state.time - 300) < 1.5, `at ${state.time}s`);
            assert.deepEqual(await page.evaluate(() => window.__iarfRejections), []);
            assert.deepEqual(errors, []);
            await context.close();
            return `${outcome.text().replace('iarf-play ', '')}, ${state.paused ? 'paused' : 'playing'} at ${state.time.toFixed(1)}s`;
        };
        // Opened cold at ?t= (no gesture on the page), and handed off by a click on a text's time.
        const cold = await run(`${unitPath('unit-10')}?t=300`);
        const handoff = await run(textPath('unit-10', 501), async (page, played) => {
            const seek = page.getByRole('link', { name: 'Play the recording from 05:00' });
            await seek.waitFor();
            await seek.scrollIntoViewIfNeeded();
            const settled = played();
            await seek.click();
            await page.waitForURL(`**${unitPath('unit-10')}?t=300`);
            return settled;
        });
        t.diagnostic(`cold ?t=: ${cold}; handoff from a text: ${handoff}`);
    } finally {
        await strict.close();
    }
});

test('on a phone, a tap on a diagram opens it larger in the viewer, and a double tap zooms', async (t) => {
    const fixture = await fixtureWith();
    const session = await open(fixture, textPath('unit-20', 502), {
        viewport: phone,
        hasTouch: true,
        isMobile: true,
    });
    const { page } = session;
    const figure = page.locator('.course-text-body figure.iarf-mermaid');
    await figure.scrollIntoViewIfNeeded();
    const inline = figure.locator('.iarf-mermaid-rendered svg');
    await inline.waitFor();
    const inlineBox = await inline.boundingBox();
    await inline.tap();
    const dialog = page.getByRole('dialog');
    await dialog.waitFor();
    const image = dialog.locator('img').first();
    await image.waitFor();
    await page.waitForFunction(() => {
        const element = document.querySelector('[role="dialog"] img');
        return element instanceof HTMLImageElement && element.complete && element.naturalWidth > 0;
    });
    const box = await image.boundingBox();
    t.diagnostic(
        `diagram ${Math.round(inlineBox.width)}x${Math.round(inlineBox.height)}px in the text, ${Math.round(box.width)}x${Math.round(box.height)}px in the viewer`,
    );
    assert.ok(box.width > inlineBox.width, `viewer ${box.width}px, inline ${inlineBox.width}px`);
    await image.dblclick();
    await page.waitForFunction(() =>
        /scale\(3\)/.test(document.querySelector('[role="dialog"] img')?.style.transform || ''),
    );
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });
    await done(session);
});
