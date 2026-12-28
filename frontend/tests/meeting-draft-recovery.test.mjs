import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

// The meeting draft editor keeps what the member typed when the sign-in ends, a folder is refused, or
// the draft is not theirs any more. Only a refusal of the draft itself, or another account on this
// browser, clears the text. The real hook and the real API client run against a stand-in for WordPress.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const BASE = 'iarf/v1/groups/7/meeting-drafts';
const NONCE_URL = 'https://network.invalid/wp-admin/admin-ajax.php?action=rest-nonce';
const EXPIRED = { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' };
const SIGN_IN =
    'Sign in again in a new tab, then come back and carry on. What you have written here stays.';
const OTHER_MEMBER =
    'Another member is signed in on this browser, so the text on this page was cleared.';
const NOT_YOURS = 'Only group admins and moderators can manage meeting drafts.';
const OUTSIDE = 'The document folder is outside this group.';

let dom, app, site, latest, root, container, initial;

function reply(status, data, config) {
    return { data, status, statusText: '', headers: {}, config, request: {} };
}

function refuse(config, status, body) {
    throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, reply(status, body, config));
}

function resource(payload) {
    return {
        id: 5,
        draft_id: 5,
        group_id: 7,
        revision: site.revision,
        state: 'draft',
        payload,
        publication_operation_id: null,
        published_meeting_id: null,
        updated_at: '2026-12-25 09:00:00',
        updated_by: 8,
    };
}

async function adapter(config) {
    const key = config.headers.get('X-WP-Nonce');
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    const body = config.data ? JSON.parse(config.data) : undefined;
    site.calls.push({ method, url });
    if (key !== site.key) refuse(config, 403, EXPIRED);
    const refusal = site.refuse?.(method, url);
    if (refusal) refuse(config, refusal.status, refusal.body);
    if (method === 'POST' && url === BASE) {
        const { idempotency_key: _key, ...payload } = body;
        site.payload = payload;
        return reply(200, resource(payload), config);
    }
    if (method === 'GET' && url === `${BASE}/5`) return reply(200, resource(site.payload), config);
    if (method === 'PATCH' && url === `${BASE}/5`) {
        if (body.expected_revision !== site.revision) {
            refuse(config, 409, { code: 'meeting_draft_conflict', message: 'Reload it first.' });
        }
        site.revision += 1;
        site.payload = body;
        return reply(200, resource(body), config);
    }
    throw new Error(`Unrouted ${method} ${url}`);
}

async function answerFetch(input, init = {}) {
    const url = String(input);
    const key = new Headers(init.headers).get('X-WP-Nonce');
    if (url === NONCE_URL) {
        return site.signedIn
            ? new Response(site.key, { status: 200 })
            : new Response('0', { status: 400 });
    }
    if (url.endsWith('/iarf/v1/me')) {
        if (key !== site.key) return Response.json(EXPIRED, { status: 403 });
        return Response.json({ id: site.signedIn });
    }
    throw new Error(`Unexpected request ${url}`);
}

before(async () => {
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    window.IARF_Settings = { root: ROOT, nonce_url: NONCE_URL, nonce: 'aaaaaaaaaa', user_id: 8 };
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
                export { useMeetingDraft } from './features/groups/components/meetings/drafts/useMeetingDraft.ts';
                export { emptyMeetingEditor } from './features/groups/components/meetings/drafts/meetingDraftValues.ts';
                export { default as client } from './api/client.ts';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-draft-recovery-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'axios'],
        alias: { '@': path.join(frontend, 'src') },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
    app.client.defaults.adapter = adapter;
    globalThis.fetch = answerFetch;
    initial = app.emptyMeetingEditor();
});

beforeEach(async () => {
    if (root) await act(async () => root.unmount());
    root = undefined;
    container?.remove();
    site = {
        signedIn: 8,
        key: 'bbbbbbbbbb',
        revision: 1,
        payload: null,
        calls: [],
        refuse: null,
    };
    Object.assign(window.IARF_Settings, { nonce: 'aaaaaaaaaa', user_id: 8 });
});

