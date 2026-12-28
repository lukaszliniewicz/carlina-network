import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { startTextEditorFixture } from './helpers/text-editor-fixture.mjs';
import { atEnd } from './helpers/text-editor-page.mjs';

// Texts translated into a language (lessons plan P5) in the release build: a translation that
// does not exist yet opens as its source and is created by the first save, a title edit leaves
// the body alone, a moved source is said so and then cleared, the device copy is per language,
// the way back and the preview carry the language, a translator may open only their own, and
// the workspace review stands ready beside the text. The fixture is invented text and a
// scripted texts (and translations) API.

const desktop = { width: 1440, height: 900 };
const phone = { width: 375, height: 812 };
const editorPath = '/network/courses/1/manage/texts/1/de/';
const workspaceReviewPath = '/network/courses/1/manage/translations/?language=de&text=1';
const translationDraftKey = 'iarf-lms-text-draft:1:1:de';
const sourceDraftKey = 'iarf-lms-text-draft:1:1';

const sourceTitle = 'The night journey';
const sourceBody =
    '<p>Source paragraph one, about the teacher and the road.</p><p>Source paragraph two, about the answer.</p>';
const germanTitle = 'Die Nacht der Reise';
const germanBody =
    '<p>Der erste Absatz über den Lehrer und die Straße.</p><p>Der zweite Absatz über die Antwort.</p>';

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
    const fixture = await startTextEditorFixture({
        title: sourceTitle,
        body: sourceBody,
        ...options,
    });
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
const panel = (page) => page.locator('aside[aria-label="Outline and checks"]');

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

/** Waits for a condition on the fixture, which lives outside the page. */
async function until(predicate, message, timeout = 10_000) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) {
        if (predicate()) return;
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
    assert.fail(message);
}

/** Types a paragraph of its own at the end of the text. */
async function write(page, text) {
    await atEnd(page);
    await page.keyboard.press('Enter');
    await page.keyboard.type(text);
    await waitStatus(page, 'Kept on this device');
}

/** A translation row as the fixture keeps it, read fresh from the server side. */
const translationOf = (fixture) => fixture.readTranslation('de');

test('a translation nobody started opens as its source, and the first save creates it as a draft', async () => {
    const fixture = await fixtureWith();
    const source = fixture.readSource();
    const session = await open(fixture);
    const { page } = session;

    await editor(page).waitFor();
    const body = await editor(page).innerText();
    assert.match(body, /Source paragraph one, about the teacher and the road\./);
    assert.match(body, /Source paragraph two, about the answer\./);
    assert.equal(await statusText(page), 'Not started');
    assert.equal(await page.inputValue('.iarf-text-editor header input'), sourceTitle);
    assert.equal(
        await page.getByRole('tab', { name: 'Source' }).getAttribute('aria-selected'),
        'true',
        'the side panel opens on the source',
    );
    await panel(page).getByText(sourceTitle, { exact: true }).waitFor();

    // The first write creates the row: the whole title and body, no hash to replace, and the
    // source hash this body was made from.
    await write(page, 'Ein neuer Absatz auf Deutsch.');
    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    await until(() => fixture.translationPuts.length === 1, 'one translation write');
    assert.equal(fixture.puts.length, 0, 'nothing is written to the text itself');
    const [first] = fixture.translationPuts;
    assert.equal(first.title, sourceTitle);
    assert.match(first.body, /Ein neuer Absatz auf Deutsch\./);
    assert.equal(first.expected_body_hash, null);
    assert.equal(first.source_body_hash, source.body_hash);
    assert.equal(first.expected_revision, 7);
    assert.match(await statusText(page), /^Saved \d{1,2}:\d{2}$/);
    await page.getByText('German · Draft', { exact: true }).waitFor();

    // The second write replaces the body the first one returned, and leaves the title alone.
    const created = translationOf(fixture);
    assert.ok(created?.body_hash, 'the first save gave the row a hash');
    await write(page, 'Noch ein Absatz.');
    await page.keyboard.press('ControlOrMeta+s');
    await until(() => fixture.translationPuts.length === 2, 'a second translation write');
    await waitSaved(page);
    const second = fixture.translationPuts[1];
    assert.match(second.body, /Noch ein Absatz\./);
    assert.equal(second.expected_body_hash, created.body_hash);
    assert.equal(second.source_body_hash, source.body_hash);
    assert.equal('title' in second, false, 'a body edit never writes back the title');
    await done(session);
});

test('a title-only edit sends the title and the revision, and nothing about the body', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'draft' },
    });
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();
    assert.equal(await page.inputValue('.iarf-text-editor header input'), germanTitle);

    await page.locator('.iarf-text-editor header input').fill('Die Reise in der Nacht');
    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    await until(() => fixture.translationPuts.length === 1, 'one translation write');
    const [put] = fixture.translationPuts;
    assert.equal(put.title, 'Die Reise in der Nacht');
    assert.equal(put.expected_revision, 7);
    assert.equal('body' in put, false);
    assert.equal('expected_body_hash' in put, false);
    assert.equal('source_body_hash' in put, false);
    assert.equal(translationOf(fixture).body, germanBody, 'the stored body is untouched');
    await done(session);
});

