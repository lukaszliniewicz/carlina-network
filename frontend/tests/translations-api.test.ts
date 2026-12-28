import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { translationReviewKeys } from '../src/features/translations/queryKeys.ts';

// TR-32a data layer: every request the screens need, against the routes the
// provider registers in inc/localization/class-translation-review-provider.php
// (base iarf/v1/translation-review). The vendored contract examples parse
// through the same shapes where an example exists.

const base = 'iarf/v1/translation-review';

async function loadApi() {
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { root: 'https://example.test/wp-json/', nonce: 'nonce', user_id: 8 },
        dispatchEvent: () => true,
    };
    const { default: client } = await import('../src/api/client.ts');
    const seen: Array<{ method?: string; url?: string; params?: unknown; data?: unknown }> = [];
    (client.defaults as { adapter: unknown }).adapter = async (config: (typeof seen)[number]) => {
        seen.push(config);
        return { data: { ok: true }, status: 200, statusText: 'OK', headers: {}, config };
    };
    const api = await import('../src/features/translations/api.ts');
    return { api, seen };
}

test('summary builder reads the provider summary with no parameters', async () => {
    const { api, seen } = await loadApi();
    assert.deepEqual(api.summaryRequest(), { method: 'GET', path: `${base}/summary` });
    await api.fetchTranslationSummary();
    assert.equal(seen[0]?.method, 'get');
    assert.equal(seen[0]?.url, `${base}/summary`);
    assert.deepEqual(seen[0]?.params, { _locale: 'user' });
});

test('items builder carries filter, search and paging as the provider declares them', async () => {
    const { api } = await loadApi();
    assert.deepEqual(
        api.itemsRequest({
            language: 'pl',
            filter: 'to_review',
            kind: 'activity',
            search: 'hello',
            within: 'activity.7',
            orderby: 'title',
            page: 2,
            per_page: 10,
        }),
        {
            method: 'GET',
            path: `${base}/items`,
            params: {
                language: 'pl',
                filter: 'to_review',
                kind: 'activity',
                search: 'hello',
                within: 'activity.7',
                orderby: 'title',
                page: 2,
                per_page: 10,
            },
        },
    );
    assert.deepEqual(api.itemsRequest({ language: 'pl' }), {
        method: 'GET',
        path: `${base}/items`,
        params: { language: 'pl' },
    });
});

test('item builder addresses one ref with its passage choices', async () => {
    const { api } = await loadApi();
    assert.deepEqual(
        api.itemRequest('activity.42', {
            language: 'pl',
            filter: 'submitted',
            kind: 'activity',
            passages: 'changed',
            from: 5,
            limit: 20,
        }),
        {
            method: 'GET',
            path: `${base}/items/activity.42`,
            params: {
                language: 'pl',
                filter: 'submitted',
                kind: 'activity',
                passages: 'changed',
                from: 5,
                limit: 20,
            },
        },
    );
});

test('intent builders send exactly the body keys each intent allows', async () => {
    const { api, seen } = await loadApi();
    const save = api.intentRequest('activity.42', {
        language: 'pl',
        intent: 'save',
        source_hash: 'abc',
        revision: 3,
        passages: [{ key: 'body', fingerprint: 'fp', text: 'Czesc' }],
        note: 'draft',
        replace_person_version: true,
        worker: 'agent-1',
    });
    assert.equal(save.method, 'POST');
    assert.equal(save.path, `${base}/items/activity.42`);
    assert.deepEqual(Object.keys(save.body).sort(), [
        'intent',
        'language',
        'note',
        'passages',
        'replace_person_version',
        'revision',
        'source_hash',
        'worker',
    ]);
    const check = api.intentRequest('event.9', {
        language: 'pl',
        intent: 'check',
        source_hash: 'abc',
        version: 12,
        doubts: ['title'],
        note: 'one doubt',
    });
    assert.deepEqual(Object.keys(check.body).sort(), [
        'doubts',
        'intent',
        'language',
        'note',
        'source_hash',
        'version',
    ]);
    const publish = api.intentRequest('activity.42', {
        language: 'pl',
        intent: 'publish',
        source_hash: 'abc',
        revision: 3,
        as: 'model',
        check: { note: 'read it', doubts: ['body'] },
    });
    assert.deepEqual(publish.body.check, { note: 'read it', doubts: ['body'] });
    const takeBack = api.intentRequest('activity.42', {
        language: 'pl',
        intent: 'take_back',
        source_hash: 'abc',
        revision: 3,
    });
    assert.deepEqual(takeBack.body, {
        language: 'pl',
        intent: 'take_back',
        source_hash: 'abc',
        revision: 3,
    });
    await api.postTranslationIntent('activity.42', {
        language: 'pl',
        intent: 'take_back',
        source_hash: 'abc',
        revision: 3,
    });
    assert.equal(seen[0]?.method, 'post');
    assert.equal(seen[0]?.url, `${base}/items/activity.42`);
    assert.deepEqual(JSON.parse(String(seen[0]?.data)), takeBack.body);
});

