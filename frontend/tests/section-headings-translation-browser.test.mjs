import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { startTextEditorFixture } from './helpers/text-editor-fixture.mjs';

// Section headings translated in the translation workspace (lessons plan P7, 6.9) in the
// release build: the outline's row and its count, each heading beside its source, one Save for
// every changed heading, a retry when the course moved on elsewhere but not over someone else's
// heading, a ready heading needs a title, leaving unsaved headings asks, and a phone stacks them.
// The fixture is invented text and a scripted API.

const desktop = { width: 1440, height: 900 };
const phone = { width: 375, height: 812 };
const workspacePath = '/network/courses/1/manage/translations/?language=de';
const sections = () => [
    {
        id: 3,
        title: 'Module 1: Foundations',
        description: 'The first four weeks.',
        translations: {
            de: {
                title: 'Modul 1: Grundlagen',
                description: 'Die ersten vier Wochen.',
                status: 'draft',
            },
        },
    },
    { id: 4, title: 'Module 2: Practice', description: '' },
];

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
    const fixture = await startTextEditorFixture({ sections: sections(), ...options });
    fixtures.push(fixture);
    return fixture;
};

async function open(fixture, { viewport = desktop } = {}) {
    const context = await browser.newContext({
        viewport,
        locale: 'en-GB',
        timezoneId: 'UTC',
        serviceWorkers: 'block',
    });
    const errors = [];
    const page = await context.newPage();
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${fixture.origin}${workspacePath}`);
    return { context, page, errors };
}

async function done({ context, errors }) {
    assert.deepEqual(errors, []);
    await context.close();
}

const headingsRow = (page) => page.getByRole('button', { name: /Section headings/ });
const titleField = (page, index) =>
    page.locator('input[id^="section-heading-"][id$="-title"]').nth(index);

async function openHeadings(page) {
    await headingsRow(page).waitFor();
    await headingsRow(page).click();
    await page.getByRole('heading', { name: 'Section headings', level: 2 }).waitFor();
}

test('the outline offers the headings; one Save sends every changed one and the count follows', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await headingsRow(page).waitFor();
    assert.match(await headingsRow(page).innerText(), /0 of 2 ready/i);
    await openHeadings(page);
    assert.equal(await headingsRow(page).getAttribute('aria-current'), 'true');

    // Each source heading beside its translation; the one nobody started says so.
    assert.equal(await titleField(page, 0).inputValue(), 'Modul 1: Grundlagen');
    assert.equal(await titleField(page, 1).inputValue(), '');
    assert.equal(await titleField(page, 0).getAttribute('lang'), 'de');
    assert.equal(await page.getByText('Not started').count(), 1);
    assert.ok(await page.getByText('The first four weeks.').isVisible());
    // A source without a description asks for none.
    assert.equal(await page.locator('textarea[id^="section-heading-"]').count(), 1);
    const save = page.getByRole('button', { name: 'Save', exact: true });
    assert.ok(await save.isDisabled(), 'nothing to save yet');

    await titleField(page, 1).fill('Modul 2: Praxis');
    await page.getByRole('checkbox', { name: 'Ready for learners' }).nth(0).check();
    await page.getByRole('checkbox', { name: 'Ready for learners' }).nth(1).check();
    await save.click();
    await page.waitForFunction(() =>
        /2 of 2 ready/.test(
            [...document.querySelectorAll('button')].find((button) =>
                button.textContent.includes('Section headings'),
            )?.textContent ?? '',
        ),
    );
    assert.equal(fixture.headingPuts.length, 1, 'one save for both headings');
    assert.deepEqual(fixture.headingPuts[0], {
        language: 'de',
        sections: [
            {
                id: 3,
                title: 'Modul 1: Grundlagen',
                description: 'Die ersten vier Wochen.',
                status: 'ready',
            },
            { id: 4, title: 'Modul 2: Praxis', description: '', status: 'ready' },
        ],
        expected_revision: 7,
    });
    assert.ok(await save.isDisabled(), 'saved: nothing left to save');
    await done(session);
});

test('a course that moved on elsewhere is saved again once; a heading someone else changed is not', async () => {
    const fixture = await fixtureWith();
    fixture.queueHeadingPut({
        status: 409,
        body: {
            code: 'course_revision_conflict',
            message: 'The course moved on.',
            data: { status: 409 },
        },
    });
    let session = await open(fixture);
    let { page } = session;
    await openHeadings(page);
    await titleField(page, 1).fill('Modul 2: Praxis');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.getByText('Headings saved.', { exact: true }).waitFor();
    assert.equal(fixture.headingPuts.length, 2, 'one retry, no more');
    assert.equal(fixture.headingPuts[1].expected_revision, 7);
    await done(session);

    // This time another translator saved heading 4 meanwhile: nothing is sent over it.
    const other = await fixtureWith();
    session = await open(other);
    ({ page } = session);
    await openHeadings(page);
    await titleField(page, 1).fill('Modul 2: Übung');
    other.setHeading(4, 'de', { title: 'Modul 2: Praxis', description: '', status: 'draft' });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page
        .getByText('Someone else changed these headings meanwhile', { exact: false })
        .first()
        .waitFor();
    assert.equal(other.headingPuts.length, 0, 'nothing is written over their heading');
    assert.equal(await titleField(page, 1).inputValue(), 'Modul 2: Übung', 'your text stays');
    await done(session);
});

test('a heading marked ready needs a title; leaving unsaved headings asks first', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await openHeadings(page);
    await page.getByRole('checkbox', { name: 'Ready for learners' }).nth(1).check();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.getByText('A heading marked ready needs a title.', { exact: true }).waitFor();
    assert.equal(fixture.headingPuts.length, 0);

    // A session in the outline, with the headings unsaved: the workspace asks, and Stay stays.
    await page
        .locator('aside', { hasText: 'Course outline' })
        .getByRole('button', { name: /Encounters/ })
        .first()
        .click();
    const dialog = page.getByRole('alertdialog', { name: 'Leave without saving the headings?' });
    await dialog.waitFor();
    await dialog.getByRole('button', { name: 'Stay' }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.ok(await page.getByRole('heading', { name: 'Section headings', level: 2 }).isVisible());
    await done(session);
});

test('a phone stacks each heading under its source and keeps the page in its width', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture, { viewport: phone });
    const { page } = session;
    // The outline is a drawer on a phone: open it from the workspace's outline button if shown.
    const outlineToggle = page.getByRole('button', { name: /outline/i }).first();
    if (
        !(await headingsRow(page)
            .isVisible()
            .catch(() => false))
    )
        await outlineToggle.click();
    await openHeadings(page);
    const source = await page.getByText('Module 1: Foundations', { exact: true }).boundingBox();
    const field = await titleField(page, 0).boundingBox();
    assert.ok(field.y > source.y, 'the translation sits below its source');
    assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth <= 375),
        true,
        'nothing pushes the page wider than the phone',
    );
    await done(session);
});

test('a course without sections shows no headings row', async () => {
    const fixture = await fixtureWith({ sections: [] });
    const session = await open(fixture);
    const { page } = session;
    await page.locator('aside', { hasText: 'Course outline' }).waitFor();
    await page.waitForTimeout(500);
    assert.equal(await headingsRow(page).count(), 0);
    await done(session);
});
