import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import {
    initialState,
    openWizard,
    startWizardServer,
    unitFixture,
} from './helpers/course-wizard-harness.mjs';

// The course form in a browser: the real wizard steps, with the course's REST answers from the test.

let harness;

before(async () => {
    harness = await startWizardServer();
});

after(async () => {
    await harness?.close();
});

test('the private course manager is one member: a second pick is refused and the first is kept', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
        admin: true,
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Reassign' }).click();
        const ada = page.getByRole('button', { name: 'Ada Lovelace' });
        const grace = page.getByRole('button', { name: 'Grace Hopper' });
        await ada.click();
        await grace.click();
        await page.getByText('You can select up to 1 member.').first().waitFor();
        assert.equal(await grace.getAttribute('aria-pressed'), 'false');
        await page.getByRole('button', { name: 'Continue' }).click();
        await page.getByText('User #7', { exact: true }).waitFor();
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

/** Whether a text box on the page holds this value, as the member typed or saw it. */
const showsText = (page, value) =>
    page.evaluate(
        (text) => [...document.querySelectorAll('input')].some((node) => node.value === text),
        value,
    );

function repeatedSession() {
    return unitFixture(11, 'Unit one', {
        occurrences: [unitFixture(21, 'Time one'), unitFixture(22, 'Time two')],
    });
}

test('unticking a repeated session asks first, and answering no keeps its times', async () => {
    const wizard = await openWizard(harness, initialState([repeatedSession()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByLabel('Offer this session at more than one time').click();
        await page.getByText('Remove 2 times?').waitFor();
        await page.getByRole('button', { name: 'Cancel' }).click();
        await page.getByText('Remove 2 times?').waitFor({ state: 'detached' });
        assert.equal(
            await page.getByLabel('Offer this session at more than one time').isChecked(),
            true,
        );
        assert.equal(await showsText(page, 'Time one'), true);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('removing the times of a repeated session saves the session with none', async () => {
    const wizard = await openWizard(harness, initialState([repeatedSession()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByLabel('Offer this session at more than one time').click();
        await page.getByText('Remove 2 times?').waitFor();
        await page.getByRole('button', { name: 'Remove times' }).click();
        await page.waitForFunction(
            (text) => ![...document.querySelectorAll('input')].some((node) => node.value === text),
            'Time one',
        );
        const save = page.waitForRequest(
            (request) =>
                request.method() === 'POST' &&
                new URL(request.url()).pathname.endsWith('/iarf-lms/v1/courses/101/syllabus'),
        );
        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        const body = (await save).postDataJSON();
        assert.equal(body.items.length, 1);
        assert.deepEqual(body.items[0].occurrences, []);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

function sessionWithPastedZoom() {
    return unitFixture(11, 'Unit one', {
        zoom_join_url: 'https://zoom.us/j/111222333',
        zoom_passcode: 'pass123',
    });
}

test('a session whose Zoom meeting is created on save sends no pasted link or passcode', async () => {
    const wizard = await openWizard(harness, initialState([sessionWithPastedZoom()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        assert.equal(await showsText(page, 'https://zoom.us/j/111222333'), true);
        await page.getByLabel('Auto-create Zoom Meeting').click();
        const save = page.waitForRequest(
            (request) =>
                request.method() === 'POST' &&
                new URL(request.url()).pathname.endsWith('/iarf-lms/v1/courses/101/syllabus'),
        );
        await page.getByRole('button', { name: 'Save plan', exact: true }).click();
        const session = (await save).postDataJSON().items[0];
        assert.equal(session.generate_zoom, true);
        assert.equal(session.manual_zoom_url, '');
        assert.equal(session.manual_zoom_passcode, '');
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('ticking Auto-create Zoom Meeting says that a pasted link will be replaced', async () => {
    const wizard = await openWizard(harness, initialState([sessionWithPastedZoom()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByLabel('Auto-create Zoom Meeting').click();
        await page
            .getByText(
                'A pasted meeting link is replaced by the Zoom meeting created when you save.',
            )
            .waitFor();
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

function sessionWithLink() {
    return unitFixture(11, 'Unit one', {
        attachments: [
            {
                id: 31,
                title: 'Reading',
                url: 'https://example.org/reading',
                context: 'link',
                library_sync_mode: 'owned',
                document_options: [],
            },
        ],
    });
}

test('a copied link keeps its field while its address is typed', async () => {
    const wizard = await openWizard(harness, initialState([sessionWithLink()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Unit one: actions' }).click();
        await page.getByRole('menuitem', { name: 'Duplicate' }).click();
        await page.getByRole('button', { name: 'Unit one (Copy)', exact: true }).click();
        const materialZones = page.getByRole('button', { name: 'Materials', exact: true });
        await materialZones.nth(0).click();
        await materialZones.nth(1).click();
        await page.locator('input[placeholder="https://"]').nth(1).click();
        await page.evaluate(() => {
            document.querySelectorAll('input[placeholder="https://"]')[1].dataset.kept = 'yes';
        });
        await page.keyboard.press('End');
        await page.keyboard.type('/next');
        const field = await page.evaluate(() => {
            const node = document.querySelectorAll('input[placeholder="https://"]')[1];
            return {
                kept: node?.dataset.kept === 'yes',
                focused: document.activeElement === node,
                value: node?.value,
            };
        });
        assert.deepEqual(field, {
            kept: true,
            focused: true,
            value: 'https://example.org/reading/next',
        });
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

// Starts a session video upload and holds it, so it is still being sent when the test acts.
async function startSessionVideo() {
    const state = initialState([unitFixture(11, 'Unit one')]);
    const wizard = await openWizard(harness, state, {
        step: 2,
        open: 11,
        ready: 'Unit one',
        extra: (route, request, pathname) => {
            if (request.method() === 'POST' && pathname.endsWith('/media-uploads/file'))
                return undefined;
            return null;
        },
    });
    const { page } = wizard;
    await page.getByRole('button', { name: /^(Recording|Lesson video)$/ }).click();
    const sent = page.waitForRequest(
        (request) => request.method() === 'POST' && request.url().includes('/media-uploads/file'),
    );
    await page.locator('input[type="file"][accept="video/*"]').setInputFiles({
        name: 'lesson.mp4',
        mimeType: 'video/mp4',
        buffer: Buffer.from('video'),
    });
    await sent;
    await page.getByText('Uploading File').first().waitFor();
    return wizard;
}

test('a session video that is still being sent counts as unsaved work', async () => {
    const wizard = await startSessionVideo();
    try {
        const dirty = await wizard.page.evaluate(() => window.dirtyReports.at(-1));
        assert.equal(dirty, true);
    } finally {
        await wizard.close();
    }
});

test('leaving the page while a session video is being sent asks the browser first', async () => {
    const wizard = await startSessionVideo();
    try {
        await wizard.page.reload({ waitUntil: 'commit' }).catch(() => undefined);
        await new Promise((resolve) => setTimeout(resolve, 500));
        assert.deepEqual(wizard.dialogs, ['beforeunload']);
    } finally {
        await wizard.close();
    }
});

test('the session video can be chosen from the keyboard', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: /^(Recording|Lesson video)$/ }).click();
        const field = page.locator('input[type="file"][accept="video/*"]');
        await field.focus();
        const reachable = await field.evaluate(
            (node) => document.activeElement === node && getComputedStyle(node).display !== 'none',
        );
        assert.equal(reachable, true);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

const BOTH_QUESTION =
    'The file is still being sent and the form has unsaved changes. Leaving now stops the upload and discards the changes.';

test('a session whose YouTube video is still being prepared says so and offers a check', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        assert.equal(await page.getByRole('button', { name: 'Check again' }).count(), 0);
        await page.evaluate(() => {
            const user = Number(window.IARF_Settings?.user_id || 0);
            localStorage.setItem(
                `iarf:lms:youtube-pending:${user}:101:syllabus:11`,
                JSON.stringify({
                    course_id: 101,
                    entity_type: 'syllabus',
                    entity_id: 11,
                    role: 'main',
                    language: 'en',
                    timeline_group: 'original',
                    library_version_id: 501,
                    provider_ref: 'abcdefghijk',
                }),
            );
            window.dispatchEvent(new Event('iarf:youtube-receipt-change'));
        });
        await page.getByText('YouTube is still preparing the video', { exact: false }).waitFor();
        await page.getByRole('button', { name: 'Check again' }).waitFor();
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('leaving a step while a file is sent asks once, about the upload alone when the form is saved', async () => {
    const wizard = await startSessionVideo();
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Change the time zone' }).first().click();
        await page.getByText('Leave while the upload runs?').waitFor();
        await page
            .getByText('The file is still being sent. Leaving now stops the upload.')
            .waitFor();
        await page.getByRole('button', { name: 'Stay here' }).click();
        await page.getByPlaceholder('Session Title').waitFor();
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('leaving a step while a file is sent and the form has unsaved edits asks once, for both', async () => {
    const wizard = await startSessionVideo();
    try {
        const { page } = wizard;
        await page.getByPlaceholder('Session Title').fill('Unit one edited');
        await page.getByRole('button', { name: 'Change the time zone' }).first().click();
        await page.getByText('Leave while the upload runs?').waitFor();
        await page.getByText(BOTH_QUESTION).waitFor();
        await page.getByRole('button', { name: 'Stay here' }).click();
        await page.getByPlaceholder('Session Title').waitFor();
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('following a link while a file is sent and the form has unsaved edits asks once, for both', async () => {
    const wizard = await startSessionVideo();
    try {
        const { page } = wizard;
        await page.getByPlaceholder('Session Title').fill('Unit one edited');
        await page.evaluate(() => {
            const link = document.createElement('a');
            link.id = 'elsewhere';
            link.href = '/network/elsewhere';
            link.textContent = 'Elsewhere';
            document.body.append(link);
        });
        await page.locator('#elsewhere').click();
        await page.getByText(BOTH_QUESTION).waitFor();
        assert.equal(await page.getByText('Leave while the upload runs?').count(), 1);
        await page.getByRole('button', { name: 'Stay here' }).click();
        await page.getByPlaceholder('Session Title').waitFor();
        assert.equal(new URL(page.url()).pathname.endsWith('/courses/101/edit'), true);
    } finally {
        await wizard.close();
    }
});

test('Enter in the time zone picker chooses the zone and never submits the course form', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
    });
    try {
        const { page, requests } = wizard;
        await page.evaluate(() => {
            window.courseFormSubmits = 0;
            document.addEventListener('submit', () => (window.courseFormSubmits += 1), true);
        });
        const zone = page.getByLabel('Course Timezone');
        await zone.fill('Warsaw');
        await zone.press('Enter');
        await zone.press('Enter');
        assert.equal(await page.evaluate(() => window.courseFormSubmits), 0);
        assert.match(await zone.inputValue(), /Warsaw/);
        assert.deepEqual(
            requests.filter(
                (request) =>
                    request.method !== 'GET' &&
                    request.pathname.startsWith('iarf-lms/v1/courses/101'),
            ),
            [],
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('each time in a session has a name of its own for its title field', async () => {
    const wizard = await openWizard(harness, initialState([repeatedSession()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        assert.equal(
            await page.getByRole('textbox', { name: 'Name of time 2' }).inputValue(),
            'Time two',
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('the course description editor is named for screen readers', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
    });
    try {
        const { page } = wizard;
        assert.equal(
            await page.getByRole('textbox', { name: 'Description', exact: true }).count(),
            1,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a session description editor is named for screen readers', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: /Short description/ }).click();
        assert.equal(
            await page.getByRole('textbox', { name: 'Session Description', exact: true }).count(),
            1,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test("a time's recording can be chosen from the keyboard", async () => {
    const wizard = await openWizard(harness, initialState([repeatedSession()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        const input = page
            .locator('label', { hasText: 'Upload Recording' })
            .nth(1)
            .locator('input[type="file"]');
        await input.focus();
        assert.equal(
            await input.evaluate(
                (node) =>
                    node === document.activeElement && getComputedStyle(node).display !== 'none',
            ),
            true,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('the contributor picker in a time is named for screen readers', async () => {
    const state = initialState([repeatedSession()]);
    state.courseExtra = {
        contributors: [
            { library_author_id: 5, role: 'instructor', name: 'Ada Lovelace' },
            { library_author_id: 6, role: 'speaker', name: 'Grace Hopper' },
        ],
    };
    const wizard = await openWizard(harness, state, { step: 2, open: 11, ready: 'Unit one' });
    try {
        const { page } = wizard;
        assert.ok(
            (await page
                .getByRole('combobox', { name: 'Add a contributor from the course public team' })
                .count()) >= 1,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('removing a saved time asks first, names it, and keeps it when the answer is no', async () => {
    const wizard = await openWizard(harness, initialState([repeatedSession()]), {
        step: 2,
        open: 11,
        ready: 'Unit one',
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Remove time 2' }).click();
        await page.getByText('Remove time 2?').waitFor();
        await page.getByRole('button', { name: 'Cancel' }).click();
        await page.getByText('Remove time 2?').waitFor({ state: 'detached' });
        assert.equal(await showsText(page, 'Time two'), true);
        await page.getByRole('button', { name: 'Remove time 2' }).click();
        await page.getByRole('button', { name: 'Remove time', exact: true }).click();
        await page.getByRole('button', { name: 'Remove time 2' }).waitFor({ state: 'detached' });
        assert.equal(await showsText(page, 'Time two'), false);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a copy of a session stays in the section of the session it was copied from', async () => {
    const section = (id, title, unitIds) => ({ id, title, description: '', unit_ids: unitIds });
    const wizard = await openWizard(
        harness,
        initialState(
            [unitFixture(11, 'Unit x'), unitFixture(12, 'Unit a')],
            [section(1, 'One', [11]), section(2, 'Two', [12])],
        ),
        { step: 2, open: 11, ready: 'Unit x' },
    );
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Unit a: actions' }).click();
        await page.getByRole('menuitem', { name: 'Duplicate' }).click();
        await page.getByRole('button', { name: 'Unit a: actions' }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        await page.getByRole('button', { name: 'Delete session' }).click();
        await page.getByRole('button', { name: 'Unit a: actions' }).waitFor({ state: 'detached' });
        const sectionOfCopy = await page.evaluate(() => {
            let heading = '';
            for (const node of document.querySelectorAll(
                'button[aria-expanded], span, p, div, input',
            )) {
                const text = node.textContent?.trim() ?? '';
                // The copy's own row is a button too, so it is checked before the headings.
                if (text === 'Unit a (Copy)' || node.value === 'Unit a (Copy)') return heading;
                if (node.matches('button[aria-expanded]') && /^(One|Two)\b/.test(text))
                    heading = text;
            }
            return null;
        });
        assert.match(sectionOfCopy ?? '', /^Two\b/);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a session added at the end of a collapsed section opens that section', async () => {
    const section = (id, title, unitIds) => ({ id, title, description: '', unit_ids: unitIds });
    const wizard = await openWizard(
        harness,
        initialState(
            [unitFixture(11, 'Unit x'), unitFixture(12, 'Unit a')],
            [section(1, 'One', [11]), section(2, 'Two', [12])],
        ),
        { step: 2, open: 11, ready: 'Unit x' },
    );
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: /^Two/ }).first().click();
        await page.getByRole('button', { name: /^\+ Add \w+ at the end$/ }).click();
        // The new session is the second title field and takes the focus once it is drawn.
        await page.waitForFunction(() => document.activeElement?.placeholder === 'Session Title');
        assert.equal(
            await page.evaluate(() =>
                [...document.querySelectorAll('input[placeholder="Session Title"]')].indexOf(
                    document.activeElement,
                ),
            ),
            1,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a session without a title stops the plan save, opens that session and says which one it is', async () => {
    const wizard = await openWizard(
        harness,
        initialState([unitFixture(11, 'Unit one'), unitFixture(12, '')]),
        { step: 2, open: 11, ready: 'Unit one' },
    );
    try {
        const { page, requests } = wizard;
        await page.getByPlaceholder('Session Title').first().fill('Unit one edited');
        await page.getByRole('button', { name: 'Save plan' }).click();
        await page.getByText('Session 2 needs a title').waitFor();
        await page.waitForFunction(() => document.activeElement?.placeholder === 'Session Title');
        assert.equal(
            await page.evaluate(() =>
                [...document.querySelectorAll('input[placeholder="Session Title"]')].indexOf(
                    document.activeElement,
                ),
            ),
            1,
        );
        assert.equal(
            requests.filter(
                (request) => request.method === 'POST' && request.pathname.endsWith('/syllabus'),
            ).length,
            0,
        );
        await page.getByPlaceholder('Session Title').nth(1).fill('Unit two');
        await page.getByText('Session 2 needs a title').waitFor({ state: 'detached' });
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('the translation notice is shown to administrators only, and names no migration', async () => {
    const notice = 'Languages and translation are turned off on this site.';
    const author = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
    });
    try {
        assert.equal(await author.page.getByText(/Languages (and|&) translation/).count(), 0);
        assert.deepEqual(author.errors, []);
    } finally {
        await author.close();
    }
    const admin = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
        admin: true,
    });
    try {
        await admin.page.getByText(notice).waitFor();
        assert.equal(
            await admin.page.getByRole('link', { name: 'Open language settings' }).count(),
            1,
        );
        assert.deepEqual(admin.errors, []);
    } finally {
        await admin.close();
    }
});

// A duplicate check answers at once; the create request is held until the test lets it go.
const duplicateCheck = (route, request, pathname) => {
    if (request.method() !== 'POST' || pathname !== 'iarf-lms/v1/library/authors') return null;
    if (request.postDataJSON().apply) return undefined;
    return route
        .fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                dry_run: true,
                likely_duplicates: [{ id: 5, name: 'Ada L.' }],
                network_mapping_conflict: null,
            }),
        })
        .then(() => true);
};

test('a changed name drops the duplicate check of the earlier name, so the canonical author needs a new one', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
        extra: duplicateCheck,
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Create a missing author' }).click();
        await page.getByPlaceholder('Public name').fill('Ada');
        await page.getByRole('button', { name: 'Preview duplicates' }).click();
        await page.getByRole('button', { name: 'Create canonical author' }).waitFor();
        await page.getByPlaceholder('Public name').fill('Ada Lovelace');
        assert.equal(await page.getByText('Duplicate preview').count(), 0);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('the canonical author cannot be created twice while the first request runs', async () => {
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
        extra: duplicateCheck,
    });
    try {
        const { page } = wizard;
        await page.getByRole('button', { name: 'Create a missing author' }).click();
        await page.getByPlaceholder('Public name').fill('Ada Lovelace');
        await page.getByRole('button', { name: 'Preview duplicates' }).click();
        const create = page.getByRole('button', { name: 'Create canonical author' });
        await create.waitFor();
        await create.click();
        await page.waitForFunction(() =>
            [...document.querySelectorAll('button')].some(
                (button) =>
                    button.textContent.trim() === 'Create canonical author' && button.disabled,
            ),
        );
        assert.equal(await create.isDisabled(), true);
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a session with no title in a folded section opens that section and says which session needs a title', async () => {
    const section = (id, title, unitIds) => ({ id, title, description: '', unit_ids: unitIds });
    const wizard = await openWizard(
        harness,
        initialState(
            [unitFixture(11, 'Unit one'), unitFixture(12, '')],
            [section(1, 'One', [11]), section(2, 'Two', [12])],
        ),
        { step: 2, open: 11, ready: 'Unit one' },
    );
    try {
        const { page, requests } = wizard;
        const folded = page.getByRole('button', { name: /^Two/ }).first();
        await folded.click();
        assert.equal(await folded.getAttribute('aria-expanded'), 'false');
        await page.getByPlaceholder('Session Title').first().fill('Unit one edited');
        await page.getByRole('button', { name: 'Save plan' }).click();
        await page.getByRole('alert').getByText('Session 2 needs a title').waitFor();
        assert.equal(await folded.getAttribute('aria-expanded'), 'true');
        await page.waitForFunction(() => document.activeElement?.placeholder === 'Session Title');
        assert.equal(
            await page.evaluate(() =>
                [...document.querySelectorAll('input[placeholder="Session Title"]')].indexOf(
                    document.activeElement,
                ),
            ),
            1,
        );
        assert.equal(
            requests.filter(
                (request) => request.method === 'POST' && request.pathname.endsWith('/syllabus'),
            ).length,
            0,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a session moved down into a folded section opens that section', async () => {
    const section = (id, title, unitIds) => ({ id, title, description: '', unit_ids: unitIds });
    const wizard = await openWizard(
        harness,
        initialState(
            [unitFixture(11, 'Unit x'), unitFixture(12, 'Unit a')],
            [section(1, 'One', [11]), section(2, 'Two', [12])],
        ),
        { step: 2, open: 11, ready: 'Unit x' },
    );
    try {
        const { page } = wizard;
        const second = page.getByRole('button', { name: 'Unit a: actions' });
        await second.waitFor();
        await page.getByRole('button', { name: /^Two/ }).first().click();
        await second.waitFor({ state: 'hidden' });
        await page.getByRole('button', { name: 'Unit x: actions' }).click();
        await page.getByRole('menuitem', { name: 'Move down' }).click();
        await second.waitFor();
        await page.getByRole('button', { name: 'Unit x: actions' }).waitFor();
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a course with a translator among its people can be saved, and keeps the role', async () => {
    const state = initialState([unitFixture(11, 'Unit one')]);
    state.courseExtra = {
        type: 'live',
        contributors: [
            {
                library_author_id: 5,
                name: 'Ada Lovelace',
                role: 'translator',
                sort_order: 0,
                entity_type: 'person',
            },
        ],
    };
    const wizard = await openWizard(harness, state, { step: 1 });
    try {
        const { page } = wizard;
        const role = page.getByLabel('Public role');
        assert.equal(await role.inputValue(), 'translator');
        assert.equal(await role.locator('option:checked').innerText(), 'Translator');
        await page.locator('input[name="title"]').fill('First course, revised');
        const save = page.waitForRequest(
            (request) =>
                request.method() !== 'GET' &&
                new URL(request.url()).pathname.endsWith('/iarf-lms/v1/courses/101'),
        );
        await page.getByRole('button', { name: 'Save details' }).click();
        const body = (await save).postDataJSON();
        assert.equal(body.title, 'First course, revised');
        assert.equal(body.contributors[0].role, 'translator');
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a course that the form refuses says that nothing was saved and what to check', async () => {
    const state = initialState([unitFixture(11, 'Unit one')]);
    state.courseExtra = { type: 'live', header_layout: 'diagonal' };
    const wizard = await openWizard(harness, state, { step: 1 });
    try {
        const { page } = wizard;
        await page.locator('input[name="title"]').fill('First course, revised');
        await page.getByRole('button', { name: 'Save details' }).click();
        await page.getByText('Nothing was saved. Please check: header layout.').first().waitFor();
        assert.equal(
            wizard.requests.some(
                (request) =>
                    request.method !== 'GET' && request.pathname === 'iarf-lms/v1/courses/101',
            ),
            false,
        );
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('Delete Course is offered only for a course that was never published', async () => {
    const open = async (published) => {
        const state = initialState([unitFixture(11, 'Unit one')]);
        if (published) state.courseExtra = { published_revision: 4 };
        return openWizard(harness, state, { step: 3, ready: null });
    };
    const draft = await open(false);
    try {
        await draft.page.getByRole('button', { name: 'Delete Course' }).waitFor();
    } finally {
        await draft.close();
    }
    const published = await open(true);
    try {
        await published.page
            .getByText('A course that has been published cannot be deleted.', { exact: false })
            .waitFor();
        assert.equal(
            await published.page.getByRole('button', { name: 'Delete Course' }).count(),
            0,
        );
    } finally {
        await published.close();
    }
});

const presetOrganiser = { library_author_id: 61, name: 'Preset Organiser' };
const libraryAnswer = {
    user_id: 1,
    timezone: 'UTC',
    feature_flags: {},
    lms_features: {},
    connections: { library: true, google_drive: true, zoom: true, youtube_upload: true },
    default_organiser: presetOrganiser,
};

/** Keeps the settings answer back until the test opens the gate, so the form is read first. */
function gatedSettings() {
    const gate = { open: false, waiting: [] };
    const extra = (route, request, pathname) => {
        if (request.method() !== 'GET' || pathname !== 'iarf-lms/v1/settings') return null;
        const answer = () =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(libraryAnswer),
            });
        if (gate.open) return answer();
        return new Promise((resolve) => gate.waiting.push(() => resolve(answer())));
    };
    const openGate = () => {
        gate.open = true;
        gate.waiting.splice(0).forEach((send) => send());
    };
    return { extra, openGate };
}

/** Whether the preset organiser is listed, once the settings have arrived. */
const organiserShown = (page) =>
    page
        .getByText(presetOrganiser.name)
        .first()
        .waitFor({ timeout: 5000 })
        .then(
            () => true,
            () => false,
        );

const courseReads = (wizard) =>
    wizard.requests.filter(
        (request) => request.method === 'GET' && request.pathname === 'iarf-lms/v1/courses/101',
    ).length;

// The settings answer used to reset a changed title on a course whose read had no content revision.
for (const contentRevision of [91, 0]) {
    test(`a preset organiser that arrives after the title was changed keeps the title and fills the organisers (content revision ${contentRevision})`, async () => {
        const settings = gatedSettings();
        const state = initialState([unitFixture(11, 'Unit one')]);
        state.contentRevision = contentRevision;
        const wizard = await openWizard(harness, state, { step: 1, extra: settings.extra });
        try {
            const { page } = wizard;
            await page.locator('#course-title').fill('Edited title');
            await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
            settings.openGate();
            // The organiser is listed only once the settings have been applied, so the title is read after that.
            const shown = await organiserShown(page);
            assert.equal(
                await page.locator('#course-title').inputValue(),
                'Edited title',
                'the title keeps the words the author typed',
            );
            assert.equal(shown, true, 'the preset organiser is listed');
            assert.deepEqual(wizard.errors, []);
        } finally {
            await wizard.close();
        }
    });
}

for (const contentRevision of [91, 0]) {
    test(`a later read of the course keeps the title being typed (content revision ${contentRevision})`, async () => {
        const state = initialState([unitFixture(11, 'Unit one')]);
        state.contentRevision = contentRevision;
        const wizard = await openWizard(harness, state, { step: 1 });
        try {
            const { page } = wizard;
            await page.locator('#course-title').fill('Edited title');
            await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
            const reads = courseReads(wizard);
            state.courseExtra = { title: 'Title from the server' };
            await page.evaluate(() =>
                window.queryClient.invalidateQueries({ queryKey: ['lms-course'] }),
            );
            await page.waitForTimeout(300);
            assert.ok(courseReads(wizard) > reads, 'the course was read again');
            assert.equal(await page.locator('#course-title').inputValue(), 'Edited title');
            assert.deepEqual(wizard.errors, []);
        } finally {
            await wizard.close();
        }
    });
}

test('a preset organiser that arrives late is a baseline, so the page is not marked as edited', async () => {
    const settings = gatedSettings();
    const wizard = await openWizard(harness, initialState([unitFixture(11, 'Unit one')]), {
        step: 1,
        extra: settings.extra,
    });
    try {
        settings.openGate();
        assert.equal(await organiserShown(wizard.page), true, 'the preset organiser is listed');
        const reports = await wizard.page.evaluate(() => window.dirtyReports);
        assert.equal(reports.includes(true), false, 'the preset is not an edit');
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a later read of the course that brings no organisers keeps the preset organiser', async () => {
    const settings = gatedSettings();
    const state = initialState([unitFixture(11, 'Unit one')]);
    const wizard = await openWizard(harness, state, { step: 1, extra: settings.extra });
    try {
        const { page } = wizard;
        settings.openGate();
        assert.equal(await organiserShown(page), true, 'the preset organiser is listed');
        // The course changes on the server, so the read is taken again and the form hydrates from it.
        const reads = courseReads(wizard);
        state.contentRevision += 1;
        await page.evaluate(() =>
            window.queryClient.invalidateQueries({ queryKey: ['lms-course'] }),
        );
        await page.waitForTimeout(300);
        assert.ok(courseReads(wizard) > reads, 'the course was read again');
        assert.equal(await organiserShown(page), true, 'the later read keeps the organiser');
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});

test('a new course takes the preset organiser when the settings arrive after its title was typed', async () => {
    const settings = gatedSettings();
    const wizard = await openWizard(harness, initialState([]), {
        step: 1,
        newCourse: true,
        extra: settings.extra,
    });
    try {
        const { page } = wizard;
        await page.locator('#course-title').fill('New course');
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
        settings.openGate();
        assert.equal(await organiserShown(page), true, 'the preset organiser is listed');
        assert.equal(await page.locator('#course-title').inputValue(), 'New course');
        assert.deepEqual(wizard.errors, []);
    } finally {
        await wizard.close();
    }
});
