import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The list of a session's texts, from source in a real browser: moving, deleting and placing a
// text. The page routes are stand-ins that keep the server's rules: the full order of a session,
// the course revision a change was made on, and a refusal while a publication runs.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

const entry = `
    import React, { useState } from 'react';
    import { createRoot } from 'react-dom/client';
    import { MemoryRouter } from 'react-router';
    import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
    import UnitTexts from './src/features/lms/pages/CourseWizard/plan/UnitTexts.tsx';
    const flags = new URLSearchParams(location.search);
    const text = (id, title, syllabus_id = 10) => ({ id, title, syllabus_id, sort_order: id, reading_minutes: 2, word_count: 300 });
    window.store = {
        revision: 7,
        publishing: flags.has('publishing'),
        texts: [text(1, 'First reading'), text(2, 'Second reading'), text(3, 'Third reading')],
        stray: flags.has('stray') ? [{ id: 9, title: 'Lost reading' }] : [],
        calls: [],
    };
    function Fixture() {
        const [shown, setShown] = useState(() => structuredClone(window.store));
        const [moved, setMoved] = useState(null);
        // The course editor makes the list anew with every revision, so the key does too.
        return (<>
            <span role="status">{moved?.message}</span>
            <UnitTexts
                key={shown.revision}
                movedText={moved}
                onMoved={setMoved}
                course={{ id: 1, slug: 'course', status: flags.has('published') ? 'published' : 'draft', published_revision: 5 }}
                revision={shown.revision}
                unitId={10}
                texts={shown.texts}
                strayTexts={shown.stray}
                planDirty={flags.has('dirty')}
                unitNoun="session"
                onRevision={async () => {
                    await new Promise((resolve) => setTimeout(resolve, 50));
                    setShown(structuredClone(window.store));
                }}
            />
        </>);
    }
    createRoot(document.getElementById('root')).render(
        <MemoryRouter><Fixture /><FeedbackHost /></MemoryRouter>,
    );
`;

