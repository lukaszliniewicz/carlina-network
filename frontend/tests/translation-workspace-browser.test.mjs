import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import {
    removeWorkspaceBundle,
    startTranslationWorkspaceFixture,
} from './helpers/translation-workspace-fixture.mjs';

// The translation workspace in Chromium: the real component and its real editors over a
// scripted API with the server's revision and source-hash rules.

let browser;
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await removeWorkspaceBundle();
});

async function open(t, options = {}) {
    const fixture = await startTranslationWorkspaceFixture(options);
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    t.after(async () => {
        await context.close();
        await fixture.close();
        assert.deepEqual(errors, []);
    });
    await page.goto(`${fixture.origin}/network/courses/1/manage/translations/`);
    return { page, server: fixture.server };
}

const passage = (page, n) =>
    page.getByRole('textbox', { name: new RegExp(`^Translated description, .*, segment ${n}$`) });
const titleInput = (page) => page.getByLabel('Translated title');
const saved = (page) =>
    page.getByText('Draft saved automatically').first().waitFor({ timeout: 8000 });

async function until(check, message, timeout = 8000) {
    const deadline = Date.now() + timeout;
    while (!check()) {
        if (Date.now() > deadline) assert.fail(message);
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
}

/** What the passage editors show, block for block. */
const shown = (page) =>
    page.getByRole('textbox', { name: /^Translated description/ }).evaluateAll((editors) =>
        editors.map((editor) =>
            Array.from(editor.children)
                .map((child) => `${child.tagName.toLowerCase()}:${child.textContent}`)
                .join('|'),
        ),
    );
const stored = (server) => server.rows.de['course:1'].description;
const writes = (server, kind = 'target') => server.writes.filter((write) => write.kind === kind);

/** Puts the caret behind the last word and waits for the editor to take it in. */
async function caretAtEnd(locator) {
    await locator.locator(':scope > *').last().click();
    await locator.page().keyboard.press('Control+End');
    // ProseMirror reads a caret moved by the browser a moment later.
    await locator.page().waitForTimeout(100);
}

const seed = (description, extra = {}) => ({
    de: { 'course:1': { title: 'Wege', description, ...extra } },
});

test('Enter, typing and a pasted pair of paragraphs are saved once each', async (t) => {
    const { page, server } = await open(t, {
        translations: seed('<p>Erster.</p>\n<p>Zweiter.</p>'),
    });
    await caretAtEnd(passage(page, 1));
    await page.keyboard.press('Enter');
    await page.keyboard.type('abc');
    await caretAtEnd(passage(page, 2));
    await passage(page, 2).evaluate((editor) => {
        const data = new DataTransfer();
        data.setData('text/html', '<p>Eingefügt eins.</p><p>Eingefügt zwei.</p>');
        editor.dispatchEvent(
            new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }),
        );
    });
    await until(() => stored(server).includes('Eingefügt zwei'), 'the paste is saved');
    await saved(page);
    assert.equal(
        stored(server),
        '<p>Erster.</p><p>abc</p>\n<p>Zweiter.Eingefügt eins.</p><p>Eingefügt zwei.</p>',
    );
    assert.deepEqual(await shown(page), [
        'p:Erster.|p:abc',
        'p:Zweiter.Eingefügt eins.|p:Eingefügt zwei.',
    ]);
});

test('clicking into a heading or a list changes nothing, and typing adds nothing', async (t) => {
    const { page, server } = await open(t, {
        translations: seed('<h2>Titel</h2>\n<ul><li><p>Punkt</p></li></ul>', {
            status: 'approved',
        }),
    });
    await caretAtEnd(passage(page, 1));
    await caretAtEnd(passage(page, 2));
    await page.waitForTimeout(1800);
    assert.deepEqual(writes(server), [], 'looking at a passage is not an edit');
    await passage(page, 1).locator('h2').click();
    await page.keyboard.press('End');
    await page.keyboard.type(' neu');
    await until(() => stored(server).includes('Titel neu'), 'the heading is saved');
    await saved(page);
    assert.equal(stored(server), '<h2>Titel neu</h2>\n<ul><li><p>Punkt</p></li></ul>');
    assert.deepEqual(await shown(page), ['h2:Titel neu', 'ul:Punkt']);
});

