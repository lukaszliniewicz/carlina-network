/**
 * Plan & sessions as an outline (lessons plan P8b): section headings over the units,
 * keyboard moves across headings, the row menu, adding a section, and the save chain
 * (syllabus preview and save, a fresh course read, then the structure save), including
 * a refused structure save and its retry. The built app on the banner fixture's server,
 * with the REST API answered by page.route (helpers/course-plan-outline-fixture.mjs):
 * Opening (501, one text), Practice (502, repeated), Poetry (503) and Today (504) under
 * Module 1 and Module 2, with Module 3 empty.
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import {
    installPlanRoutes,
    PLAN_PATH,
    startPlanFixture,
} from './helpers/course-plan-outline-fixture.mjs';

const dist = process.env.IARF_LMS_TEST_DIST || path.resolve(import.meta.dirname, '../dist');
const laptop = { width: 1440, height: 900 };
let browser;
let fixture;

before(async () => {
    fixture = await startPlanFixture(dist);
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations ?? [], []);
});

async function open({
    withSections = true,
    failFirstStructurePut = false,
    search = '',
    staleSyllabus = false,
} = {}) {
    const context = await browser.newContext({
        viewport: laptop,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/London',
        reducedMotion: 'reduce',
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const routes = await installPlanRoutes(page, {
        withSections,
        failFirstStructurePut,
        staleSyllabus,
    });
    await page.goto(`${fixture.origin}${PLAN_PATH}${search}`);
    await page.locator('button[aria-keyshortcuts]').first().waitFor();
    return { context, page, errors, routes };
}

const unitButton = (page, title) =>
    page.locator('button[aria-keyshortcuts]').filter({ hasText: title });
const rowMenuButton = (page, label) =>
    page.getByRole('button', { name: `${label}: actions`, exact: true });
const pendingBanner = (page) => page.getByRole('status').filter({ hasText: 'The plan is saved' });

/** The outline read top to bottom: headings with their count, units numbered with their facts. */
async function outlineRows(page) {
    return page.evaluate(() => {
        const rows = [];
        for (const button of document.querySelectorAll('button')) {
            if (button.hasAttribute('aria-keyshortcuts')) {
                // The title is the button's name; its facts are its description.
                const row = button.parentElement.parentElement;
                const position = [...row.children]
                    .find(
                        (child) =>
                            typeof child.className === 'string' && child.className.includes('w-7'),
                    )
                    ?.textContent.trim();
                const describedBy = button.getAttribute('aria-describedby');
                const facts = describedBy
                    ? (document.getElementById(describedBy)?.textContent.trim() ?? '')
                    : '';
                rows.push(`${position}. ${button.textContent.trim()} | ${facts}`);
            } else if (
                button.hasAttribute('aria-expanded') &&
                button.querySelector('.text-base') &&
                button.parentElement.querySelector('button[aria-haspopup="menu"]')
            ) {
                // A section toggle: its parent row holds the count span and the section's menu.
                const title = button.querySelector('.text-base').textContent.trim();
                const count = button.nextElementSibling?.textContent.trim() ?? '';
                rows.push(`# ${title} — ${count}`);
            }
        }
        return rows;
    });
}

/**
 * Poll until the outline shows `expected`. A move that reorders several units is applied
 * as a sequence of form moves, so rows can be transient between moves.
 */
async function waitForRows(page, expected) {
    const deadline = Date.now() + 10_000;
    let actual;
    while (Date.now() < deadline) {
        actual = await outlineRows(page);
        if (JSON.stringify(actual) === JSON.stringify(expected)) return;
        await page.waitForTimeout(50);
    }
    assert.deepEqual(actual, expected);
}

async function waitAnnouncement(page, expected) {
    await page.waitForFunction(
        (text) =>
            [...document.querySelectorAll('[aria-live="polite"]')].some(
                (node) => node.textContent.trim() === text,
            ),
        expected,
    );
}

async function assertFocused(page, locator) {
    assert.ok(
        await locator.evaluate((element) => element === document.activeElement),
        'focus should stay on the moved row\u2019s button',
    );
}

