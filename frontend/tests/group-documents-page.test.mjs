import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The group documents page over stand-ins for the documents API, the router and the feedback dialogs, so an
// upload can be held open, each answer can be given in turn, and the people who may manage documents can be told apart.
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const member = {
    id: 5,
    slug: 'choir',
    name: 'Choir',
    status: 'private',
    user_status: { is_member: true, is_admin: false, is_mod: false },
};
const manager = { ...member, user_status: { is_member: true, is_admin: true, is_mod: false } };
const moderator = { ...member, user_status: { is_member: true, is_admin: false, is_mod: true } };
// The server says with each item what this viewer may do with it; the page shows only that.
const listingFor = (rights) => ({
    files: [
        {
            id: 'f1',
            name: 'Minutes.pdf',
            type: 'file',
            modifiedTime: '2026-12-01T10:00:00Z',
            ...rights,
        },
        {
            id: 'd1',
            name: 'Archive',
            type: 'folder',
            modifiedTime: '2026-12-01T10:00:00Z',
            ...rights,
        },
    ],
    current: { id: null, name: 'Home' },
    ancestry: [],
});
const allRights = { can_change: true, can_share: true };
let rights = {};

let dom, screen, root, client, api, errors, moves, createRoot, finishUpload;
const previousGlobals = new Map();

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupDocuments } from './src/features/groups/pages/GroupDocuments';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^react-router$/ }, () => ({
                        path: 'router',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /^api$/, namespace: 'stand-in' }, () => ({
                        contents: 'module.exports = globalThis.groupDocsApi;',
                    }));
                    builder.onLoad({ filter: /^feedback$/, namespace: 'stand-in' }, () => ({
                        contents: 'module.exports = globalThis.feedbackStub;',
                    }));
                    builder.onLoad({ filter: /^router$/, namespace: 'stand-in' }, () => ({
                        contents: `module.exports = {
                            useOutletContext: () => globalThis.routerStub.context,
                            useLocation: () => ({ pathname: globalThis.routerStub.pathname }),
                            useNavigate: () => () => {},
                        };`,
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid',
    });
    dom.window.IARF_Settings = { app_root: '/network', is_site_admin: false };
    const i18n = {
        __: (text) => text,
        _x: (text) => text,
        _n: (one, many, count) => (count === 1 ? one : many),
        sprintf: (text, ...values) => {
            let next = 0;
            return text.replace(/%(\d+\$)?[sd]/g, (match, position) =>
                String(position ? values[parseInt(position, 10) - 1] : values[next++]),
            );
        },
        isRTL: () => false,
    };
    api = {
        getGroupDocs: async (_groupId, folderId) => (folderId ? { files: [] } : listingFor(rights)),
        uploadGroupDoc: async () => ({ uploaded: [], failed: [] }),
        deleteGroupDoc: async () => ({}),
        renameGroupDoc: async () => ({}),
        moveGroupDoc: async () => ({}),
        shareGroupDoc: async () => ({}),
        createGroupFolder: async () => ({}),
        createGroupGoogleFile: async () => ({}),
    };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        wp: { i18n },
        groupDocsApi: api,
        feedbackStub: {
            toast: { error: () => {}, success: () => {} },
            confirmDialog: async () => true,
            promptDialog: async () => null,
        },
        routerStub: { context: { group: member }, pathname: '/groups/choir/documents' },
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    dom.window.wp = { i18n };
    // React decides how to listen for typing when it loads, so the window has to exist first.
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    screen = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    client?.clear();
    errors = [];
    moves = [];
    rights = {};
    dom.window.IARF_Settings.is_site_admin = false;
    delete dom.window.IARF_Settings.upload_max_bytes;
    globalThis.routerStub.context = { group: member };
    Object.assign(api, {
        getGroupDocs: async (_groupId, folderId) => (folderId ? { files: [] } : listingFor(rights)),
        uploadGroupDoc: async () => ({ uploaded: [], failed: [] }),
        deleteGroupDoc: async () => ({}),
        renameGroupDoc: async () => ({}),
        moveGroupDoc: async (...args) => {
            moves.push(args);
            return {};
        },
    });
    globalThis.feedbackStub.toast.error = (message) => errors.push(message);
    globalThis.feedbackStub.confirmDialog = async () => true;
    globalThis.feedbackStub.promptDialog = async () => null;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    client = new screen.QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0, retry: false } },
    });
});

