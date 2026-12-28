import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { earlyToday, startTextEditorFixture } from './helpers/text-editor-fixture.mjs';
import { atEnd, selectionTaken } from './helpers/text-editor-page.mjs';

// The text editor (lessons plan P4) in the release build: the device copy first, one guarded
// write at a time, a silent retry when only the course moved, a conflict that keeps both
// versions, a publication that holds saves back, the `/` menu, cleaning a paste from
// elsewhere, and the phone layout. The fixture is invented text and a scripted texts API.

const desktop = { width: 1440, height: 900 };
const phone = { width: 375, height: 812 };
const editorPath = '/network/courses/1/manage/texts/1/';
const unitPath = '/network/courses/1/content/unit-10/';
const textPath = '/network/courses/1/content/unit-10/text/1/';
const draftKey = 'iarf-lms-text-draft:1:1';

let browser;
const fixtures = [];
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    for (const fixture of fixtures) {
        await fixture.close();
        assert.deepEqual(fixture.violations, []);
    }
});

const fixtureWith = async (options) => {
    const fixture = await startTextEditorFixture(options);
    fixtures.push(fixture);
    return fixture;
};

async function open(fixture, { viewport = desktop, address = editorPath, ...contextOptions } = {}) {
    const context = await browser.newContext({
        viewport,
        locale: 'en-GB',
        timezoneId: 'UTC',
        serviceWorkers: 'block',
        ...contextOptions,
    });
    const errors = [];
    // Popups (Preview) are pages too: nothing they throw may pass unnoticed either.
    context.on('page', (page) => page.on('pageerror', (error) => errors.push(String(error))));
    const page = await context.newPage();
    await page.goto(`${fixture.origin}${address}`);
    return { context, page, errors };
}

async function done({ context, errors }) {
    assert.deepEqual(errors, []);
    await context.close();
}

const editor = (page) => page.locator('.iarf-text-editor-body');
const statusLine = (page) => page.locator('.iarf-text-editor header [role="status"]');
const statusText = async (page) => (await statusLine(page).innerText()).trim();

const waitStatus = (page, text) =>
    page.waitForFunction(
        (expected) =>
            document
                .querySelector('.iarf-text-editor header [role="status"]')
                ?.textContent?.trim() === expected,
        text,
    );
const waitSaved = (page) =>
    page.waitForFunction(() =>
        /^Saved \d{1,2}:\d{2}$/.test(
            document
                .querySelector('.iarf-text-editor header [role="status"]')
                ?.textContent?.trim() ?? '',
        ),
    );

const drafts = (page) => page.evaluate((key) => window.localStorage.getItem(key), draftKey);

/** Types a paragraph of its own at the end of the text. */
async function write(page, text) {
    await atEnd(page);
    await page.keyboard.press('Enter');
    await page.keyboard.type(text);
    await waitStatus(page, 'Kept on this device');
}

test('a text opened and left alone is never sent back', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();
    assert.match(await statusText(page), /^Saved \d{1,2}:\d{2}$/);
    assert.ok(
        fixture.pageReads.some(
            (read) => new URLSearchParams(read.search).get('view') === 'working_draft',
        ),
        'the editor reads the working draft',
    );

    await page.keyboard.press('ControlOrMeta+s');
    await page.waitForTimeout(600);
    assert.deepEqual(
        fixture.requests.filter((entry) => entry.startsWith('PUT ')),
        [],
        'nothing is written when nothing changed',
    );
    assert.equal(fixture.puts.length, 0);
    assert.match(await statusText(page), /^Saved \d{1,2}:\d{2}$/);
    await done(session);
});

