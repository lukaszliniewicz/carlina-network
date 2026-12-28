import assert from 'node:assert/strict';
import test from 'node:test';

import { addRestLocale, isRestApiRequest, withRestLocale } from '../src/api/restLocale.ts';

const ROOT = 'https://example.test/wp-json/';

test('withRestLocale adds the flag and keeps the caller’s parameters', () => {
    assert.deepEqual(withRestLocale(undefined), { _locale: 'user' });
    assert.deepEqual(withRestLocale({ page: 2, filter: undefined }), {
        page: 2,
        filter: undefined,
        _locale: 'user',
    });

    const search = new URLSearchParams('term=a&filters[]=x&filters[]=y');
    const merged = withRestLocale(search);
    assert.ok(merged instanceof URLSearchParams);
    assert.equal(merged.toString(), 'term=a&filters%5B%5D=x&filters%5B%5D=y&_locale=user');
    assert.equal(search.has('_locale'), false, 'the caller’s URLSearchParams is not changed');
});

test('addRestLocale keeps an existing query', () => {
    const url = addRestLocale(new URL('iarf/v1/search?term=x', ROOT));
    assert.equal(url.toString(), `${ROOT}iarf/v1/search?term=x&_locale=user`);
});

test('only requests to the site’s REST API carry the flag', () => {
    assert.equal(isRestApiRequest('iarf/v1/me', ROOT), true);
    assert.equal(isRestApiRequest('/wp-json/iarf/v1/me', ROOT), true);
    assert.equal(isRestApiRequest(undefined, ROOT), true);
    assert.equal(isRestApiRequest(`${ROOT}iarf/v1/me`, ROOT), true);
    assert.equal(
        isRestApiRequest('https://www.googleapis.com/upload/drive/v3/files?upload_id=1', ROOT),
        false,
    );
    assert.equal(isRestApiRequest('//uploads.example/x', ROOT), false);
    assert.equal(isRestApiRequest('https://example.test/wp-json/x', undefined), false);
});

test('the API client sends the flag on reads and writes, never to provider URLs', async () => {
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { root: ROOT, nonce: 'nonce' },
        dispatchEvent: () => true,
    };
    const { default: client } = await import('../src/api/client.ts');

    type Seen = { params?: unknown; url?: string };
    const capture = async (config: Seen) => ({
        data: config,
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
    });
    const options = { adapter: capture } as unknown as Record<string, unknown>;

    const read = await client.get<Seen>('iarf/v1/profile-completion', options);
    assert.deepEqual(
        read.data.params,
        { _locale: 'user' },
        'reads carry the flag, although the interceptor returns early for them',
    );

    const listed = await client.get<Seen>('iarf/v1/activity', { ...options, params: { page: 2 } });
    assert.deepEqual(listed.data.params, { page: 2, _locale: 'user' });

    const written = await client.post<Seen>('iarf/v1/activity', { content: 'x' }, options);
    assert.deepEqual(written.data.params, { _locale: 'user' });

    const upload = await client.put<Seen>(
        'https://www.googleapis.com/upload/drive/v3/files?upload_id=1',
        null,
        options,
    );
    assert.equal(upload.data.params, undefined, 'signed provider URLs are sent as issued');
});

// TR-69: the page's language rides beside `_locale=user` as `_iarf_locale`, in exactly the shape
// Site Platform reads (rest-page-locale-spec.md), and only when it differs from the site's.
const POLISH_PAGE = { localeContext: { wpLocale: 'pl_PL' }, site_locale: 'en_GB' };
const ENGLISH_PAGE = { localeContext: { wpLocale: 'en_GB' }, site_locale: 'en_GB' };

test('pageLocale is the page’s WordPress locale only when it differs from the site’s', async () => {
    const { pageLocale } = await import('../src/api/restLocale.ts');
    assert.equal(pageLocale(POLISH_PAGE), 'pl_PL');
    assert.equal(
        pageLocale({ localeContext: { wpLocale: 'de_DE_formal' }, site_locale: 'en_GB' }),
        'de_DE_formal',
    );
    assert.equal(pageLocale(ENGLISH_PAGE), null, 'an English page sends nothing');
    assert.equal(
        pageLocale({ localeContext: { wpLocale: 'pl_PL' } }),
        null,
        'no site language, no flag',
    );
    assert.equal(pageLocale({ site_locale: 'en_GB' }), null, 'no page locale, no flag');
    assert.equal(pageLocale({ localeContext: null, site_locale: 'en_GB' }), null);
    assert.equal(
        pageLocale({ localeContext: { wpLocale: 'pl_PL;' }, site_locale: 'en_GB' }),
        null,
        'only locale characters',
    );
});

test('a /pl/ page’s requests carry _iarf_locale=pl_PL beside _locale=user; an English page’s do not', async () => {
    const globals = globalThis as {
        window?: { IARF_Settings?: unknown; IARF_Search_Settings?: unknown };
    };
    const saved = globals.window;
    try {
        globals.window = { IARF_Settings: POLISH_PAGE };
        const url = addRestLocale(new URL('iarf/v1/search?term=x', ROOT));
        assert.equal(
            url.toString(),
            `${ROOT}iarf/v1/search?term=x&_locale=user&_iarf_locale=pl_PL`,
        );
        assert.deepEqual(withRestLocale({ page: 2 }), {
            page: 2,
            _locale: 'user',
            _iarf_locale: 'pl_PL',
        });
        assert.equal(
            (withRestLocale(new URLSearchParams('term=a')) as URLSearchParams).toString(),
            'term=a&_locale=user&_iarf_locale=pl_PL',
        );

        globals.window = { IARF_Search_Settings: POLISH_PAGE };
        assert.equal(
            addRestLocale(new URL('iarf/v1/search', ROOT)).searchParams.get('_iarf_locale'),
            'pl_PL',
            'the search bridge’s settings carry the same fields',
        );

        globals.window = { IARF_Settings: ENGLISH_PAGE };
        const english = addRestLocale(new URL('iarf/v1/search?term=x', ROOT));
        assert.equal(english.toString(), `${ROOT}iarf/v1/search?term=x&_locale=user`);
        assert.deepEqual(withRestLocale(undefined), { _locale: 'user' });
    } finally {
        globals.window = saved;
    }
});

test('the API client adds _iarf_locale on a /pl/ page, never to provider URLs', async () => {
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { root: ROOT, nonce: 'nonce', ...POLISH_PAGE },
        dispatchEvent: () => true,
    };
    const { default: client } = await import('../src/api/client.ts');

    type Seen = { params?: unknown; url?: string };
    const capture = async (config: Seen) => ({
        data: config,
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
    });
    const options = { adapter: capture } as unknown as Record<string, unknown>;

    const read = await client.get<Seen>('iarf/v1/activity', { ...options, params: { page: 2 } });
    assert.deepEqual(read.data.params, { page: 2, _locale: 'user', _iarf_locale: 'pl_PL' });

    const written = await client.post<Seen>('iarf/v1/activity', { content: 'x' }, options);
    assert.deepEqual(
        written.data.params,
        { _locale: 'user', _iarf_locale: 'pl_PL' },
        'writes carry it too',
    );

    const upload = await client.put<Seen>(
        'https://www.googleapis.com/upload/drive/v3/files?upload_id=1',
        null,
        options,
    );
    assert.equal(upload.data.params, undefined, 'signed provider URLs are sent as issued');
});