const outline = (page, name) => page.getByRole('button', { name }).first();

test('undo belongs to the item on screen', async (t) => {
    const { page, server } = await open(t, {
        translations: {
            de: {
                'course:1': { title: 'Wege', description: '<p>Kursbeschreibung.</p>' },
                'syllabus:10': { title: 'Erste', description: '<p>Sitzung.</p>' },
            },
        },
    });
    await caretAtEnd(passage(page, 1));
    await outline(page, /First session/).click();
    await page.getByRole('textbox', { name: /^Translated description, Session/ }).waitFor();
    await caretAtEnd(passage(page, 1));
    await page.keyboard.press('Control+z');
    await page.waitForTimeout(1800);
    assert.deepEqual(await shown(page), ['p:Sitzung.']);
    assert.deepEqual(writes(server), []);
    assert.equal(server.rows.de['syllabus:10'].description, '<p>Sitzung.</p>');
});

const holdWrites = (server) => {
    let release;
    server.hold = new Promise((resolve) => {
        release = resolve;
    });
    return () => {
        server.hold = null;
        release();
    };
};

test('autosave leaves the fields alone while somebody is typing in them', async (t) => {
    const { page, server } = await open(t, { translations: seed('<p>Erster.</p>') });
    await passage(page, 1).waitFor();
    await titleInput(page).click();
    await page.keyboard.press('End');
    await titleInput(page).evaluate((input) => {
        window.keptTitle = input;
    });
    await page.keyboard.type(' und ');
    await until(() => writes(server).length === 1, 'the first save');
    await saved(page);
    await page.waitForTimeout(400);
    await page.keyboard.type('Ziele');
    await until(() => server.rows.de['course:1'].title === 'Wege und Ziele', 'the second save');
    assert.equal(await titleInput(page).inputValue(), 'Wege und Ziele');
    assert.ok(
        await titleInput(page).evaluate(
            (input) => input === window.keptTitle && document.activeElement === input,
        ),
        'the field was not replaced and kept the cursor',
    );

    await caretAtEnd(passage(page, 1));
    await passage(page, 1).evaluate((editor) => {
        window.keptEditor = editor;
    });
    const release = holdWrites(server);
    await page.keyboard.type(' Eins');
    await until(() => writes(server).length === 3, 'a save on its way');
    await page.keyboard.type(' und zwei');
    release();
    await until(
        () => stored(server) === '<p>Erster. Eins und zwei</p>',
        'what was typed meanwhile is saved next',
    );
    await saved(page);
    await page.keyboard.type('!');
    await until(() => stored(server).endsWith('zwei!</p>'), 'the cursor stayed');
    assert.ok(
        await passage(page, 1).evaluate(
            (editor) => editor === window.keptEditor && editor.contains(document.activeElement),
        ),
    );
});

const twoPassages = () =>
    seed('<p>Erster.</p>\n<p>Zweiter.</p>', { title: 'Wege', status: 'draft' });
const conflictNotice = (page) => page.getByRole('alert', { name: 'German' });
const pause = (page) => page.waitForTimeout(1800);

test('somebody else saving another item, language or passage blocks nothing', async (t) => {
    const { page, server } = await open(t, { translations: twoPassages() });
    await caretAtEnd(passage(page, 2));
    server.saveElsewhere('fr', 'course:1', { title: 'Chemins' });
    server.saveElsewhere('de', 'syllabus:10', { title: 'Erste Sitzung' });
    server.saveElsewhere('de', 'course:1', { description: '<p>Erster, neu.</p>\n<p>Zweiter.</p>' });
    await page.keyboard.type(' Mehr.');
    await until(
        () => stored(server) === '<p>Erster, neu.</p>\n<p>Zweiter. Mehr.</p>',
        'both passages survive',
    );
    await saved(page);
    assert.deepEqual(await shown(page), ['p:Erster, neu.', 'p:Zweiter. Mehr.']);
    assert.equal(server.rows.fr['course:1'].title, 'Chemins');
    assert.equal(await conflictNotice(page).count(), 0);
});

