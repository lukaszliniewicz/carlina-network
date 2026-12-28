import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { after, before, test } from 'node:test';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// A query the server will not run is explained, not shown as no results or as a failed search.
// The answers below are the server's: too_short is a 200 with its count, an excluded-only query is
// a 400 whose code is the thing the dialog reads.

const require = createRequire(import.meta.url);
let dom, openSearchDialog, closeSearchDialog;

const provider = {
    key: 'courses',
    label: 'Courses',
    result_noun: 'course',
    icon: 'graduation-cap',
    owner: 'lms',
    contract_version: 1,
    order: 1,
    default_enabled: true,
    scope: 'global',
    cache: 'no-store',
    execution: 'local',
};

const meta = (extra = {}) => ({
    contract_version: 2,
    request_id: 'request-1',
    scope: 'global',
    group_id: null,
    group_name: '',
    actor_class: 'anonymous',
    minimum_length: 3,
    per_page: 6,
    page: 1,
    providers: [provider],
    provider_status: [],
    total: 0,
    duration_ms: 1,
    input_state: 'empty',
    ...extra,
});

const answer = (status, body) =>
    new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });

/** The server's answers for the terms these tests type. */
const serverAnswer = (term) => {
    if (term === '') return answer(200, { results: [], meta: meta() });
    // The server counts two letters here (the one-letter word does not count) and needs three.
    if (term === 'a UN')
        return answer(200, { results: [], meta: meta({ input_state: 'too_short' }) });
    if (term === '-archive')
        return answer(400, {
            code: 'search_positive_term_required',
            message: 'Add at least one term or quoted phrase to search.',
            data: { status: 400 },
        });
    return answer(200, { results: [], meta: meta({ input_state: 'ready' }) });
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/',
    });
    const window = dom.window;
    window.requestAnimationFrame = (callback) => setTimeout(callback, 0);
    window.IARF_Search_Settings = { root: 'https://members.invalid/wp-json/' };
    globalThis.window = window;
    globalThis.document = window.document;
    globalThis.HTMLElement = window.HTMLElement;
    // The dialog builds its events with the page's constructors, as a browser page has them.
    for (const name of [
        'Event',
        'CustomEvent',
        'KeyboardEvent',
        'MouseEvent',
        'FocusEvent',
        'Node',
        'Element',
        'HTMLButtonElement',
    ]) {
        globalThis[name] = window[name];
    }
    globalThis.getComputedStyle = window.getComputedStyle.bind(window);
    globalThis.HTMLInputElement = window.HTMLInputElement;
    globalThis.DOMParser = window.DOMParser;
    installWpI18nStub();
    globalThis.fetch = async (input) => {
        const url = new URL(String(input));
        if (!url.pathname.endsWith('/iarf/v1/search')) return answer(404, {});
        return serverAnswer(url.searchParams.get('term') ?? '');
    };
    const compiled = await build({
        stdin: {
            contents: `export { openSearchDialog, closeSearchDialog } from './src/search/search-dialog.ts';`,
            resolveDir: new URL('..', import.meta.url).pathname,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        loader: { '.css': 'empty' },
        logLevel: 'silent',
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ openSearchDialog, closeSearchDialog } = module.exports);
});

after(() => {
    closeSearchDialog?.();
    dom?.window.close();
});

const settle = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

const typeInSearch = async (text) => {
    const input = document.querySelector('#iarf-network-search-input');
    assert.ok(input, 'the search field is in the page');
    input.value = text;
    input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    // The field waits a short moment before it asks, then the answer comes back.
    await settle(500);
};

const resultsText = () =>
    document.querySelector('.iarf-network-search__results')?.textContent.replace(/\s+/g, ' ') ?? '';

test('a query the server counts as too short gets the keep-typing prompt, not No results', async () => {
    await openSearchDialog({});
    await settle(100);
    await typeInSearch('a UN');
    const prompt = document.querySelector('.iarf-network-search__prompt');
    assert.ok(prompt, 'a prompt is shown');
    assert.match(prompt.textContent, /Keep typing/);
    assert.doesNotMatch(resultsText(), /No results/);
});

test('a query with only a word to leave out gets a hint to add a word, not a failed search', async () => {
    await typeInSearch('-archive');
    const prompt = document.querySelector('.iarf-network-search__prompt');
    assert.ok(prompt, 'a hint is shown');
    assert.match(prompt.textContent, /Add at least one word/);
    assert.doesNotMatch(resultsText(), /Search unavailable|could not be completed/);
});

test('a query the server runs still shows its results', async () => {
    await typeInSearch('courses');
    assert.match(resultsText(), /No results/);
});