test('a moved source is said so before the save and cleared by the body that answers it', async () => {
    const fixture = await fixtureWith({
        translation: {
            title: germanTitle,
            body: germanBody,
            status: 'draft',
            sourceHash: 'c'.repeat(64),
        },
    });
    const notice = (page) =>
        page.getByText(/The source has changed since this translation was saved\./);
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();
    await notice(page).waitFor();
    const source = fixture.readSource();

    await write(page, 'Ein weiterer Absatz, gegen die neue Quelle.');
    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    await until(() => fixture.translationPuts.length === 1, 'one translation write');
    assert.equal(fixture.translationPuts[0].source_body_hash, source.body_hash);
    await notice(page).waitFor({ state: 'detached' });
    await done(session);
});

test('the device copy of a translation is kept under its language, never over the text itself', async () => {
    const fixture = await fixtureWith({ refuseTranslationWrites: true });
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();

    await write(page, 'Nur auf diesem Gerät.');
    await page.keyboard.press('ControlOrMeta+s');
    await waitStatus(page, 'Not saved');
    assert.equal(fixture.translationPuts.length, 1, 'the server was asked once and refused');

    const kept = await page.evaluate(
        (key) => window.localStorage.getItem(key),
        translationDraftKey,
    );
    assert.ok(kept, 'the translation keeps its own draft');
    const draft = JSON.parse(kept);
    assert.equal(draft.language, 'de');
    assert.equal(draft.pageId, 1);
    assert.match(draft.body, /Nur auf diesem Gerät\./);
    assert.equal(
        await page.evaluate((key) => window.localStorage.getItem(key), sourceDraftKey),
        null,
        'nothing is kept under the source text',
    );
    await done(session);
});

test('the way back carries the language, and the preview opens the working draft in it', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'draft' },
    });
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();

    const back = page.getByRole('link', { name: 'Translation' });
    const href = new URL(await back.getAttribute('href'), fixture.origin);
    // The editor names its way back exactly as the workspace does: one trailing slash, then
    // the language and the text it was translating.
    assert.equal(href.pathname, '/network/courses/1/manage/translations/');
    assert.equal(href.searchParams.get('language'), 'de');
    assert.equal(href.searchParams.get('text'), '1');

    // The popup is captured where it is opened: its address is what the button promises, and
    // following it would only reload the same fixture for a second page nothing more to say.
    await page.evaluate(() => {
        window.__previewTargets = [];
        window.open = () => ({
            opener: null,
            location: {
                set href(value) {
                    window.__previewTargets.push(String(value));
                },
            },
        });
    });
    await page.getByRole('button', { name: 'Preview' }).click();
    await page.waitForFunction(() => (window.__previewTargets || []).length === 1);
    const [target] = await page.evaluate(() => window.__previewTargets);
    const preview = new URL(target);
    assert.equal(preview.pathname, '/network/courses/1/content/unit-10/text/1/');
    assert.equal(preview.searchParams.get('view'), 'working_draft');
    assert.equal(preview.searchParams.get('lang'), 'de');
    await done(session);
});

test('a translator opens the language assigned to them and is turned away from another', async () => {
    const fixture = await fixtureWith({
        capabilities: {
            can_manage_course: false,
            can_translate: true,
            assigned_translation_languages: ['de'],
        },
    });

    const assigned = await open(fixture);
    await editor(assigned.page).waitFor();
    assert.equal(await assigned.page.inputValue('.iarf-text-editor header input'), sourceTitle);
    await done(assigned);

    const other = await open(fixture, { address: '/network/courses/1/manage/texts/1/fr/' });
    await other.page.waitForURL((url) => url.pathname.endsWith('/manage/translations'));
    await other.page.getByText('Translation workspace').first().waitFor();
    assert.equal(await editor(other.page).count(), 0, 'no editor for a language not theirs');
    await done(other);
});

