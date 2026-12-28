import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The documents added in a meeting draft are kept off the calendar unless the person ticks the box,
// and the box is clear again after each addition. A meeting type may tick it for some kinds of document. The real documents section runs in a DOM.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

let dom, app, root, container, createRoot, client;

before(async () => {
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.DOMParser = dom.window.DOMParser;
    ({ createRoot } = require('react-dom/client'));
    window.wp = {
        i18n: {
            __: (text) => text,
            _x: (text) => text,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `export { MeetingDraftDocuments } from './features/groups/components/meetings/MeetingDraftDocuments.tsx';`,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-draft-documents-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom', '@tanstack/react-query'],
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
});

after(async () => {
    dom?.window.close();
});

async function render(setArtifacts, typeId = 0) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    // A site with Drive connected, as the LMS settings answer it.
    const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');
    client = new QueryClient();
    client.setQueryData(['lms-settings'], { connections: { google_drive: true } });
    client.setQueryData(
        ['group-meeting-types', 7],
        [{ id: 3, default_shared_artifacts: ['agenda', 'recording'] }],
    );
    await act(async () =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(app.MeetingDraftDocuments, {
                    groupId: 7,
                    typeId,
                    storageProvider: 'gdrive',
                    gdriveParentId: '',
                    createAgenda: false,
                    folders: [],
                    artifacts: [],
                    setArtifacts,
                    onDirty: () => {},
                    onStorageProviderChange: () => {},
                    onParentFolderChange: () => {},
                    onCreateAgendaChange: () => {},
                }),
            ),
        ),
    );
}

const labelled = (text) =>
    [...container.querySelectorAll('label')]
        .find((label) => label.textContent.includes(text))
        .querySelector('input');

const addButton = () =>
    [...container.querySelectorAll('button')].find((button) =>
        button.textContent.includes('Add Document to List'),
    );

async function click(element) {
    await act(async () => element.click());
}

test('a document added in the draft is shared with the calendar only when its box is ticked', async () => {
    // The section hands its list to the setter as an updater; applying it to an empty list gives the
    // documents added by that one click.
    const added = [];
    await render((next) => added.push(typeof next === 'function' ? next([]) : next));
    try {
        const box = () => labelled('Share with calendar export');
        assert.equal(box().checked, false, 'the box starts clear');

        await click(addButton());
        assert.equal(
            added.at(-1)[0].shared_with_calendar,
            false,
            'an unticked document stays off the calendar',
        );
        assert.equal(box().checked, false, 'the box is clear again after an addition');

        await click(box());
        assert.equal(box().checked, true, 'the box can be ticked');
        await click(addButton());
        assert.equal(added.at(-1)[0].shared_with_calendar, true, 'a ticked document is shared');
    } finally {
        await act(async () => root.unmount());
        client.clear(); // Its timers would otherwise keep the test process alive.
        container.remove();
    }
});

test('the type of the meeting ticks the box for the kinds it shares, and a choice stays a choice', async () => {
    const added = [];
    await render((next) => added.push(typeof next === 'function' ? next([]) : next), 3);
    try {
        const box = () => labelled('Share with calendar export');
        const kind = async (value) => {
            const select = [...container.querySelectorAll('select')].find((one) =>
                one.querySelector('option[value="recording"]'),
            );
            const set = Object.getOwnPropertyDescriptor(
                window.HTMLSelectElement.prototype,
                'value',
            ).set;
            await act(async () => {
                set.call(select, value);
                select.dispatchEvent(new window.Event('change', { bubbles: true }));
            });
        };
        assert.equal(box().checked, true, 'an agenda is shared by this type');
        await kind('minutes');
        assert.equal(box().checked, false, 'minutes are not');
        await kind('recording');
        await click(addButton());
        assert.equal(added.at(-1)[0].shared_with_calendar, true, 'the document takes it over');

        await click(box());
        await kind('agenda');
        assert.equal(box().checked, false, 'a cleared box stays clear when the kind changes');
        await click(addButton());
        assert.equal(added.at(-1)[0].shared_with_calendar, false, 'and the document keeps it');
        assert.equal(box().checked, true, 'the next document starts from the type again');
    } finally {
        await act(async () => root.unmount());
        client.clear();
        container.remove();
    }
});