test('confirm builder posts language and item revisions', async () => {
    const { api } = await loadApi();
    assert.deepEqual(
        api.confirmRequest({
            language: 'pl',
            items: [
                { ref: 'activity.1', revision: 2 },
                { ref: 'event.3', revision: 0 },
            ],
        }),
        {
            method: 'POST',
            path: `${base}/confirm`,
            body: {
                language: 'pl',
                items: [
                    { ref: 'activity.1', revision: 2 },
                    { ref: 'event.3', revision: 0 },
                ],
            },
        },
    );
});

test('history, version and restore builders address the version routes', async () => {
    const { api } = await loadApi();
    assert.deepEqual(api.historyRequest('activity.42', 'pl'), {
        method: 'GET',
        path: `${base}/items/activity.42/history`,
        params: { language: 'pl' },
    });
    assert.deepEqual(api.versionRequest('activity.42', 7, 'pl'), {
        method: 'GET',
        path: `${base}/items/activity.42/history/7`,
        params: { language: 'pl' },
    });
    assert.deepEqual(api.restoreRequest('activity.42', 7, { language: 'pl', revision: 4 }), {
        method: 'POST',
        path: `${base}/items/activity.42/history/7/restore`,
        body: { language: 'pl', revision: 4 },
    });
});

test('review calls are silent: the screen says a refusal once, not the shell', async () => {
    const { api, seen } = await loadApi();
    await api.fetchTranslationSummary();
    await api.postTranslationIntent('activity.4', {
        language: 'pl',
        intent: 'save',
        source_hash: 'a'.repeat(64),
        revision: 1,
        passages: [],
    });
    for (const config of seen as Array<{ iarfSilent?: boolean }>)
        assert.equal(config.iarfSilent, true);
});

test('a resent suggestion (200) is told apart from a new one (201)', async () => {
    const { api } = await loadApi();
    const { default: client } = await import('../src/api/client.ts');
    const statuses = [201, 200];
    (client.defaults as { adapter: unknown }).adapter = async (config: unknown) => ({
        data: { contract: 1, suggestion: { id: 3 } },
        status: statuses.shift(),
        statusText: 'OK',
        headers: {},
        config,
    });
    const body = {
        language: 'pl',
        ref: 'activity.42',
        key: 'body',
        fingerprint: 'f'.repeat(16),
        live_fingerprint: null,
        text: 'Lepsza wersja',
    };
    assert.equal((await api.sendSuggestion(body)).created, true);
    const again = await api.sendSuggestion(body);
    assert.equal(again.created, false);
    assert.equal(again.suggestion.id, 3);
});

test('suggestion builders cover passages, creating, listing and deciding', async () => {
    const { api } = await loadApi();
    assert.deepEqual(api.suggestionPassagesRequest('activity.42', 'pl'), {
        method: 'GET',
        path: `${base}/suggestions/passages`,
        params: { ref: 'activity.42', language: 'pl' },
    });
    assert.deepEqual(
        api.createSuggestionRequest({
            language: 'pl',
            ref: 'activity.42',
            key: 'body',
            fingerprint: 'fp-en',
            live_fingerprint: 'fp-live',
            text: 'Lepsza wersja',
            note: 'because',
        }),
        {
            method: 'POST',
            path: `${base}/suggestions`,
            body: {
                language: 'pl',
                ref: 'activity.42',
                key: 'body',
                fingerprint: 'fp-en',
                live_fingerprint: 'fp-live',
                text: 'Lepsza wersja',
                note: 'because',
            },
        },
    );
    assert.deepEqual(
        api.suggestionsRequest({
            language: 'pl',
            ref: 'activity.42',
            state: 'open',
            page: 2,
            per_page: 5,
        }),
        {
            method: 'GET',
            path: `${base}/suggestions`,
            params: { language: 'pl', ref: 'activity.42', state: 'open', page: 2, per_page: 5 },
        },
    );
    assert.deepEqual(api.decideSuggestionRequest(51, { state: 'applied', note: 'thanks' }), {
        method: 'POST',
        path: `${base}/suggestions/51`,
        body: { state: 'applied', note: 'thanks' },
    });
    assert.deepEqual(api.decideSuggestionRequest(51, { state: 'declined' }), {
        method: 'POST',
        path: `${base}/suggestions/51`,
        body: { state: 'declined' },
    });
});