test('the workspace review shows the text beside its translation and marks it ready', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'draft' },
    });
    fixture.queueTranslationStatus({
        status: 409,
        body: {
            code: 'course_revision_conflict',
            message: 'The course moved on.',
            data: { status: 409, content_revision: 9 },
        },
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    const sourceBlock = page
        .getByText('Source paragraph one, about the teacher and the road.')
        .first();
    const targetBlock = page.getByText('Der erste Absatz über den Lehrer und die Straße.').first();
    await sourceBlock.waitFor();
    await targetBlock.waitFor();

    // The outline lists the text under its session.
    const outline = page.locator('aside', { hasText: 'Course outline' });
    const listed = await outline.evaluate((aside) => {
        const buttons = [...aside.querySelectorAll('button')];
        const session = buttons.findIndex((button) => button.textContent.includes('Encounters'));
        const text = buttons.findIndex((button) =>
            button.textContent.includes('The night journey'),
        );
        return {
            session,
            text,
            underSession:
                session >= 0 &&
                text > session &&
                buttons[text]?.parentElement === buttons[session]?.parentElement,
        };
    });
    assert.ok(listed.session >= 0, 'the session is in the outline');
    assert.ok(listed.text >= 0, 'the text is in the outline');
    assert.ok(listed.underSession, 'the text sits under its session');

    // Source and translation are read side by side at this width.
    assert.ok(await sourceBlock.isVisible());
    assert.ok(await targetBlock.isVisible());
    const left = await sourceBlock.boundingBox();
    const right = await targetBlock.boundingBox();
    const verticalOverlap =
        Math.min(left.y + left.height, right.y + right.height) - Math.max(left.y, right.y);
    assert.ok(verticalOverlap > 0, 'the first blocks share a row');
    assert.ok(right.x > left.x, 'the translation is the right-hand column');

    // Marking it ready survives a refusal: the revision and the text are read again, once.
    await page.getByRole('button', { name: 'Mark ready' }).click();
    await page.getByRole('button', { name: 'Back to draft' }).waitFor();
    assert.equal(fixture.translationStatusCalls.length, 2, 'one retry, no more');
    assert.equal(fixture.translationStatusCalls[0].status, 'ready');
    assert.equal(fixture.translationStatusCalls[0].expected_revision, 7);
    assert.equal(fixture.translationStatusCalls[1].status, 'ready');
    assert.equal(fixture.translationStatusCalls[1].expected_revision, 7);
    assert.equal(translationOf(fixture).status, 'ready');

    const editorLink = page.getByRole('link', { name: 'Translate in the editor' });
    const editorHref = new URL(await editorLink.getAttribute('href'), fixture.origin);
    assert.equal(editorHref.pathname, editorPath);
    await done(session);
});

test('a phone stacks the review and keeps the page in its width', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'draft' },
    });
    const session = await open(fixture, { viewport: phone, address: workspaceReviewPath });
    const { page } = session;
    const sourceBlock = page
        .getByText('Source paragraph one, about the teacher and the road.')
        .first();
    const targetBlock = page.getByText('Der erste Absatz über den Lehrer und die Straße.').first();
    await sourceBlock.waitFor();
    await targetBlock.waitFor();

    const top = await sourceBlock.boundingBox();
    const bottom = await targetBlock.boundingBox();
    const horizontalOverlap =
        Math.min(top.x + top.width, bottom.x + bottom.width) - Math.max(top.x, bottom.x);
    assert.ok(horizontalOverlap > 0, 'both blocks use the one column');
    assert.ok(bottom.y > top.y, 'the translation sits below its source');

    assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth <= 375),
        true,
        'nothing pushes the page wider than the phone',
    );
    assert.equal(fixture.translationPuts.length, 0, 'looking at a phone saves nothing');
    await done(session);
});

test('a translation that is still the source cannot be marked ready', async () => {
    // The first save of a translation copies the source into the row; publishing that would
    // publish the source as the translation, so the review holds it back until it is written.
    const fixture = await fixtureWith({
        translation: { title: sourceTitle, body: sourceBody, status: 'draft' },
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    await page.getByText(/The text is still the source, untranslated\./).waitFor();
    const markReady = page.getByRole('button', { name: 'Mark ready' });
    assert.equal(await markReady.isDisabled(), true, 'the source is not a translation');
    assert.equal(fixture.translationStatusCalls.length, 0);
    await done(session);
});

// TR-66b: only an approver for the language marks a text ready; a translator sends it for review.
const translator = { can_submit: true, can_approve: false };

test('a translator sends a text for review and may withdraw it, but never marks it ready', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'draft' },
        translationRights: translator,
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    await page.getByRole('button', { name: 'Send for review' }).click();
    await page
        .getByText(
            'In review: an approver for this language can mark it ready. Learners do not see it yet.',
        )
        .waitFor();
    assert.equal(fixture.translationStatusCalls.at(-1).status, 'in_review');
    assert.equal(translationOf(fixture).status, 'in_review');
    assert.equal(
        await page.getByRole('button', { name: 'Mark ready' }).count(),
        0,
        'a translator is never offered ready',
    );

    await page.getByRole('button', { name: 'Withdraw from review' }).click();
    await page.getByText('Draft: learners do not see it.').waitFor();
    assert.equal(fixture.translationStatusCalls.at(-1).status, 'draft');
    assert.equal(translationOf(fixture).status, 'draft');
    await page.getByRole('button', { name: 'Send for review' }).waitFor();
    await done(session);
});