const standIns = `
    const refuse = (code) => Promise.reject(Object.assign(new Error(code), { isAxiosError: true, response: { status: 409, data: { code, message: 'Refused: ' + code } } }));
    const write = (name, input, apply) => {
        const store = window.store;
        store.calls.push({ name, ...input });
        if (input.expected_revision !== store.revision) return refuse('course_revision_conflict');
        if (store.publishing && !input.supersede_candidate) return refuse('publication_candidate_active');
        store.publishing = false;
        apply(store);
        store.revision += 1;
        return Promise.resolve({ content_revision: store.revision });
    };
    export const reorderCoursePages = (course, unit, input) =>
        input.page_ids.length !== window.store.texts.length
            ? refuse('invalid_page_order')
            : write('order', input, (store) => { store.texts = input.page_ids.map((id) => store.texts.find((text) => text.id === id)); });
    export const deleteCoursePage = (course, id, input) =>
        write('delete', { id, ...input }, (store) => {
            store.texts = store.texts.filter((text) => text.id !== id);
            store.stray = store.stray.filter((text) => text.id !== id);
        });
    export const updateCoursePage = (course, id, input) =>
        write('update', { id, ...input }, (store) => {
            const text = store.stray.find((candidate) => candidate.id === id);
            store.stray = store.stray.filter((candidate) => candidate.id !== id);
            store.texts.push({ ...text, syllabus_id: input.syllabus_id, reading_minutes: 1, word_count: 100 });
        });
    export const createCoursePage = () => refuse('not_in_this_test');
    export const pageApiError = (error) => error?.response ? { status: error.response.status, ...error.response.data } : null;
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-unit-texts-'));
    await build({
        stdin: {
            contents: entry,
            resolveDir: root,
            sourcefile: 'unit-texts-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'course-page-routes',
                setup(b) {
                    b.onResolve({ filter: /^@\/api\/lms\/pages$/ }, () => ({
                        path: 'pages',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^pages$/, namespace: 'fixture' }, () => ({
                        contents: standIns,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    const page = `<!doctype html><html lang="en-GB"><head><meta charset="utf-8"></head><body><div id="root"></div><script>window.IARF_Settings={user_id:1,root:'/wp-json/',app_root:'/network'};${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`;
    server = createServer(async (request, response) => {
        if (new URL(request.url, 'http://localhost').pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(page);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

async function withTexts(query, work) {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    try {
        await page.goto(`${origin}/${query}`);
        const act = async (title, action) => {
            await page.getByRole('button', { name: `Actions for ${title}` }).click();
            await page.getByRole('menuitem', { name: action, exact: true }).click();
        };
        const shown = () => page.locator('ul').first().locator('li .truncate').allInnerTexts();
        const becomes = async (titles) => {
            await page.waitForFunction(
                (expected) =>
                    [...document.querySelectorAll('ul')[0].querySelectorAll('li .truncate')]
                        .map((node) => node.textContent)
                        .join('|') === expected,
                titles.join('|'),
            );
        };
        await work({
            page,
            act,
            shown,
            becomes,
            calls: () => page.evaluate(() => window.store.calls),
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
}

test('a text moves up and down, twice in a row, and the move is announced', async () => {
    await withTexts('', async ({ page, act, becomes, calls }) => {
        await act('First reading', 'Move down');
        await becomes(['Second reading', 'First reading', 'Third reading']);
        await page.getByText('“First reading” is now text 2 of 3.').waitFor();
        await page.waitForFunction(
            () => document.activeElement.getAttribute('aria-label') === 'Actions for First reading',
        );
        await act('First reading', 'Move down');
        await becomes(['Second reading', 'Third reading', 'First reading']);
        assert.deepEqual(await calls(), [
            { name: 'order', page_ids: [2, 1, 3], expected_revision: 7 },
            { name: 'order', page_ids: [2, 3, 1], expected_revision: 8 },
        ]);
        await page.getByRole('button', { name: 'Actions for First reading' }).click();
        assert.equal(await page.getByRole('menuitem', { name: 'Move down' }).isDisabled(), true);
    });
});

test('deleting asks first and says what learners keep', async () => {
    await withTexts('?published', async ({ page, act, shown, becomes, calls }) => {
        await act('Second reading', 'Delete');
        const dialog = page.getByRole('alertdialog', { name: 'Delete “Second reading”?' });
        await dialog.getByText('Learners keep the published version').waitFor();
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        assert.equal((await shown()).length, 3);
        assert.deepEqual(await calls(), []);
        await act('Second reading', 'Delete');
        await dialog.getByRole('button', { name: 'Delete text' }).click();
        await becomes(['First reading', 'Third reading']);
        assert.deepEqual(await calls(), [{ name: 'delete', id: 2, expected_revision: 7 }]);
    });
});

test('while a publication runs, a change goes through only after a second yes', async () => {
    await withTexts('?publishing', async ({ page, act, shown, becomes, calls }) => {
        await act('Third reading', 'Move up');
        await page.getByRole('button', { name: 'Keep waiting' }).click();
        await page.getByRole('alertdialog').waitFor({ state: 'detached' });
        assert.deepEqual(await shown(), ['First reading', 'Second reading', 'Third reading']);
        await act('Third reading', 'Move up');
        await page.getByRole('button', { name: 'Change and cancel the publication' }).click();
        await becomes(['First reading', 'Third reading', 'Second reading']);
        assert.equal((await calls()).at(-1).supersede_candidate, true);
    });
});

test('a text of a deleted session can be placed again', async () => {
    await withTexts('?stray', async ({ page, becomes, calls }) => {
        await page.getByRole('button', { name: 'Move “Lost reading” here' }).click();
        await becomes(['First reading', 'Second reading', 'Third reading', 'Lost reading']);
        assert.equal(await page.getByText('These texts belonged to').count(), 0);
        assert.deepEqual(await calls(), [
            { name: 'update', id: 9, syllabus_id: 10, expected_revision: 7 },
        ]);
    });
});

test('with unsaved changes in the plan, the texts wait', async () => {
    await withTexts('?dirty&stray', async ({ page }) => {
        for (const name of [
            'Actions for First reading',
            'Move “Lost reading” here',
            'Delete “Lost reading”',
            '+ Add a text',
        ])
            assert.equal(await page.getByRole('button', { name }).isDisabled(), true, name);
    });
});