test('query keys are scoped by operation, language, ref and paging', () => {
    assert.deepEqual(translationReviewKeys.summary(), ['translation-review', 'summary']);
    assert.deepEqual(
        translationReviewKeys.items({ language: 'pl', filter: 'to_review', search: 'hi', page: 2 }),
        [
            'translation-review',
            'items',
            { language: 'pl', filter: 'to_review', search: 'hi', page: 2 },
        ],
    );
    assert.deepEqual(
        translationReviewKeys.item('activity.42', { language: 'pl', passages: 'all' }),
        ['translation-review', 'item', 'activity.42', { language: 'pl', passages: 'all' }],
    );
    assert.deepEqual(translationReviewKeys.history('activity.42', 'pl'), [
        'translation-review',
        'history',
        'activity.42',
        'pl',
    ]);
    assert.deepEqual(translationReviewKeys.version('activity.42', 7, 'pl'), [
        'translation-review',
        'version',
        'activity.42',
        7,
        'pl',
    ]);
    assert.deepEqual(translationReviewKeys.suggestions({ language: 'pl', state: 'open' }), [
        'translation-review',
        'suggestions',
        { language: 'pl', state: 'open' },
    ]);
    assert.deepEqual(translationReviewKeys.suggestionPassages('activity.42', 'pl'), [
        'translation-review',
        'suggestion-passages',
        'activity.42',
        'pl',
    ]);
});

test('the vendored examples parse through the response shapes', () => {
    const examples = (name: string) =>
        JSON.parse(
            readFileSync(
                path.join(import.meta.dirname, '../../tests/review-v1/examples', name),
                'utf8',
            ),
        ) as Record<string, unknown>;
    const summary = examples('summary.json') as {
        contract: number;
        languages: Array<{ language: string; kinds: Array<{ counts: Record<string, number> }> }>;
    };
    assert.equal(summary.contract, 1);
    assert.equal(typeof summary.languages[0]?.kinds[0]?.counts.missing, 'number');
    const items = examples('items_response.json') as {
        items: Array<{ ref: string; kind: string }>;
    };
    assert.equal(typeof items.items[0]?.ref, 'string');
    const item = examples('item.json') as {
        passages: Array<{ fingerprint: string; source: string }>;
        can: Record<string, boolean>;
        suggestions: unknown[];
    };
    assert.equal(typeof item.passages[0]?.fingerprint, 'string');
    assert.equal(typeof item.can.suggest, 'boolean');
    assert.ok(Array.isArray(item.suggestions));
    const suggestion = examples('suggestion.json');
    assert.deepEqual(Object.keys(suggestion).sort(), [
        'at',
        'base_text',
        'by',
        'by_via',
        'decided_at',
        'decided_by',
        'decided_note',
        'decided_via',
        'fingerprint',
        'id',
        'key',
        'kind',
        'language',
        'note',
        'ref',
        'state',
        'text',
    ]);
    const passages = examples('suggestion_passages.json') as {
        passages: Array<{ english: string; live_fingerprint: string | null }>;
    };
    assert.equal(typeof passages.passages[0]?.english, 'string');
    const history = examples('history_version.json');
    assert.equal(typeof history.id, 'number');
    const takeBack = examples('intent_request.take_back.json');
    assert.deepEqual(Object.keys(takeBack).sort(), [
        'intent',
        'language',
        'revision',
        'source_hash',
    ]);
    const confirm = examples('confirm_request.json') as {
        items: Array<{ ref: string; revision: number }>;
    };
    assert.equal(typeof confirm.items[0]?.revision, 'number');
});