for (const [choice, expected] of [
    ['Keep my version', '<p>Erster. Meins</p>\n<p>Zweiter.</p>\n<p>Dritter von ihr.</p>'],
    ['Use their version', '<p>Erster, von ihr.</p>\n<p>Zweiter.</p>\n<p>Dritter von ihr.</p>'],
]) {
    test(`the same passage saved by two people: ${choice}`, async (t) => {
        const { page, server } = await open(t, { translations: twoPassages() });
        await caretAtEnd(passage(page, 1));
        const theirs = '<p>Erster, von ihr.</p>\n<p>Zweiter.</p>\n<p>Dritter von ihr.</p>';
        server.saveElsewhere('de', 'course:1', { description: theirs });
        await page.keyboard.type(' Meins');
        // A reload behind the screen must not let the next save overwrite theirs.
        await page.evaluate(() => window.fixtureQueries.invalidateQueries());
        const notice = conflictNotice(page);
        await notice.waitFor();
        await pause(page);
        assert.equal(stored(server), theirs, 'nothing is overwritten without a choice');
        assert.match(
            await notice.getByRole('region', { name: 'Your version' }).innerText(),
            /Meins/,
        );
        assert.match(
            await notice.getByRole('region', { name: 'Their version' }).innerText(),
            /von ihr/,
        );
        assert.equal((await shown(page))[0], 'p:Erster. Meins', 'what was typed stays');

        await notice.getByRole('button', { name: choice }).click();
        await until(() => stored(server) === expected, 'the chosen version is stored');
        await saved(page);
        assert.equal(await notice.count(), 0);
        assert.deepEqual(
            await shown(page),
            expected.split('\n').map((block) => `p:${block.slice(3, -4)}`),
        );
    });
}

test('a manager editing the source meets the same rules', async (t) => {
    const { page, server } = await open(t);
    const source = page.getByLabel('Source title');
    await source.waitFor();
    server.saveElsewhere('fr', 'course:1', { title: 'Chemins' });
    await source.fill('Paths, revised');
    await until(() => server.source['course:1'].title === 'Paths, revised', 'saved');
    await saved(page);
    assert.equal(writes(server, 'source').length, 1);
});

const heading = (id, title) => ({
    id,
    source: { title: `Module ${id}`, description: '' },
    title,
    description: '',
    status: 'draft',
    updated_at: null,
});

async function openHeadings(page) {
    await outline(page, /Section headings/).click();
    await page.getByRole('heading', { name: 'Section headings', level: 2 }).waitFor();
}
const headingField = (page, id) => page.locator(`#section-heading-${id}-title`);
const saveHeadings = (page) => page.getByRole('button', { name: 'Save', exact: true });

test('a heading somebody else saved meanwhile is shown, not overwritten', async (t) => {
    const { page, server } = await open(t, { headings: [heading(3, 'Alt')] });
    await openHeadings(page);
    await headingField(page, 3).fill('Meins');
    server.headings[0].title = 'Ihres';
    server.revision += 1;
    // Any other read of the course moves the revision this screen knows of.
    await page.evaluate(() =>
        window.fixtureQueries.invalidateQueries({ queryKey: ['lms-course'] }),
    );
    await page.waitForTimeout(500);
    await saveHeadings(page).click();
    await page.getByRole('alert').filter({ hasText: 'Ihres' }).waitFor();
    assert.deepEqual(writes(server, 'headings'), []);
    assert.equal(await headingField(page, 3).inputValue(), 'Meins');
    await saveHeadings(page).click();
    await until(() => server.headings[0].title === 'Meins', 'saved over it on the second word');
});

const management = (page) => page.getByRole('button', { name: 'Back to course management' });
const leaveQuestion = (page) => page.getByRole('alertdialog', { name: /Leave without saving/ });
const exits = (page) => page.evaluate(() => window.fixtureExits);
const wouldAskBeforeClosing = (page) =>
    page.evaluate(() => {
        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);
        return event.defaultPrevented;
    });