after(async () => {
    // A failing test must not leave an upload held open.
    finishUpload?.({ uploaded: [], failed: [] });
    await settle();
    await act(() => root?.unmount());
    client?.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));
const page = () => dom.window.document.body;

const show = async () => {
    await act(() =>
        root.render(
            React.createElement(
                screen.QueryClientProvider,
                { client },
                React.createElement(screen.GroupDocuments),
            ),
        ),
    );
    await settle();
};

const chooseFile = async (input, file) => {
    await act(() => {
        Object.defineProperty(input, 'files', { configurable: true, value: [file] });
        input.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
};

const chooseFiles = async (input, files) => {
    await act(() => {
        Object.defineProperty(input, 'files', { configurable: true, value: files });
        input.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
};

/** The innermost element showing a file's name, which both views use for the item. */
const fileLabel = (name) =>
    Array.from(page().querySelectorAll('*')).find(
        (element) => element.textContent === name && element.children.length === 0,
    );

const openMenu = async (name) => {
    await act(() =>
        fileLabel(name).dispatchEvent(
            new dom.window.MouseEvent('contextmenu', {
                bubbles: true,
                cancelable: true,
                clientX: 20,
                clientY: 30,
            }),
        ),
    );
    await settle();
};

const buttonTexts = () =>
    Array.from(page().querySelectorAll('button'))
        .map((button) => button.textContent.trim())
        .filter(Boolean);

const clickButton = async (label) => {
    await act(() =>
        Array.from(page().querySelectorAll('button'))
            .find((button) => button.textContent.trim() === label)
            .click(),
    );
    await settle();
};

const draggableItems = () => page().querySelectorAll('[draggable="true"]').length;

const MANAGEMENT = ['Copy Read-only Link', 'Rename', 'Delete'];

test('a document upload shows its control as busy until the file is stored', async () => {
    api.uploadGroupDoc = () => new Promise((resolve) => (finishUpload = resolve));
    await show();
    const input = page().querySelector('input[type="file"]');
    const control = input.closest('label');
    assert.equal(input.disabled, false);
    assert.equal(control.querySelector('.animate-spin') !== null, false);

    await chooseFile(input, new dom.window.File(['x'], 'Agenda.pdf'));
    await settle();
    assert.equal(input.disabled, true, 'another file cannot be picked while this one is sent');
    assert.ok(control.querySelector('.animate-spin'), 'the control shows that an upload runs');

    await act(() =>
        finishUpload({ uploaded: [{ id: 'f2', name: 'Agenda.pdf', type: 'file' }], failed: [] }),
    );
    await settle();
    assert.equal(input.disabled, false);
    assert.equal(control.querySelector('.animate-spin') !== null, false);
    assert.deepEqual(errors, []);
});

test('a member without rights to a file opens it but cannot rename, share, delete or drag it', async () => {
    await show();
    await openMenu('Minutes.pdf');
    assert.ok(buttonTexts().includes('Open in Drive'));
    for (const label of MANAGEMENT) {
        assert.equal(buttonTexts().includes(label), false, `a member is not offered ${label}`);
    }
    assert.equal(draggableItems(), 0, 'a member cannot drag items to move them');
});

test('in grid view a member gets the same limits', async () => {
    await show();
    await act(() => page().querySelector('button[title="Grid View"]').click());
    await settle();
    await openMenu('Minutes.pdf');
    assert.ok(buttonTexts().includes('Open in Drive'));
    for (const label of MANAGEMENT) {
        assert.equal(buttonTexts().includes(label), false, `a member is not offered ${label}`);
    }
    assert.equal(draggableItems(), 0);
});

test('a group administrator or moderator can rename, share, delete and move', async () => {
    rights = allRights;
    for (const group of [manager, moderator]) {
        globalThis.routerStub.context = { group };
        await show();
        await openMenu('Minutes.pdf');
        for (const label of MANAGEMENT) {
            assert.ok(
                buttonTexts().includes(label),
                `${label} is offered to ${group.user_status.is_mod ? 'a moderator' : 'an administrator'}`,
            );
        }
        assert.ok(draggableItems() > 0, 'items can be dragged to move them');
    }
});

test('a site administrator manages documents in a group they do not belong to', async () => {
    dom.window.IARF_Settings.is_site_admin = true;
    rights = allRights;
    await show();
    await openMenu('Minutes.pdf');
    for (const label of MANAGEMENT) {
        assert.ok(buttonTexts().includes(label), `${label} is offered to a site administrator`);
    }
});

test('a member changes their own file where the folder allows it', async () => {
    rights = { can_change: true, can_share: false };
    await show();
    await openMenu('Minutes.pdf');
    assert.ok(buttonTexts().includes('Rename') && buttonTexts().includes('Delete'));
    assert.equal(buttonTexts().includes('Copy Read-only Link'), false);
    assert.ok(draggableItems() > 0, 'an item the member may change can be dragged');
});

test('a failed delete says so', async () => {
    api.deleteGroupDoc = async () => {
        throw new Error('offline');
    };
    globalThis.routerStub.context = { group: manager };
    rights = allRights;
    await show();
    await openMenu('Minutes.pdf');
    await clickButton('Delete');
    assert.deepEqual(errors, ['Failed to delete item']);
});

test('a failed rename says so', async () => {
    api.renameGroupDoc = async () => {
        throw new Error('offline');
    };
    globalThis.feedbackStub.promptDialog = async () => 'Renamed.pdf';
    globalThis.routerStub.context = { group: manager };
    rights = allRights;
    await show();
    await openMenu('Minutes.pdf');
    await clickButton('Rename');
    assert.deepEqual(errors, ['Failed to rename item']);
});

const folderRow = () =>
    Array.from(page().querySelectorAll('.rounded-md')).find((element) =>
        element.textContent.includes('Archive'),
    );

const dropOn = async (target, fileId) => {
    const event = new dom.window.Event('drop', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', {
        value: { getData: () => fileId, setData() {}, types: ['text/plain'] },
    });
    await act(() => target.dispatchEvent(event));
    await settle();
};

test('a member cannot move a file into a folder by dropping it on the folder', async () => {
    await show();
    await dropOn(folderRow(), 'f1');
    assert.deepEqual(moves, []);
});

test('a group administrator moves a file into a folder by dropping it on the folder', async () => {
    globalThis.routerStub.context = { group: manager };
    rights = allRights;
    await show();
    await dropOn(folderRow(), 'f1');
    assert.deepEqual(moves, [[5, 'f1', 'd1']]);
});

const dragOver = async (target, types) => {
    const event = new dom.window.Event('dragover', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'dataTransfer', { value: { types, dropEffect: 'none' } });
    await act(() => target.dispatchEvent(event));
    await settle();
};
const uploadCover = () => page().textContent.includes('Drop files to upload');
// The name of a file in the list: the drop area is the list around it, not the folder tree beside it.
const listedFile = () =>
    Array.from(page().querySelectorAll('*')).find(
        (element) =>
            element.childElementCount === 0 && element.textContent.trim() === 'Minutes.pdf',
    );

test('dragging an item over the list does not cover the folders with the upload message', async () => {
    await show();
    await dragOver(listedFile(), ['text/plain']);
    assert.equal(uploadCover(), false);
});

test('dragging files from outside over the list shows the upload message', async () => {
    await show();
    await dragOver(listedFile(), ['Files']);
    assert.equal(uploadCover(), true);
});

test('a file over the limit is not sent, and the sentence says what the limit is', async () => {
    dom.window.IARF_Settings.upload_max_bytes = 1024;
    const sent = [];
    api.uploadGroupDoc = async (_groupId, file) => {
        sent.push(file.name);
        return { uploaded: [{ id: `id-${file.name}`, name: file.name, type: 'file' }], failed: [] };
    };
    await show();
    const input = page().querySelector('input[type="file"]');
    await chooseFiles(input, [
        new dom.window.File([new Uint8Array(2048)], 'Recording.mp4'),
        new dom.window.File(['x'], 'Agenda.pdf'),
    ]);
    await settle();
    assert.deepEqual(sent, ['Agenda.pdf'], 'the file over the limit is never sent');
    assert.match(
        page().textContent,
        /Recording\.mp4 was not uploaded\. It is larger than the .+ limit for one file\./,
    );
});

test('a file the server does not store is named with the reason, and the others still go through', async () => {
    api.uploadGroupDoc = async (_groupId, file) =>
        file.name === 'Agenda.pdf'
            ? { uploaded: [], failed: [{ name: 'Agenda.pdf', code: 'gdrive_api' }] }
            : { uploaded: [{ id: 'f2', name: file.name, type: 'file' }], failed: [] };
    await show();
    const input = page().querySelector('input[type="file"]');
    await chooseFiles(input, [
        new dom.window.File(['x'], 'Agenda.pdf'),
        new dom.window.File(['y'], 'Minutes.pdf'),
    ]);
    await settle();
    assert.match(
        page().textContent,
        /Agenda\.pdf was not uploaded\. Google Drive did not keep the file\. Try again\./,
    );
    assert.doesNotMatch(page().textContent, /Minutes\.pdf was not uploaded/);
});

test('a refused upload names the file with the reason for its code, not the server sentence', async () => {
    api.uploadGroupDoc = async () => {
        throw Object.assign(new Error('Sorry, you may not do that.'), {
            isAxiosError: true,
            response: {
                status: 403,
                data: { code: 'rest_forbidden', message: 'Sorry, you may not do that.' },
            },
        });
    };
    await show();
    const input = page().querySelector('input[type="file"]');
    await chooseFile(input, new dom.window.File(['x'], 'Agenda.pdf'));
    await settle();
    assert.match(
        page().textContent,
        /Agenda\.pdf was not uploaded\. You may not add files to this folder\./,
    );
    assert.equal(page().textContent.includes('Sorry, you may not do that.'), false);
});

test('files are sent one after another, and the screen says which one is going', async () => {
    const sent = [];
    const finishers = [];
    let releasing = false;
    const answer = (name) => ({ uploaded: [{ id: name, name, type: 'file' }], failed: [] });
    api.uploadGroupDoc = (_groupId, file) => {
        sent.push(file.name);
        if (releasing) return Promise.resolve(answer(file.name));
        return new Promise((resolve) => finishers.push(() => resolve(answer(file.name))));
    };
    try {
        await show();
        const input = page().querySelector('input[type="file"]');
        await chooseFiles(input, [
            new dom.window.File(['a'], 'A.pdf'),
            new dom.window.File(['b'], 'B.pdf'),
        ]);
        await settle();
        assert.deepEqual(sent, ['A.pdf'], 'the second file waits for the first');
        assert.match(page().textContent, /Uploading 1 of 2\./);
        await act(() => finishers[0]());
        await settle();
        assert.deepEqual(sent, ['A.pdf', 'B.pdf']);
        assert.match(page().textContent, /Uploading 2 of 2\./);
        await act(() => finishers[1]());
        await settle();
        assert.equal(
            page().textContent.includes('Uploading'),
            false,
            'the progress goes once every file is answered',
        );
    } finally {
        // A failing run must not leave an upload held open.
        releasing = true;
        for (const finish of finishers) finish();
        await settle();
    }
});

test('someone who is not in the group sees no upload or folder controls', async () => {
    globalThis.routerStub.context = {
        group: { ...member, user_status: { is_member: false, is_admin: false, is_mod: false } },
    };
    await show();
    assert.equal(
        page().querySelector('input[type="file"]') !== null,
        false,
        'there is no file control',
    );
});
