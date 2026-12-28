import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The Drive search of a meeting document says "No files found" only when a search has run and found nothing.
// Typing alone must not say so: the member has not searched yet. The server answers from a stand-in.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const SEARCH = 'iarf/v1/groups/7/meetings-gdrive-search';

let dom, app, root, container, createRoot, queryClient, site;

function reply(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    if (method === 'GET' && url === SEARCH) {
        site.searches.push(String(config.params?.q ?? ''));
        return reply(config, 200, []);
    }
    return reply(config, 200, []);
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
async function waitFor(check, ms = 6000) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
        if (check()) return true;
        await act(async () => tick());
    }
    return check();
}
const bodyText = () => document.body.textContent || '';
const noFiles = () => bodyText().includes('No files found matching');
const searchInput = () => document.querySelector('input[aria-label="Search Google Drive files"]');
const searchButton = () =>
    [...document.querySelectorAll('button')].find(
        (button) => button.textContent.trim() === 'Search',
    );

function typeInto(element, value) {
    const proto = dom.window.HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value').set.call(element, value);
    element.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
}

async function mount() {
    site = { searches: [] };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () =>
        root.render(
            React.createElement(
                app.QueryClientProvider,
                { client: queryClient },
                React.createElement(app.ArtifactCreator, {
                    group: { id: 7 },
                    meeting: { id: 3, storage_provider: 'gdrive', gdrive_folder_id: 'folder-1' },
                }),
            ),
        ),
    );
    // The Drive search appears for the "Link Drive file" source.
    const source = document.querySelector('select[aria-label="Document source"]');
    assert.ok(source, 'the source choice is shown');
    await act(async () => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLSelectElement.prototype, 'value').set.call(
            source,
            'drive_link',
        );
        source.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
    assert.ok(await waitFor(() => !!searchInput()), 'the Drive search box is shown');
}

async function unmount() {
    await act(async () => root?.unmount());
    queryClient?.clear();
    container?.remove();
    root = null;
    container = null;
}

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;
before(async () => {
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.requestAnimationFrame = (callback) => dom.window.requestAnimationFrame(callback);
    globalThis.cancelAnimationFrame = (id) => dom.window.cancelAnimationFrame(id);
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLSelectElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    dom.window.Element.prototype.scrollTo ??= () => {};
    dom.window.Element.prototype.scrollIntoView ??= () => {};
    ({ createRoot } = require('react-dom/client'));
    window.IARF_Settings = {
        root: 'https://network.invalid/wp-json/',
        nonce: 'aaaaaaaaaa',
        user_id: 8,
        app_root: '/network',
    };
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
            contents: `
                export { ArtifactCreator } from './features/groups/components/meetings/MeetingArtifactCreator.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-drive-search-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom', 'axios'],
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
    app.client.defaults.adapter = adapter;
});

after(async () => {
    await unmount();
    dom?.window.close();
});

test('the Drive search says no files are found only after a search for that text has run', async () => {
    await mount();
    try {
        await act(async () => typeInto(searchInput(), 'budget'));
        await tick();
        assert.equal(noFiles(), false, 'typing alone says nothing about the files');
        assert.equal(site.searches.length, 0, 'typing alone does not search');

        await act(async () => searchButton().click());
        assert.ok(await waitFor(() => noFiles()), 'the search says no files were found');
        assert.ok(bodyText().includes('"budget"'), 'the text that was searched is named');

        await act(async () => typeInto(searchInput(), 'budgets'));
        await tick();
        assert.equal(noFiles(), false, 'a new text is not answered by the last search');
    } finally {
        await unmount();
    }
});