test('typing is kept on this device first; a kept copy is offered on return, and can be discarded', async () => {
    // The server refuses writes, as it does when the connection is down: the copy that stays
    // behind is the one the notice speaks of. (A reload also tries the "left the tab" save.)
    const fixture = await fixtureWith({ refuseWrites: true });
    const initial = fixture.readDraft();
    const session = await open(fixture);
    const { page } = session;
    await write(page, 'A note kept on this device.');
    assert.equal(fixture.puts.length, 0, 'typing writes nothing to the server');

    const kept = JSON.parse(await drafts(page));
    assert.equal(kept.baseHash, initial.body_hash);
    assert.equal(kept.courseId, 1);
    assert.equal(kept.pageId, 1);
    assert.match(kept.body, /A note kept on this device\./);
    assert.ok(Number.isFinite(kept.keptAt));

    // Back for the next visit: the copy is offered as this device's, not the server's.
    await page.reload();
    await page
        .getByText(/^This device kept changes from \d{1,2}:\d{2} that were not saved\.$/)
        .waitFor();
    assert.equal(fixture.readDraft().body, initial.body, 'the server never took the note');
    await page.getByRole('button', { name: 'Restore them' }).click();
    await page.waitForFunction(() =>
        document
            .querySelector('.iarf-text-editor-body')
            ?.textContent?.includes('A note kept on this device.'),
    );
    await waitStatus(page, 'Kept on this device');

    // A second visit may throw the kept copy away instead.
    await page.reload();
    await page.getByRole('button', { name: 'Discard' }).waitFor();
    await page.getByRole('button', { name: 'Discard' }).click();
    await page.getByRole('button', { name: 'Discard' }).waitFor({ state: 'detached' });
    assert.equal(await drafts(page), null);
    assert.equal(
        await page.evaluate(() =>
            document
                .querySelector('.iarf-text-editor-body')
                ?.textContent?.includes('A note kept on this device.'),
        ),
        false,
        'the server text is back',
    );
    assert.equal(fixture.readDraft().body, initial.body);
    await done(session);
});

test('Ctrl/Cmd+S saves once, against the read it opened', async () => {
    const fixture = await fixtureWith({
        checks: [
            { code: 'heading_level_skipped', message: 'A heading skips a level.', anchor: '' },
        ],
    });
    const initial = fixture.readDraft();
    const revision = fixture.readCourse().content_revision;
    const session = await open(fixture);
    const { page } = session;
    await write(page, 'Saved from the shortcut.');

    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    assert.equal(fixture.puts.length, 1);
    assert.equal(fixture.puts[0].expected_body_hash, initial.body_hash);
    assert.equal(fixture.puts[0].expected_revision, revision);
    assert.match(fixture.puts[0].body, /Saved from the shortcut\./);
    assert.equal(fixture.puts[0].supersede_candidate, undefined);
    // The title did not change, so it is not sent: a rename made elsewhere is not undone.
    assert.equal('title' in fixture.puts[0], false);
    assert.equal(await drafts(page), null, 'the device copy goes once the server has it');

    const checksTab = page.getByRole('tab', { name: 'Checks (1)' });
    await checksTab.waitFor();
    await checksTab.click();
    await page.getByText('A heading skips a level.').waitFor();
    await done(session);
});

test('a stale course revision is repaired silently when the text itself did not move', async () => {
    const fixture = await fixtureWith();
    const initial = fixture.readDraft();
    const revision = fixture.readCourse().content_revision;
    fixture.queuePut({
        status: 409,
        body: {
            code: 'course_revision_conflict',
            message: 'The course moved on.',
            data: { status: 409, content_revision: revision + 1 },
        },
    });
    const session = await open(fixture);
    const { page } = session;
    await write(page, 'Written while the course moved.');

    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    assert.equal(fixture.puts.length, 2, 'one retry, no more');
    assert.equal(fixture.puts[0].expected_revision, revision);
    assert.equal(fixture.puts[1].expected_revision, revision + 1);
    assert.equal(fixture.puts[0].expected_body_hash, initial.body_hash);
    assert.equal(fixture.puts[1].expected_body_hash, initial.body_hash);
    // The saver looked again between the two writes and found the text where it left it.
    assert.equal(fixture.pageReads.length, 2);
    assert.equal(fixture.pageReads[1].body_hash, initial.body_hash);
    assert.equal(await page.getByRole('alertdialog').count(), 0);
    assert.equal(await page.getByRole('dialog').count(), 0);
    await done(session);
});