test('a translator sees a ready text without a status move, and is told an edit sends it back', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'ready' },
        translationRights: translator,
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    await page.getByText('Changing this text sends it back for review.').waitFor();
    for (const name of ['Mark ready', 'Back to draft', 'Send for review', 'Withdraw from review'])
        assert.equal(await page.getByRole('button', { name }).count(), 0, `no "${name}"`);
    await page.getByRole('link', { name: 'Translate in the editor' }).waitFor();
    await done(session);
});

test('a translation is deleted after a question, and the text can be started again', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'ready' },
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    await page.getByRole('button', { name: 'Delete translation' }).click();
    const question = page.getByRole('alertdialog', { name: 'Delete the translation into German?' });
    await question.getByRole('button', { name: 'Cancel' }).click();
    assert.ok(translationOf(fixture), 'nothing is deleted without a yes');

    await page.getByRole('button', { name: 'Delete translation' }).click();
    await question.getByRole('button', { name: 'Delete translation' }).click();
    await page.getByText('Not translated into German yet.').waitFor();
    assert.equal(translationOf(fixture), null);
    assert.equal(fixture.translationDeletes.length, 1);
    await page.getByRole('link', { name: 'Start translating' }).waitFor();
    assert.equal(await page.getByRole('button', { name: 'Delete translation' }).count(), 0);
    await done(session);
});

test('a translator may delete a draft, and not a ready translation', async () => {
    for (const [status, offered] of [
        ['draft', 1],
        ['ready', 0],
    ]) {
        const fixture = await fixtureWith({
            translation: { title: germanTitle, body: germanBody, status },
            translationRights: translator,
        });
        const session = await open(fixture, { address: workspaceReviewPath });
        await session.page.getByRole('link', { name: 'Translate in the editor' }).waitFor();
        assert.equal(
            await session.page.getByRole('button', { name: 'Delete translation' }).count(),
            offered,
            status,
        );
        await done(session);
    }
});

test('an approver of a text in review may mark it ready or send it back to draft', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'in_review' },
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    await page.getByRole('button', { name: 'Back to draft' }).waitFor();
    await page.getByRole('button', { name: 'Mark ready' }).click();
    await page.getByText('Ready: learners get it with the next publication.').waitFor();
    assert.equal(translationOf(fixture).status, 'ready');
    await done(session);
});

test('a refused approval is said in words, and the review reads the rights again', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'draft' },
    });
    fixture.queueTranslationStatus({
        status: 403,
        body: {
            code: 'page_translation_approval_required',
            message: 'Only an approver for this language can mark a translation ready.',
            data: { status: 403 },
        },
    });
    const session = await open(fixture, { address: workspaceReviewPath });
    const { page } = session;

    const reads = () => fixture.translationReads.filter((language) => language === 'de').length;
    const before = reads();
    await page.getByRole('button', { name: 'Mark ready' }).click();
    await page
        .getByText(
            'Only an approver for this language can mark a translation ready. Send it for review instead.',
            { exact: true },
        )
        .waitFor();
    await until(() => reads() > before, 'the review reads the translation again');
    assert.equal(translationOf(fixture).status, 'draft');
    await done(session);
});

test('a translator saving a ready text is told it went back for review', async () => {
    const fixture = await fixtureWith({
        translation: { title: germanTitle, body: germanBody, status: 'ready' },
        translationRights: translator,
    });
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();
    await page.getByText('German · Ready', { exact: true }).waitFor();

    await write(page, 'Ein Satz mehr.');
    await page.keyboard.press('ControlOrMeta+s');
    await waitSaved(page);
    await page.getByText('German · In review', { exact: true }).waitFor();
    const sentBack =
        'This translation was ready, so your change has sent it back for review. Learners will not see it until an approver for this language marks it ready.';
    // Said at once, whatever tab the side panel is on, and kept among the checks.
    await page.getByText(sentBack).first().waitFor();
    await panel(page).getByRole('tab', { name: 'Checks (1)' }).click();
    await panel(page).getByText(sentBack).waitFor();
    assert.equal(translationOf(fixture).status, 'in_review');
    await done(session);
});

test('clicking into a translation that ends in a list saves nothing', async () => {
    const fixture = await fixtureWith({
        translation: {
            title: germanTitle,
            body: '<p>Einleitung</p><ul><li><p>Eins</p></li></ul>',
            status: 'draft',
        },
    });
    const session = await open(fixture);
    const { page } = session;
    await editor(page).waitFor();

    await editor(page).click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.waitForTimeout(600);
    assert.equal(
        fixture.translationPuts.length,
        0,
        'a click into a list-ending translation writes nothing',
    );
    assert.equal(fixture.puts.length, 0, 'the source text is not written by it either');
    await done(session);
});
