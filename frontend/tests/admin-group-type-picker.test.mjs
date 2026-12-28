import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The picker that adds a group to a group type also finds hidden groups, which an administrator may add.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const typeRecord = {
    slug: 'working',
    name: 'Working Group',
    is_custom: true,
    is_system: false,
};

let dom, app, root, container, createRoot, queryClient, groupSearches;

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

async function adapter(config) {
    const url = String(config.url);
    if (url.endsWith('iarf/v1/admin/group-types')) return respond(config, 200, [typeRecord]);
    if (url.endsWith('iarf/v1/admin/group-types/working/groups')) return respond(config, 200, []);
    if (url.endsWith('buddypress/v1/groups')) {
        groupSearches.push({ ...config.params });
        return respond(config, 200, []);
    }
    return respond(config, 404, { code: 'rest_no_route' });
}

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const settle = () =>
    act(async () => {
        await tick(150);
    });

function elementWithText(selector, text) {
    return (
        [...document.querySelectorAll(selector)].find(
            (element) => element.textContent.trim() === text,
        ) ?? null
    );
}

async function click(element) {
    await act(async () => {
        element.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true }));
    });
    await settle();
}

async function typeInto(input, value) {
    await act(async () => {
        const setValue = Object.getOwnPropertyDescriptor(
            dom.window.HTMLInputElement.prototype,
            'value',
        ).set;
        setValue.call(input, value);
        input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
    await settle();
}

async function showTypes() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(app.MemoryRouter, null, React.createElement(app.AdminGroupTypes)),
    );
    await act(async () => root.render(element));
    await settle();
}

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
    dom.window.Element.prototype.scrollIntoView = () => {};
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'HTMLSelectElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    window.IARF_Settings = { root: ROOT, nonce: 'aaaaaaaaaa', user_id: 8 };
    window.wp = {
        i18n: {
            __: (value) => value,
            _x: (value) => value,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (value, ...values) => {
                let index = 0;
                return value.replace(/%[sd]/g, () => String(values[index++]));
            },
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { default as AdminGroupTypes } from './features/directory/pages/AdminGroupTypes.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter } from 'react-router';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'admin-group-type-picker-entry.ts',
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
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

beforeEach(async () => {
    groupSearches = [];
    queryClient?.clear();
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(null));
});

after(async () => {
    await act(async () => root.unmount());
    queryClient?.clear();
    await tick();
    dom.window.close();
    globalThis.setTimeout = nodeSetTimeout;
});

test('the picker for a group type searches hidden groups as well', async () => {
    await showTypes();
    const typeName = elementWithText('div', typeRecord.name);
    assert.ok(typeName, 'the group type is listed');
    await click(typeName);
    const addButton = elementWithText('button', '+ Add Group');
    assert.ok(addButton, 'the type offers to add a group');
    await click(addButton);
    const search = document.querySelector('input[placeholder="Group name..."]');
    assert.ok(search, 'the group search is open');
    await typeInto(search, 'Circle');
    assert.ok(groupSearches.length > 0, 'the picker asks the server for groups');
    assert.equal(
        groupSearches.at(-1).show_hidden,
        true,
        'the search includes hidden groups, so an administrator can add one',
    );
});