test('leaving saves what can be saved and asks only about what cannot', async (t) => {
    const { page, server } = await open(t, { translations: twoPassages() });
    await caretAtEnd(passage(page, 1));
    assert.equal(await wouldAskBeforeClosing(page), false);
    await page.keyboard.type(' Neu.');
    assert.equal(await wouldAskBeforeClosing(page), true, 'typed and not yet saved');
    await management(page).click();
    await page.waitForFunction(() => window.fixtureExits === 1);
    assert.match(stored(server), /Neu\./);
    assert.equal(await leaveQuestion(page).count(), 0);
    assert.equal(await wouldAskBeforeClosing(page), false);

    server.saveElsewhere('de', 'course:1', { description: '<p>Ihre.</p>' });
    await caretAtEnd(passage(page, 1));
    await page.keyboard.type(' Meins');
    await conflictNotice(page).waitFor();
    await management(page).click();
    await leaveQuestion(page).waitFor();
    await leaveQuestion(page).getByRole('button', { name: 'Cancel' }).click();
    await page.waitForFunction(() => document.activeElement?.getAttribute('role') === 'alert');
    assert.equal(await exits(page), 1);
    assert.equal(await wouldAskBeforeClosing(page), true);
});

test('unsaved section headings are asked about on the way out', async (t) => {
    const { page } = await open(t, { headings: [heading(3, 'Alt')] });
    await openHeadings(page);
    await headingField(page, 3).fill('Neu');
    assert.equal(await wouldAskBeforeClosing(page), true);
    await management(page).click();
    await leaveQuestion(page).waitFor();
    assert.equal(await exits(page), 0);
});

test('approval covers the wording on screen, and is refused once it has changed', async (t) => {
    const { page, server } = await open(t, {
        translations: seed('<p>Erster.</p>', { status: 'in_review' }),
    });
    await passage(page, 1).waitFor();
    server.saveElsewhere('de', 'course:1', { description: '<p>Ungesehen.</p>' });
    // Another read gives this screen the newer course revision, as publication polling would.
    await page.evaluate(() =>
        window.fixtureQueries.invalidateQueries({ queryKey: ['lms-course-languages'] }),
    );
    await page.waitForTimeout(500);
    const approve = page.getByRole('button', { name: 'Approve', exact: true });
    await approve.click();
    await page.getByText('The translation changed while you were reading it.').first().waitFor();
    assert.deepEqual(writes(server, 'status'), []);
    assert.equal((await shown(page))[0], 'p:Ungesehen.');
    await approve.click();
    await until(() => server.rows.de['course:1'].status === 'approved', 'approved once read');
});

test('a text is not marked ready with wording that was never shown', async (t) => {
    const { page, server } = await open(t, {
        texts: [{ id: 1, title: 'Reise', body: '<p>Alt.</p>', status: 'in_review' }],
    });
    await outline(page, /Text 1/).click();
    const ready = page.getByRole('button', { name: 'Mark ready' });
    await ready.waitFor();
    server.texts[1].body = '<p>Ungesehen.</p>';
    server.revision += 1;
    await ready.click();
    await page.getByText('The translation changed while you were reading it.').first().waitFor();
    assert.equal(server.texts[1].status, 'in_review');
    await page.getByText('Ungesehen.').waitFor();
    await ready.click();
    await until(() => server.texts[1].status === 'ready', 'marked ready once read');
});

test('somebody invited for one session sees that session only', async (t) => {
    const { page, server } = await open(t, {
        canManage: false,
        readable: ['syllabus:20'],
        sessions: [
            { id: 10, title: 'First session', description: '<p>One.</p>' },
            { id: 20, title: 'Second session', description: '<p>Two.</p>' },
        ],
        capabilities: {
            translation_access: {
                de: { read: true, can_translate: true, editable: ['syllabus:20'] },
            },
        },
    });
    await page.getByLabel('Translated title').waitFor();
    assert.equal(await page.getByLabel('Source title').inputValue(), 'Second session');
    assert.equal(await outline(page, /Second session/).count(), 1);
    assert.equal(await page.getByRole('button', { name: /First session/ }).count(), 0);
    assert.equal(await page.getByRole('button', { name: /Paths of encounterCourse/ }).count(), 0);
    assert.equal(await page.getByText(/fingerprint/i).count(), 0);
    assert.deepEqual(writes(server), []);
});