test('a text saved elsewhere is a conflict: theirs is loaded, mine is kept to copy from', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await write(page, 'Mine, written before the other save.');

    fixture.setDraft({
        title: 'Their title',
        body: '<p>Their paragraph, saved elsewhere.</p>',
        body_hash: 'c'.repeat(64),
    });
    fixture.queuePut({
        status: 409,
        body: {
            code: 'page_changed',
            message: 'This text changed elsewhere.',
            data: { status: 409 },
        },
    });
    await page.keyboard.press('ControlOrMeta+s');
    const dialog = page.getByRole('dialog', { name: 'This text was changed elsewhere' });
    await dialog.waitFor();
    assert.equal(fixture.puts.length, 1);

    // The background timer may look, but it must not write over a conflict.
    await page.waitForTimeout(6000);
    assert.equal(fixture.puts.length, 1, 'the background timer left the conflict alone');

    await dialog.getByRole('button', { name: 'Load theirs, keep mine to copy from' }).click();
    await dialog.waitFor({ state: 'detached' });
    await page.waitForFunction(() =>
        document
            .querySelector('.iarf-text-editor-body')
            ?.textContent?.includes('Their paragraph, saved elsewhere.'),
    );
    const aside = page.locator('aside[aria-label="Outline and checks"]');
    await aside.getByRole('button', { name: 'Copy all' }).waitFor();
    const asideText = await aside.innerText();
    assert.match(asideText, /Your version, not saved\./);
    assert.match(asideText, /Mine, written before the other save\./);
    assert.equal(await page.inputValue('.iarf-text-editor header input'), 'Their title');
    await page.waitForTimeout(1200);
    assert.equal(fixture.puts.length, 1);

    // "Your version" is kept on the device until it is closed: a reload does not lose it.
    await page.reload();
    await page.locator('.iarf-text-editor-body').waitFor();
    await aside.getByRole('button', { name: 'Copy all' }).waitFor();
    assert.match(await aside.innerText(), /Mine, written before the other save\./);
    await aside.getByRole('button', { name: 'Close your version' }).click();
    await aside.getByRole('button', { name: 'Copy all' }).waitFor({ state: 'detached' });
    await page.reload();
    await page.locator('.iarf-text-editor-body').waitFor();
    await page.waitForTimeout(500);
    assert.equal(await aside.getByRole('button', { name: 'Copy all' }).count(), 0);
    assert.equal(fixture.puts.length, 1);
    await done(session);
});

test('a publication in progress holds the save: left, previewed, then saved through on request', async () => {
    const fixture = await fixtureWith();
    const waiting = {
        status: 409,
        body: {
            code: 'publication_candidate_active',
            message: 'A publication is running.',
            data: { status: 409, since: earlyToday(6) },
        },
    };
    const notice = (page) =>
        page.getByText(
            /A publication has been running since \d{1,2}:\d{2}\. Your changes are kept on this device\./,
        );

    // The first visit: the notice stays while typing, and leaving writes nothing through it.
    fixture.queuePut(waiting);
    fixture.queuePut(waiting);
    let session = await open(fixture);
    let { page } = session;
    await write(page, 'First line before the save.');
    await page.keyboard.press('ControlOrMeta+s');
    await notice(page).waitFor();
    await waitStatus(page, 'Waiting for the publication to finish');
    assert.equal(fixture.puts.length, 1);

    await atEnd(page);
    await page.keyboard.type(' More words while it runs.');
    assert.ok(await notice(page).isVisible(), 'the notice stays while typing');
    await waitStatus(page, 'Waiting for the publication to finish');

    await page.getByRole('link', { name: 'Session 1' }).click();
    await page.waitForURL((url) => url.pathname === unitPath);
    // The session's own page, not an error state, and the toast about the saved copy.
    await page.getByRole('heading', { name: 'Encounters', exact: true }).first().waitFor();
    await page
        .getByText(
            'A publication is running: your changes are kept on this device and saved when you come back.',
            { exact: true },
        )
        .waitFor();
    assert.equal(fixture.puts.length, 2);
    assert.ok(
        fixture.puts.every((put) => put.supersede_candidate === undefined),
        'leaving never cancels a publication',
    );
    await done(session);

    // The second visit: a preview of the last saved draft, then a save through the publication.
    fixture.queuePut(waiting);
    fixture.queuePut(waiting);
    session = await open(fixture);
    ({ page } = session);
    await write(page, 'Second visit, first line.');
    await page.keyboard.press('ControlOrMeta+s');
    await notice(page).waitFor();
    assert.equal(fixture.puts.length, 3);

    const opened = page.waitForEvent('popup');
    await page.getByRole('button', { name: 'Preview' }).click();
    const popup = await opened;
    await popup.waitForURL(
        (url) => url.pathname === textPath && url.search === '?view=working_draft',
    );
    await popup
        .getByRole('heading', {
            level: 1,
            name: 'The reader: Muhammad, Ali and Hajji Bektash Veli',
        })
        .waitFor();
    await page
        .getByText('The preview shows the last saved draft. Your newest changes are not in it.')
        .first()
        .waitFor();
    assert.equal(fixture.puts.length, 4, 'the preview saved what it could, once');
    assert.equal(fixture.puts[3].supersede_candidate, undefined);
    await popup.close();

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    const confirm = page.getByRole('alertdialog', {
        name: 'Save now and stop the publication?',
    });
    await confirm.waitFor();
    assert.match(
        await confirm.innerText(),
        /A publication of this course has been running since \d{1,2}:\d{2}\./,
    );
    await confirm.getByRole('button', { name: 'Save and cancel the publication' }).click();
    await waitSaved(page);
    assert.equal(fixture.puts.length, 5);
    assert.equal(fixture.puts[4].supersede_candidate, true);
    await page.waitForTimeout(1200);
    assert.equal(fixture.puts.length, 5, 'exactly one write cancels the publication');
    await done(session);
});

