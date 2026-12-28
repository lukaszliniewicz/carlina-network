/**
 * The translation client in `src/api/lms/pages.ts`, against a stub that checks
 * the exact paths, methods and JSON keys the PHP routes accept (lessons plan
 * P5, section 6.9). Invented data; no browser.
 */
import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';

type SentRequest = {
    url?: string;
    method?: string;
    data?: unknown;
    params?: unknown;
    headers?: { get(name: string): unknown };
};

const sent: SentRequest[] = [];
let respond: () => unknown = () => ({});

before(async () => {
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { root: 'https://network.test/wp-json/', nonce: 'nonce', user_id: 8 },
    };
    const { default: client } = await import('../src/api/client.ts');
    client.defaults.adapter = ((config: SentRequest) => {
        sent.push(config);
        const data = respond();
        return Promise.resolve({
            data,
            status: 200,
            statusText: 'OK',
            headers: {},
            config,
        });
    }) as never;
});

after(() => {
    delete (globalThis as { window?: unknown }).window;
});

beforeEach(() => {
    sent.length = 0;
    respond = () => ({});
});

const body = (request: SentRequest): Record<string, unknown> =>
    typeof request.data === 'string'
        ? JSON.parse(request.data)
        : ((request.data ?? {}) as Record<string, unknown>);

test('the list reads every language of one text', async () => {
    const { listPageTranslations } = await import('../src/api/lms/pages.ts');
    respond = () => ({
        page_id: 41,
        source: { title: 'Reader', body_hash: 'h' },
        translations: [],
    });
    await listPageTranslations(3, 41);
    assert.equal(sent.length, 1);
    assert.equal(sent[0].method, 'get');
    assert.equal(sent[0].url, 'iarf-lms/v1/courses/3/pages/41/translations');
});

test('one language is read, written, moved and deleted on its own path', async () => {
    const {
        getPageTranslation,
        savePageTranslation,
        setPageTranslationStatus,
        deletePageTranslation,
    } = await import('../src/api/lms/pages.ts');

    await getPageTranslation(3, 41, 'pt-BR');
    await savePageTranslation(3, 41, 'pt-BR', {
        title: 'Leitor',
        body: '<p>Olá</p>',
        source_body_hash: 'a'.repeat(64),
        expected_body_hash: null,
        expected_revision: 7,
    });
    await setPageTranslationStatus(3, 41, 'pt-BR', { status: 'ready', expected_revision: 8 });
    await deletePageTranslation(3, 41, 'pt-BR', { expected_revision: 9, dry_run: true });

    assert.deepEqual(
        sent.map((request) => [request.method, request.url]),
        [
            ['get', 'iarf-lms/v1/courses/3/pages/41/translations/pt-BR'],
            ['put', 'iarf-lms/v1/courses/3/pages/41/translations/pt-BR'],
            ['post', 'iarf-lms/v1/courses/3/pages/41/translations/pt-BR/status'],
            ['delete', 'iarf-lms/v1/courses/3/pages/41/translations/pt-BR'],
        ],
    );
});

test('the save body is exactly what the route schema names', async () => {
    const { savePageTranslation } = await import('../src/api/lms/pages.ts');
    await savePageTranslation(3, 41, 'de', {
        title: 'Leser',
        body: '<p>Hallo</p>',
        source_body_hash: 'b'.repeat(64),
        expected_body_hash: 'c'.repeat(64),
        expected_revision: 12,
        dry_run: true,
        supersede_candidate: false,
    });
    const payload = body(sent[0]);
    assert.deepEqual(Object.keys(payload).sort(), [
        'body',
        'dry_run',
        'expected_body_hash',
        'expected_revision',
        'source_body_hash',
        'supersede_candidate',
        'title',
    ]);
    assert.equal(payload.title, 'Leser');
    assert.equal(payload.body, '<p>Hallo</p>');
    assert.equal(payload.source_body_hash, 'b'.repeat(64));
    assert.equal(payload.expected_body_hash, 'c'.repeat(64));
    assert.equal(payload.expected_revision, 12);
    assert.equal(payload.dry_run, true);
    assert.equal(payload.supersede_candidate, false);
});

test('a new translation sends a null expected_body_hash and no title-only hash', async () => {
    const { savePageTranslation } = await import('../src/api/lms/pages.ts');
    await savePageTranslation(3, 41, 'ja', {
        body: '<p>こんにちは</p>',
        source_body_hash: 'd'.repeat(64),
        expected_body_hash: null,
        expected_revision: 3,
    });
    const payload = body(sent[0]);
    assert.equal(payload.expected_body_hash, null);
    assert.ok(Object.prototype.hasOwnProperty.call(payload, 'expected_body_hash'));
    assert.ok(!Object.prototype.hasOwnProperty.call(payload, 'title'));
});

test('the status body carries only the transition and its guard', async () => {
    const { setPageTranslationStatus } = await import('../src/api/lms/pages.ts');
    await setPageTranslationStatus(3, 41, 'ja', { status: 'draft', expected_revision: 4 });
    assert.deepEqual(body(sent[0]), { status: 'draft', expected_revision: 4 });
});

test('a delete sends its guard in the JSON body, not the query string', async () => {
    const { deletePageTranslation } = await import('../src/api/lms/pages.ts');
    await deletePageTranslation(3, 41, 'ja', { expected_revision: 5, dry_run: true });
    // The client adds only its REST locale flag; the guard belongs to the body.
    assert.deepEqual(sent[0].params, { _locale: 'user' });
    assert.deepEqual(body(sent[0]), { expected_revision: 5, dry_run: true });
});

test('a language is encoded for the path, not the query string', async () => {
    const { getPageTranslation } = await import('../src/api/lms/pages.ts');
    await getPageTranslation(3, 41, 'zh-Hant-TW');
    assert.equal(sent[0].url, 'iarf-lms/v1/courses/3/pages/41/translations/zh-Hant-TW');
    assert.deepEqual(sent[0].params, { _locale: 'user' });
});