after(async () => {
    if (root) await act(async () => root.unmount());
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.CustomEvent;
});

function Probe({ draftId }) {
    latest = app.useMeetingDraft(7, draftId, initial);
    return null;
}

async function mountDraft(draftId) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    await act(async () => root.render(React.createElement(Probe, { draftId })));
}

async function createdDraft(title) {
    await mountDraft(undefined);
    await act(async () => latest.change({ title }));
    await act(() => latest.save());
    assert.equal(latest.resource?.id, 5, 'the first save creates the draft');
}

test('a save refused because the sign-in has ended keeps the text and offers another try', async () => {
    await createdDraft('January agenda');
    site.signedIn = 0;
    site.key = 'cccccccccc';
    await act(async () => latest.change({ title: 'January agenda, item two' }));
    await act(() => latest.save());
    assert.equal(latest.values.title, 'January agenda, item two');
    assert.equal(latest.accessLost, false);
    assert.equal(latest.error, SIGN_IN);
    assert.equal(latest.retryAction, 'save');

    site.signedIn = 8;
    await act(() => latest.save());
    assert.equal(latest.error, '');
    assert.equal(latest.retryAction, null);
    assert.equal(latest.resource.revision, 2, 'the same text is saved once the member is back');
    assert.equal(latest.values.title, 'January agenda, item two');
});

test('a document folder outside the group keeps the text on the page', async () => {
    await createdDraft('January agenda');
    site.refuse = (method, url) =>
        url.endsWith('/documents')
            ? {
                  status: 403,
                  body: { code: 'meeting_draft_document_forbidden', message: OUTSIDE },
              }
            : null;
    await act(() => latest.createDocument('Minutes', 'other'));
    assert.equal(latest.values.title, 'January agenda');
    assert.equal(latest.accessLost, false);
    assert.equal(latest.error, OUTSIDE);
});

test('a refusal of the draft itself clears the text and says so', async () => {
    await createdDraft('January agenda');
    site.refuse = (method) =>
        method === 'PATCH'
            ? { status: 403, body: { code: 'meeting_draft_forbidden', message: NOT_YOURS } }
            : null;
    await act(async () => latest.change({ title: 'January agenda, item two' }));
    await act(() => latest.save());
    assert.equal(latest.accessLost, true);
    assert.equal(latest.values.title, '');
    assert.equal(latest.error, NOT_YOURS);
});

test('a saved draft that does not open is neither shown empty nor saved as a new one', async () => {
    site.payload = { ...initial, title: 'Stored agenda' };
    site.refuse = (method) =>
        method === 'GET'
            ? { status: 500, body: { code: 'rest_error', message: 'Temporary failure' } }
            : null;
    await mountDraft(5);
    assert.equal(latest.resource, null);
    assert.equal(latest.awaitingDraft, true);
    assert.equal(latest.error, 'Temporary failure');
    assert.equal(latest.retryAction, 'load');

    await act(() => latest.save());
    assert.deepEqual(
        site.calls.filter((call) => call.method !== 'GET'),
        [],
        'nothing is written while the draft is unknown',
    );

    site.refuse = null;
    await act(() => latest.tryAgain());
    assert.equal(latest.resource.id, 5);
    assert.equal(latest.values.title, 'Stored agenda');
    assert.equal(latest.error, '');
});

test('another account signed in on the browser clears the text', async () => {
    await createdDraft('January agenda');
    site.signedIn = 31;
    site.key = 'dddddddddd';
    await act(async () => latest.change({ title: 'January agenda, item two' }));
    await act(() => latest.save());
    assert.equal(latest.accessLost, true);
    assert.equal(latest.values.title, '');
    assert.equal(latest.error, OTHER_MEMBER);
});