test('the browser\u2019s Back or Forward with unsaved typing saves first, like the Back link', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();
    // A same-document entry to return to: the session page, then back to the editor.
    await page.getByRole('link', { name: 'Session 1' }).click();
    await page.waitForURL((url) => url.pathname === unitPath);
    await page.goBack();
    await page.waitForURL((url) => url.pathname === editorPath);
    await editor(page).waitFor();
    assert.equal(fixture.puts.length, 0);

    await write(page, 'Typed just before Forward.');
    await page.goForward({ waitUntil: 'commit', timeout: 1500 }).catch(() => undefined);
    await page.waitForURL((url) => url.pathname === unitPath);
    assert.equal(fixture.puts.length, 1, 'saved once on the way out');
    assert.match(fixture.puts[0].body, /Typed just before Forward\./);
    assert.equal(await drafts(page), null, 'the device copy goes once the server has it');
    await done(session);
});

test('the / menu inserts a recording time into the saved body', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await atEnd(page);
    await page.keyboard.press('Enter');
    await page.keyboard.type('/rec');
    await page.getByRole('option', { name: 'Recording time' }).waitFor();
    await page.keyboard.press('Enter');

    const dialog = page.getByRole('dialog', { name: 'Link to a recording time' });
    await dialog.waitFor();
    await dialog.getByLabel('Time in the recording').fill('9:42');
    await dialog.getByRole('button', { name: 'Insert' }).click();
    await page.waitForFunction(() =>
        [...document.querySelectorAll('.iarf-text-editor-body a.iarf-lms-seek')].some(
            (link) => link.getAttribute('data-iarf-seek') === '582' && link.textContent === '9:42',
        ),
    );

    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    assert.equal(fixture.puts.length, 1);
    assert.match(
        fixture.puts[0].body,
        /<a class="iarf-lms-seek" data-iarf-seek="582" href="#recording">9:42<\/a>/,
    );
    await done(session);
});

/** Wait until the system clipboard's text is exactly this: copying is asynchronous. */
async function clipboardHolds(page, expected, timeout = 10000) {
    const until = Date.now() + timeout;
    let last = null;
    while (Date.now() < until) {
        last = await page.evaluate(() => navigator.clipboard.readText().catch(() => null));
        if (last === expected) return;
        await page.waitForTimeout(50);
    }
    throw new Error(`the clipboard holds ${JSON.stringify(last)}, not ${JSON.stringify(expected)}`);
}

