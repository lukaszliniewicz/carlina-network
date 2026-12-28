import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

type Call = { url: string; nonce: string | null };
let calls: Call[] = [];
let answer: () => Response = () => Response.json({});

Object.assign(globalThis, {
    window: {
        IARF_Settings: { root: 'https://example.test/wp-json/', nonce: 'n1' },
        location: { href: 'https://example.test/network/courses/peace/' },
    },
    fetch: async (url: string, init: RequestInit) => {
        calls.push({ url, nonce: new Headers(init.headers).get('X-WP-Nonce') });
        return answer();
    },
});

const { readEarly, startEarlyRead } = await import('../src/api/earlyReads.ts');
const { catalogueRead, courseRead, lmsSettingsRead } = await import('../src/api/courseReads.ts');

beforeEach(() => {
    calls = [];
    answer = () => Response.json({ from: 'early' });
});

const asked = async <T>(value: T) => {
    calls.push({ url: 'the app', nonce: null });
    return value;
};

test('the app takes an answer already under way, once', async () => {
    const { path, params } = courseRead('peace', 'de');
    void startEarlyRead(path, params);
    assert.deepEqual(calls, [
        {
            url: 'https://example.test/wp-json/iarf-lms/v1/courses/by-slug/peace?_locale=user&lang=de',
            nonce: 'n1',
        },
    ]);
    const app = () => asked({ from: 'app' });
    assert.deepEqual(await readEarly(path, params, app), { from: 'early' });
    assert.deepEqual(await readEarly(path, params, app), { from: 'app' }, 'a refresh asks again');
    assert.equal(calls.length, 2);
});

test('another language, course or setting is another read', async () => {
    void startEarlyRead(courseRead('peace', 'de').path, courseRead('peace', 'de').params);
    for (const read of [
        courseRead('peace', 'fr'),
        courseRead('peace'),
        courseRead('hope', 'de'),
        courseRead('peace', 'de', { view: 'working_draft' }),
        courseRead('peace', 'de', { useSiteDefaultFallback: true }),
        lmsSettingsRead(),
    ])
        assert.deepEqual(
            await readEarly(read.path, read.params, () => asked({ from: 'app' })),
            { from: 'app' },
            JSON.stringify(read),
        );
    assert.deepEqual(
        await readEarly(courseRead('peace', 'de').path, { lang: 'de' }, () => asked(null)),
        { from: 'early' },
    );
});

test('a refused or broken early read is made again by the app', async () => {
    const { path, params } = catalogueRead('en', false);
    for (const failure of [
        () => new Response('{}', { status: 403 }),
        () => new Response('<html>', { status: 200 }),
        () => {
            throw new TypeError('offline');
        },
    ]) {
        answer = failure;
        void startEarlyRead(path, params).catch(() => undefined);
        assert.deepEqual(await readEarly(path, params, () => asked({ from: 'app' })), {
            from: 'app',
        });
    }
});

test('an answer that waited too long is not used', async (context) => {
    context.mock.timers.enable({ apis: ['Date'], now: 0 });
    const { path, params } = lmsSettingsRead('de');
    void startEarlyRead(path, params);
    context.mock.timers.tick(30_001);
    assert.deepEqual(await readEarly(path, params, () => asked({ from: 'app' })), { from: 'app' });
});