async function focusedMenuItem(page) {
    return page.evaluate(() => document.activeElement?.textContent.trim());
}

/** The named requests appear in this order (other course reads the app makes are allowed between). */
function assertRequestOrder(actual, expected, message) {
    let at = -1;
    for (const kind of expected) {
        const next = actual.indexOf(kind, at + 1);
        assert.notEqual(next, -1, `${message}: ${JSON.stringify(actual)}`);
        at = next;
    }
}

function assertAnswered(errors, routes) {
    assert.deepEqual(errors, []);
    assert.deepEqual(routes.unanswered, []);
}

test('rows: headings over numbered units, with each unit\u2019s facts', async () => {
    const { context, page, errors, routes } = await open();
    try {
        assert.deepEqual(await outlineRows(page), [
            '# Module 1 — 2 sessions',
            '1. Opening | Sat 21 Nov, 17:00 · 1 text',
            '2. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '# Module 2 — 2 sessions',
            '3. Poetry | date to be announced',
            '4. Today | date to be announced',
            '# Module 3 — No sessions yet',
        ]);
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('keyboard: Alt+ArrowDown and Alt+ArrowUp move a unit across a heading, focus stays', async () => {
    const { context, page, errors, routes } = await open();
    try {
        const practice = unitButton(page, 'Practice');
        await practice.focus();
        await page.keyboard.press('Alt+ArrowDown');
        await waitAnnouncement(page, 'Practice moved to position 2, in Module 2.');
        assert.deepEqual(await outlineRows(page), [
            '# Module 1 — 1 session',
            '1. Opening | Sat 21 Nov, 17:00 · 1 text',
            '# Module 2 — 3 sessions',
            '2. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '3. Poetry | date to be announced',
            '4. Today | date to be announced',
            '# Module 3 — No sessions yet',
        ]);
        await assertFocused(page, practice);

        await page.keyboard.press('Alt+ArrowUp');
        await waitAnnouncement(page, 'Practice moved to position 2, in Module 1.');
        assert.deepEqual(await outlineRows(page), [
            '# Module 1 — 2 sessions',
            '1. Opening | Sat 21 Nov, 17:00 · 1 text',
            '2. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '# Module 2 — 2 sessions',
            '3. Poetry | date to be announced',
            '4. Today | date to be announced',
            '# Module 3 — No sessions yet',
        ]);
        await assertFocused(page, practice);

        const today = unitButton(page, 'Today');
        await today.focus();
        await page.keyboard.press('Alt+ArrowDown');
        await waitAnnouncement(page, 'Today moved to position 4, in Module 3.');
        assert.deepEqual(await outlineRows(page), [
            '# Module 1 — 2 sessions',
            '1. Opening | Sat 21 Nov, 17:00 · 1 text',
            '2. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '# Module 2 — 1 session',
            '3. Poetry | date to be announced',
            '# Module 3 — 1 session',
            '4. Today | date to be announced',
        ]);
        await assertFocused(page, today);
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('row menu: arrows move between items, Escape refocuses the button, Move to renumbers', async () => {
    const { context, page, errors, routes } = await open();
    try {
        const menuButton = rowMenuButton(page, 'Opening');
        await menuButton.focus();
        await page.keyboard.press('Enter');
        await page.getByRole('menu').waitFor();
        assert.equal(await focusedMenuItem(page), 'Move up');
        await page.keyboard.press('ArrowDown');
        assert.equal(await focusedMenuItem(page), 'Move down');
        await page.keyboard.press('ArrowDown');
        // Module 1 is the unit's own section, so its menu item is disabled and skipped.
        assert.equal(await focusedMenuItem(page), 'Module 2');

        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.querySelector('[role="menu"]'));
        await page.waitForFunction(
            () => document.activeElement?.getAttribute('aria-label') === 'Opening: actions',
        );

        await page.keyboard.press('Enter');
        await page.getByRole('menu').waitFor();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        assert.equal(await focusedMenuItem(page), 'Module 3');
        await page.keyboard.press('Enter');
        await waitAnnouncement(page, 'Opening moved to position 4, in Module 3.');
        // Practice keeps its own stored membership in Module 1; only Opening moved.
        await waitForRows(page, [
            '# Module 1 — 1 session',
            '1. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '# Module 2 — 2 sessions',
            '2. Poetry | date to be announced',
            '3. Today | date to be announced',
            '# Module 3 — 1 session',
            '4. Opening | Sat 21 Nov, 17:00 · 1 text',
        ]);
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('add section: the dialog adds an empty heading at the end and marks the workspace unsaved', async () => {
    const { context, page, errors, routes } = await open();
    try {
        await page.getByRole('button', { name: '+ Add section', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await dialog.waitFor();
        await dialog.getByLabel('Section title').fill('Module 4');
        await dialog.getByRole('button', { name: 'Add section', exact: true }).click();
        await waitAnnouncement(page, 'Section Module 4 added at the end.');
        assert.deepEqual((await outlineRows(page)).at(-1), '# Module 4 — No sessions yet');
        await page.waitForFunction(
            () =>
                document.querySelector('header [role="status"]')?.textContent.trim() ===
                'Unsaved changes',
        );
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('save chain: preview, syllabus save, course read, then the sections save', async () => {
    const { context, page, errors, routes } = await open();
    try {
        const practice = unitButton(page, 'Practice');
        await practice.focus();
        await page.keyboard.press('Alt+ArrowDown');
        await waitAnnouncement(page, 'Practice moved to position 2, in Module 2.');

        // The second "+ Add session to this section" button is Module 2's (after its last unit).
        await page.getByRole('button', { name: '+ Add session to this section' }).nth(1).click();
        // The new session opens with the cursor in its title.
        await unitButton(page, 'Untitled session').waitFor();
        await page.waitForFunction(
            () => document.activeElement?.getAttribute('placeholder') === 'Session Title',
        );
        await page.keyboard.type('New one');

        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        await page.waitForFunction(() => document.body.textContent.includes('Course plan saved.'));
        assert.equal(await pendingBanner(page).count(), 0);

        const relevant = routes.relevant();
        // Between the syllabus save and the structure PUT the app reads the course
        // once: that read maps the new unit's id and gives the revision (41).
        assertRequestOrder(
            relevant,
            ['syllabus-preview', 'syllabus-save', 'course-read', 'structure-put'],
            `save chain out of order: ${JSON.stringify(relevant)}`,
        );
        for (const kind of ['syllabus-preview', 'syllabus-save', 'structure-put'])
            assert.equal(relevant.filter((entry) => entry === kind).length, 1, kind);
        const between = relevant.slice(
            relevant.indexOf('syllabus-save') + 1,
            relevant.indexOf('structure-put'),
        );
        assert.deepEqual(between, ['course-read'], `reads before the sections save: ${between}`);
        const syllabusSave = routes.requests.find((request) => request.kind === 'syllabus-save');
        assert.deepEqual(
            syllabusSave.body.items.map((item) => item.title),
            ['Opening', 'Practice', 'Poetry', 'Today', 'New one'],
        );
        assert.equal(syllabusSave.body.items.at(-1).id, undefined);
        assert.ok(!JSON.stringify(syllabusSave.body).includes('outline_key'));
        assert.equal(syllabusSave.body.expected_revision, 40);

        const structurePut = routes.requests.find((request) => request.kind === 'structure-put');
        assert.equal(structurePut.body.expected_revision, 41);
        assert.deepEqual(structurePut.body.sections, [
            { id: 11, title: 'Module 1', description: 'Foundations', unit_ids: [501] },
            {
                id: 12,
                title: 'Module 2',
                description: '',
                unit_ids: [502, 503, 504, 505],
            },
            { id: 13, title: 'Module 3', description: 'Going deeper', unit_ids: [] },
        ]);
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('a refused sections save keeps the outline pending, and Retry sends only the sections', async () => {
    const { context, page, errors, routes } = await open({ failFirstStructurePut: true });
    try {
        const practice = unitButton(page, 'Practice');
        await practice.focus();
        await page.keyboard.press('Alt+ArrowDown');
        await waitAnnouncement(page, 'Practice moved to position 2, in Module 2.');

        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        await pendingBanner(page)
            .filter({ hasText: 'The plan is saved, but its sections are not' })
            .waitFor();
        assert.deepEqual(await outlineRows(page), [
            '# Module 1 — 1 session',
            '1. Opening | Sat 21 Nov, 17:00 · 1 text',
            '# Module 2 — 3 sessions',
            '2. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '3. Poetry | date to be announced',
            '4. Today | date to be announced',
            '# Module 3 — No sessions yet',
        ]);

        const beforeRetry = routes.requests.length;
        await pendingBanner(page).getByRole('button', { name: 'Retry', exact: true }).click();
        await page.waitForFunction(
            () => !document.body.textContent.includes('but its sections are not'),
        );
        await page.waitForFunction(() => document.body.textContent.includes('Course plan saved.'));
        const retried = routes.relevantFrom(beforeRetry);
        // One fresh read, then the structure save; a course read after it is the
        // invalidation refetch that follows a successful save, not part of the retry.
        assert.deepEqual(retried.slice(0, 2), ['course-read', 'structure-put']);
        assert.equal(retried.filter((kind) => kind === 'structure-put').length, 1);
        assert.ok(!retried.includes('syllabus-preview') && !retried.includes('syllabus-save'));
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('a course without sections is flat, and saving it makes no structure request', async () => {
    const { context, page, errors, routes } = await open({ withSections: false });
    try {
        assert.deepEqual(await outlineRows(page), [
            '1. Opening | Sat 21 Nov, 17:00 · 1 text',
            '2. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '3. Poetry | date to be announced',
            '4. Today | date to be announced',
        ]);
        assert.equal(await page.getByRole('button', { name: '+ Add section' }).count(), 0);

        const opening = unitButton(page, 'Opening');
        await opening.focus();
        await page.keyboard.press('Alt+ArrowDown');
        await waitAnnouncement(page, 'Opening moved to position 2.');
        assert.deepEqual(await outlineRows(page), [
            '1. Practice | Sat 28 Nov, 17:00 · 2 time slots',
            '2. Opening | Sat 21 Nov, 17:00 · 1 text',
            '3. Poetry | date to be announced',
            '4. Today | date to be announced',
        ]);
        await assertFocused(page, opening);

        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        await page.waitForFunction(() => document.body.textContent.includes('Course plan saved.'));
        assert.ok(routes.relevant().includes('syllabus-save'));
        assert.ok(!routes.relevant().includes('structure-put'));
        assertAnswered(errors, routes);
    } finally {
        await context.close();
    }
});

test('unit editor: closed parts with summaries; texts open in the editor, and wait for unsaved changes', async () => {
    const { context, page, errors } = await open();
    try {
        await unitButton(page, 'Opening').click();
        const parts = page.locator('[id^="session-"] section > button[aria-expanded]');
        assert.deepEqual(
            await parts.evaluateAll((buttons) =>
                buttons.map((button) => [
                    button.getAttribute('aria-expanded'),
                    `${document.getElementById(button.getAttribute('aria-labelledby')).textContent} | ${document.getElementById(button.getAttribute('aria-describedby')).textContent}`,
                ]),
            ),
            [
                ['false', 'Short description | Synthetic session description.'],
                ['false', 'Recording | none yet'],
                ['false', 'Texts | 1 text'],
                ['false', 'Materials | none yet'],
                ['false', 'Cover and instructors | course defaults'],
            ],
        );
        const texts = page.getByRole('button', { name: 'Texts', exact: true });
        assert.equal(
            await texts.evaluate(
                (button) =>
                    document.getElementById(button.getAttribute('aria-describedby')).textContent,
            ),
            '1 text',
        );
        await texts.click();
        assert.equal(await texts.getAttribute('aria-expanded'), 'true');
        const edit = page.getByRole('link', { name: 'Edit', exact: true });
        assert.match(await edit.getAttribute('href'), /\/manage\/texts\/901\/$/);
        const add = page.getByRole('button', { name: '+ Add a text', exact: true });
        assert.equal(await add.isEnabled(), true);

        // An unsaved title: leaving for the text editor would lose it, so both wait.
        await page.locator('input[name="items.0.title"]').fill('Opening, revised');
        await add.waitFor();
        assert.equal(await add.isDisabled(), true);
        assert.equal(await page.getByRole('link', { name: 'Edit', exact: true }).count(), 0);
        assert.equal(
            await page.getByRole('button', { name: 'Edit', exact: true }).isDisabled(),
            true,
        );
        await page.getByText('Save the plan first: a text opens in its own editor.').waitFor();

        // The part stays open when the unit closes and opens again.
        await unitButton(page, 'Opening').click();
        await unitButton(page, 'Opening').click();
        assert.equal(await texts.getAttribute('aria-expanded'), 'true');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('back from a unit\u2019s text, the plan opens that unit at its Texts', async () => {
    const { context, page, errors } = await open({ search: '?open=501' });
    try {
        await page.getByRole('button', { name: 'Texts', exact: true }).waitFor();
        assert.equal(await unitButton(page, 'Opening').getAttribute('aria-expanded'), 'true');
        assert.equal(await unitButton(page, 'Practice').getAttribute('aria-expanded'), 'false');
        assert.equal(
            await page
                .getByRole('button', { name: 'Texts', exact: true })
                .getAttribute('aria-expanded'),
            'true',
        );
        const edit = page.getByRole('link', { name: 'Edit', exact: true });
        await edit.waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the step\u2019s state line: unsaved changes, then the time of the save', async () => {
    const { context, page, errors } = await open({ withSections: false });
    try {
        // The bar's own line beside Save plan (the workspace header has its own notice).
        const state = page.locator('form p[role="status"]');
        assert.equal((await state.textContent()).trim(), '');
        await unitButton(page, 'Opening').click();
        await page.locator('input[name="items.0.title"]').fill('Opening, revised');
        await page.waitForFunction(
            () =>
                document.querySelector('form p[role="status"]')?.textContent === 'Unsaved changes',
        );
        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        await page.waitForFunction(() =>
            /^Saved \d\d:\d\d$/.test(
                document.querySelector('form p[role="status"]')?.textContent ?? '',
            ),
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a plan saved elsewhere refuses the stale form: a panel, then reload to theirs', async () => {
    const { context, page, errors, routes } = await open({
        withSections: false,
        staleSyllabus: true,
    });
    try {
        await unitButton(page, 'Opening').click();
        await page.locator('input[name="items.0.title"]').fill('Opening, mine');
        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        const panel = page.getByRole('alert').filter({
            hasText: 'This plan changed while you were editing',
        });
        await panel.waitFor();
        // The form's own token went with the save, not the preview's current one.
        const refused = routes.requests.find((request) => request.kind === 'syllabus-save');
        assert.equal(refused.body.expected_syllabus_revision, 'b'.repeat(64));
        assert.equal(
            await page.locator('form p[role="status"]').textContent(),
            'Not saved: the plan changed elsewhere',
        );
        assert.equal(
            await page.locator('input[name="items.0.title"]').inputValue(),
            'Opening, mine',
        );

        await page
            .getByRole('button', { name: 'Discard my changes and reload', exact: true })
            .click();
        await panel.waitFor({ state: 'detached' });
        await unitButton(page, 'Opening (theirs)').waitFor();
        assert.equal(await page.locator('form p[role="status"]').textContent(), '');

        // Their version is the form's now (the unit stays open): the next save carries their
        // token and lands.
        assert.equal(
            await unitButton(page, 'Opening (theirs)').getAttribute('aria-expanded'),
            'true',
        );
        await page.locator('input[name="items.0.title"]').fill('Opening, agreed');
        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        await page.waitForFunction(() =>
            /^Saved \d\d:\d\d$/.test(
                document.querySelector('form p[role="status"]')?.textContent ?? '',
            ),
        );
        const saves = routes.requests.filter((request) => request.kind === 'syllabus-save');
        assert.equal(saves.length, 2);
        assert.equal(saves[1].body.expected_syllabus_revision, 'c'.repeat(64));
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