test('a paste from elsewhere is cleaned; a paste copied inside the editor keeps its marks', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, {
        permissions: ['clipboard-read', 'clipboard-write'],
    });
    const { page } = session;
    const googleDocs =
        '<b style="font-weight:normal;" id="docs-internal-guid-3f1c2a">' +
        '<h1>Deep dive</h1>' +
        '<p><span style="font-weight:700">Lead in:</span> read ' +
        '<a href="https://www.google.com/url?q=https://example.org/target&amp;sa=D">the target</a>.</p>' +
        '</b>';

    await atEnd(page);
    await page.keyboard.press('Enter');
    await selectionTaken(page);
    // Google Docs hands the browser HTML with its own wrapper, h1 and inline bold.
    await page.evaluate(
        async ({ html, text }) => {
            await navigator.clipboard.write([
                new ClipboardItem({
                    'text/html': new Blob([html], { type: 'text/html' }),
                    'text/plain': new Blob([text], { type: 'text/plain' }),
                }),
            ]);
        },
        { html: googleDocs, text: 'Deep dive\nLead in: read the target.' },
    );
    await page.keyboard.press('Control+v');
    await waitStatus(page, 'Kept on this device');
    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    const cleaned = fixture.puts[0].body;
    assert.match(cleaned, /<h2>Deep dive<\/h2>/);
    assert.match(cleaned, /<strong>Lead in:<\/strong>/);
    assert.match(cleaned, /href="https:\/\/example\.org\/target"/);
    assert.doesNotMatch(cleaned, /google\.com\/url/);

    // A recording time inserted here, copied here, and pasted here stays a recording time.
    await atEnd(page);
    await page.keyboard.press('Enter');
    await page.keyboard.type('/rec');
    await page.getByRole('option', { name: 'Recording time' }).waitFor();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Link to a recording time' });
    await dialog.getByLabel('Time in the recording').fill('9:42');
    await dialog.getByRole('button', { name: 'Insert' }).click();
    await dialog.waitFor({ state: 'detached' });
    await page.waitForFunction(() =>
        [...document.querySelectorAll('.iarf-text-editor-body a.iarf-lms-seek')].some(
            (link) => link.getAttribute('data-iarf-seek') === '582' && link.textContent === '9:42',
        ),
    );

    await page.keyboard.press('Shift+Home');
    assert.equal(
        await page.evaluate(() => window.getSelection()?.toString()),
        '9:42',
        'the recording time is selected',
    );
    // ProseMirror copies its own selection: a copy before it has taken in Shift+Home's falls
    // to the browser's plain copy, without the mark (a timeout in a gate, 10 December).
    await selectionTaken(page);
    await page.keyboard.press('Control+c');
    // The copy reaches the clipboard asynchronously.
    await clipboardHolds(page, '9:42');
    await page.keyboard.press('Control+End');
    await selectionTaken(page);
    await page.keyboard.press('Enter');
    await page.keyboard.press('Control+v');
    await page.waitForFunction(
        () =>
            [...document.querySelectorAll('.iarf-text-editor-body a.iarf-lms-seek')].filter(
                (link) => link.textContent === '9:42',
            ).length === 2,
    );
    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    assert.equal(fixture.puts.length, 2);
    assert.deepEqual(
        fixture.puts[1].body.match(/data-iarf-seek="582"/g),
        ['data-iarf-seek="582"', 'data-iarf-seek="582"', 'data-iarf-seek="582"'],
        'the copied recording time kept its mark',
    );
    await done(session);
});

test('a phone keeps the page in its width: the toolbar scrolls, the outline is a sheet', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, { viewport: phone });
    const { page } = session;
    await editor(page).waitFor();
    assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
        true,
    );

    const toolbar = page.getByRole('toolbar', { name: 'Formatting' });
    const scroll = await toolbar.evaluate((element) => ({
        scrollWidth: element.scrollWidth,
        clientWidth: element.clientWidth,
    }));
    assert.ok(scroll.scrollWidth > scroll.clientWidth, JSON.stringify(scroll));

    await page.getByRole('button', { name: 'Outline' }).click();
    const sheet = page.getByRole('dialog', { name: 'Outline and checks' });
    await sheet.waitFor();
    assert.ok(await sheet.getByText('Café conversations').isVisible());
    assert.equal(fixture.puts.length, 0, 'looking at a phone saves nothing');
    await done(session);
});

test('clicking into a text that ends in a list saves nothing', async () => {
    const fixture = await fixtureWith({ body: '<p>Intro</p><ul><li><p>One</p></li></ul>' });
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();
    assert.match(await statusText(page), /^Saved \d{1,2}:\d{2}$/);

    // Moving the caret to the end of a list-ending text makes the editor add an empty
    // paragraph below the list; that paragraph is not text, so nothing is written.
    await editor(page).click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.waitForTimeout(600);
    assert.equal(fixture.puts.length, 0, 'a click into a list-ending text writes nothing');
    assert.match(await statusText(page), /^Saved \d{1,2}:\d{2}$/);
    await done(session);
});