test('a heading typed while the headings are saving stays, and saves next', async (t) => {
    const { page, server } = await open(t, {
        headings: [heading(3, 'Alt'), heading(4, 'Zwei')],
    });
    await openHeadings(page);
    await headingField(page, 3).fill('Neu');
    const release = holdWrites(server);
    await saveHeadings(page).click();
    await until(() => writes(server, 'headings').length === 1, 'the save is on its way');
    await headingField(page, 3).fill('Neuer');
    await headingField(page, 4).fill('Drei');
    release();
    await page.getByText('Headings saved.', { exact: true }).waitFor();
    assert.equal(await headingField(page, 3).inputValue(), 'Neuer');
    assert.equal(await headingField(page, 4).inputValue(), 'Drei');
    await saveHeadings(page).click();
    await until(() => server.headings[1].title === 'Drei', 'saved next');
    assert.equal(server.headings[0].title, 'Neuer');
});

test('saving one language sends nothing tried out on another', async (t) => {
    const { page, server } = await open(t);
    await page.getByRole('button', { name: 'Languages', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Course languages' });
    const reviewer = dialog.getByRole('combobox', { name: 'Reviewer' });
    await reviewer.nth(2).waitFor();
    await reviewer.nth(1).selectOption('9');
    await reviewer.nth(2).selectOption('9');
    await dialog
        .getByRole('button', { name: /Save settings/ })
        .nth(0)
        .click();
    await until(() => writes(server, 'languages').length === 1, 'the language is saved');
    assert.deepEqual(
        writes(server, 'languages')[0].languages.map((l) => [l.language, l.reviewer_user_id]),
        [
            ['de', 9],
            ['fr', 0],
        ],
    );
    assert.equal(await reviewer.nth(2).inputValue(), '9', 'the other card keeps its edit');
});

test('a title the server stores differently can still be submitted and approved', async (t) => {
    const { page, server } = await open(t, { translations: twoPassages() });
    await passage(page, 1).waitFor();
    await titleInput(page).fill('Wege  und <Ziele> heute');
    const row = () => server.rows.de['course:1'];
    await page.getByRole('button', { name: 'Request review' }).click();
    await until(() => row().status === 'in_review', 'submitted');
    assert.equal(row().title, 'Wege und heute');
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await until(() => row().status === 'approved', 'approved');
});

test('text outside a paragraph stays one passage, and stays text', async (t) => {
    const { page, server } = await open(t, {
        translations: seed(
            'Hallo <strong>du</strong> &lt;b&gt;da&lt;/b&gt;!\n<ul><li><p>a</p></li></ul>',
        ),
    });
    await passage(page, 1).waitFor();
    assert.deepEqual(await shown(page), ['p:Hallo du <b>da</b>!', 'ul:a']);
    await caretAtEnd(passage(page, 1));
    await page.keyboard.type(' Ja');
    await until(() => stored(server).includes(' Ja'), 'saved');
    assert.equal(
        stored(server),
        '<p>Hallo <strong>du</strong> &lt;b&gt;da&lt;/b&gt;! Ja</p>\n<ul><li><p>a</p></li></ul>',
    );
});

test('a command refused for a conflict goes to the conflict and says so', async (t) => {
    const long = Array.from({ length: 30 }, (_, n) => `<p>Absatz ${n + 1}.</p>`).join('\n');
    const { page, server } = await open(t, { translations: seed(long) });
    await caretAtEnd(passage(page, 30));
    server.saveElsewhere('de', 'course:1', {
        description: long.replace('Absatz 30.', 'Ihr Absatz.'),
    });
    await page.keyboard.type(' Meins');
    const notice = conflictNotice(page);
    await notice.waitFor();
    const focused = () => notice.evaluate((node) => node === document.activeElement);
    await page.keyboard.type(' weiter');
    assert.equal(await focused(), false, 'typing is not interrupted');
    assert.match(await passage(page, 30).innerText(), /Meins weiter/);

    // Without scrolling there first, as somebody far down the page.
    const press = async (locator) => {
        await passage(page, 30).scrollIntoViewIfNeeded();
        await locator.dispatchEvent('click');
    };
    const inView = () =>
        notice.evaluate((node) => {
            const box = node.getBoundingClientRect();
            return box.bottom > 0 && box.top < window.innerHeight;
        });
    for (const command of [
        page.getByRole('button', { name: 'Save draft' }),
        outline(page, /First session/),
    ]) {
        await passage(page, 30).click();
        await press(command);
        await page.waitForFunction(
            () => document.activeElement?.getAttribute('role') === 'alert',
            undefined,
            { timeout: 4000 },
        );
        assert.equal(await focused(), true);
        assert.equal(await inView(), true);
    }
});

test('a note sent back with a translation stands above it until it is sent again, and the outline marks it', async (t) => {
    const { page, server } = await open(t, {
        translations: seed('<p>Erster.</p>', { status: 'in_review' }),
    });
    await page.getByRole('button', { name: 'Send back', exact: true }).click();
    const prompt = page.getByRole('dialog', { name: 'Send this translation back?' });
    await prompt
        .getByLabel('Note for the translator', { exact: true })
        .fill('Keep the names of the places.');
    await prompt.getByRole('button', { name: 'Send back', exact: true }).click();
    await until(() => server.rows.de['course:1'].status === 'draft', 'sent back');
    // Shown at once, not behind the details panel, which a laptop keeps closed.
    const note = page.getByRole('note');
    await note.getByText('Keep the names of the places.', { exact: true }).waitFor();
    const mark = page.locator('[aria-label="Review notes"]');
    await mark.first().waitFor();
    await page.getByRole('button', { name: 'Request review', exact: true }).click();
    await until(() => server.rows.de['course:1'].status === 'in_review', 'sent again');
    await note.waitFor({ state: 'detached' });
    await mark.first().waitFor({ state: 'detached' });
});

test('the course languages window takes the keyboard: focus moves in, stays in, and goes back to its button', async (t) => {
    const { page } = await open(t);
    const opener = page.getByRole('button', { name: 'Languages', exact: true }).first();
    await opener.click();
    const languages = page.getByRole('dialog', { name: 'Course languages', exact: true });
    await languages.waitFor();
    const inside = () =>
        page.evaluate(() =>
            Boolean(
                document
                    .querySelector('[role="dialog"][aria-labelledby="language-manager-title"]')
                    ?.contains(document.activeElement),
            ),
        );
    assert.equal(await inside(), true, 'focus moves into the window when it opens');
    for (let press = 1; press <= 25; press += 1) {
        await page.keyboard.press('Tab');
        assert.equal(await inside(), true, `Tab ${press} stays in the window`);
    }
    await page.keyboard.press('Escape');
    await languages.waitFor({ state: 'detached' });
    assert.equal(
        await opener.evaluate((element) => element === document.activeElement),
        true,
        'focus goes back to the button that opened the window',
    );
});

test('revoking a translator who has claimed an invitation asks first, and names them and the language', async (t) => {
    const { page, server } = await open(t, {
        invitations: [
            {
                id: 5,
                course_id: 1,
                language: 'de',
                capabilities: ['target_translation'],
                status: 'claimed',
                expires_at: '2035-02-16 10:00:00',
                access_until: '2035-03-16 10:00:00',
                recipient_user_id: 9,
                recipient_name: 'Anna Example',
                open_link: false,
                created_at: '2035-01-17 10:00:00',
                created_by_user_id: 1,
                claimed_by_user_id: 9,
                claimed_at: '2035-01-17 11:00:00',
                revoked_at: '',
            },
        ],
    });
    await page.getByRole('button', { name: 'Languages', exact: true }).first().click();
    const languages = page.getByRole('dialog', { name: 'Course languages', exact: true });
    const invitation = languages.locator('li').filter({ hasText: 'Anna Example' });
    await invitation.waitFor();
    await invitation.getByRole('button', { name: 'Revoke', exact: true }).click();
    const question = page.getByRole('alertdialog', {
        name: 'Revoke this translator invitation?',
        exact: true,
    });
    await question.getByText(/Anna Example loses access to the German translation/).waitFor();
    assert.equal(writes(server, 'invitation-revoke').length, 0, 'nothing is revoked yet');
    await question.getByRole('button', { name: 'Cancel', exact: true }).click();
    await question.waitFor({ state: 'detached' });
    assert.equal(writes(server, 'invitation-revoke').length, 0, 'cancelling revokes nothing');
    await invitation.getByRole('button', { name: 'Revoke', exact: true }).click();
    await question.getByRole('button', { name: 'Revoke access', exact: true }).click();
    await until(() => server.invitations[0].status === 'revoked', 'revoked');
    assert.equal(writes(server, 'invitation-revoke').length, 1);
    await invitation.getByRole('button', { name: 'Revoke', exact: true }).waitFor({
        state: 'detached',
    });
});
