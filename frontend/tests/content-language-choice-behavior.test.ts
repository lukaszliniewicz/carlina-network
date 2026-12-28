import test from 'node:test';
import assert from 'node:assert/strict';
import {
    CONTENT_LANGUAGE_KEY,
    clearContentLanguageChoice,
    consentCookieGranted,
    functionalStorageAllowed,
    readContentLanguageChoice,
    themeLanguageApi,
    loadedPath,
    themeDecidedRoute,
    themeForwardsContentLanguage,
    themeOwnsContentLanguage,
    writeContentLanguageChoice,
} from '../src/features/lms/contentLanguageChoice.ts';

type MemoryStorage = {
    data: Map<string, string>;
    calls: string[];
    store: {
        getItem: (key: string) => string | null;
        setItem: (key: string, value: string) => void;
        removeItem: (key: string) => void;
    };
};

const memoryStorage = (
    initial: Record<string, string> = {},
    throwOnWrite = false,
): MemoryStorage => {
    const data = new Map(Object.entries(initial));
    const calls: string[] = [];
    return {
        data,
        calls,
        store: {
            getItem(key) {
                calls.push(`get:${key}`);
                return data.has(key) ? data.get(key)! : null;
            },
            setItem(key, value) {
                calls.push(`set:${key}`);
                if (throwOnWrite) throw new Error('storage is blocked');
                data.set(key, value);
            },
            removeItem(key) {
                calls.push(`remove:${key}`);
                data.delete(key);
            },
        },
    };
};

const RULE = { name: 'iarf_cookie_consent', version: '1.0', key: 'functional' };
// No consent tool: the explicit choice is kept.
const ALLOWED = { functional_storage_consent: null };
// A consent tool: the cookie decides, and without the cookie nothing is kept.
const DENIED = { functional_storage_consent: RULE };

const consentCookie = (value: unknown = { version: '1.0', functional: true }) =>
    `iarf_cookie_consent=${encodeURIComponent(JSON.stringify(value))}`;

const scope = globalThis as unknown as { window?: unknown; document?: unknown };

const installEnvironment = (options: {
    storage?: MemoryStorage;
    settings?: unknown;
    api?: unknown;
    cookie?: string;
    withoutWindow?: boolean;
    withoutStorage?: boolean;
    loaded?: unknown;
    pathname?: string;
}) => {
    const storage = options.storage;
    const localStorage = options.withoutStorage ? undefined : storage?.store;
    if (options.withoutWindow) {
        delete scope.window;
    } else {
        scope.window = {
            localStorage,
            ...(options.api === undefined ? {} : { IARFContentLanguage: options.api }),
            ...(options.settings === undefined ? {} : { IARF_Settings: options.settings }),
            ...(options.loaded === undefined
                ? {}
                : {
                      performance: {
                          getEntriesByType: (type: string) =>
                              type === 'navigation' ? options.loaded : [],
                      },
                  }),
            location: { pathname: options.pathname ?? '/network/courses/example/' },
        };
    }
    scope.document = { cookie: options.cookie ?? '' };
};

test.afterEach(() => {
    delete scope.window;
    delete scope.document;
});

const themeApi = (overrides: Record<string, unknown> = {}) => {
    const calls: string[] = [];
    return {
        calls,
        api: {
            version: '1',
            get: () => {
                calls.push('get');
                return 'pl';
            },
            set: (language: string) => {
                calls.push(`set:${language}`);
                return 'saved';
            },
            clear: () => {
                calls.push('clear');
            },
            ...overrides,
        },
    };
};

test('the theme API owns reads, writes and clears and the plain key stays untouched', () => {
    const storage = memoryStorage({ [CONTENT_LANGUAGE_KEY]: 'de' });
    const theme = themeApi();
    installEnvironment({ storage, settings: ALLOWED, api: theme.api });

    assert.equal(themeLanguageApi(), theme.api);
    assert.equal(readContentLanguageChoice(), 'pl');
    assert.equal(writeContentLanguageChoice('nl'), 'saved');
    assert.deepEqual(theme.calls, ['get', 'set:nl']);
    assert.deepEqual(storage.calls, []);
    assert.equal(storage.data.get(CONTENT_LANGUAGE_KEY), 'de');

    clearContentLanguageChoice();
    assert.deepEqual(theme.calls, ['get', 'set:nl', 'clear']);
    assert.deepEqual(storage.calls, []);
});

test('the theme result is passed through, including a language it does not serve', () => {
    installEnvironment({ api: themeApi({ set: () => 'invalid' }).api });
    assert.equal(writeContentLanguageChoice('ja'), 'invalid');

    installEnvironment({ api: themeApi({ set: () => 'consent-required' }).api });
    assert.equal(writeContentLanguageChoice('pl'), 'consent-required');
});

test('without the API a choice is read and written only where the server allows storage', () => {
    const storage = memoryStorage({ [CONTENT_LANGUAGE_KEY]: 'de' });
    installEnvironment({ storage, settings: DENIED });

    assert.equal(readContentLanguageChoice(), '');
    assert.equal(writeContentLanguageChoice('pl'), 'consent-required');
    assert.deepEqual(storage.calls, []);
    assert.equal(storage.data.get(CONTENT_LANGUAGE_KEY), 'de');

    installEnvironment({ storage });
    assert.equal(readContentLanguageChoice(), '');
    assert.equal(writeContentLanguageChoice('pl'), 'consent-required');
    assert.deepEqual(storage.calls, []);

    installEnvironment({ storage, settings: ALLOWED });
    assert.equal(readContentLanguageChoice(), 'de');
    assert.equal(writeContentLanguageChoice('pl'), 'saved');
    assert.equal(storage.data.get(CONTENT_LANGUAGE_KEY), 'pl');
    assert.deepEqual(storage.calls, ['get:iarf-content-language', 'set:iarf-content-language']);
});

test('a malformed answer from the server keeps nothing, whatever the cookie says', () => {
    const storage = memoryStorage({ [CONTENT_LANGUAGE_KEY]: 'de' });
    for (const settings of [
        { functional_storage_consent: [] },
        { functional_storage_consent: true },
        { functional_storage_consent: 'yes' },
        { functional_storage_consent: { name: '', version: '1.0', key: 'functional' } },
        {
            functional_storage_consent: {
                name: 'iarf_cookie_consent',
                version: 1,
                key: 'functional',
            },
        },
        {},
    ]) {
        installEnvironment({ storage, settings, cookie: consentCookie() });
        assert.equal(readContentLanguageChoice(), '');
        assert.equal(writeContentLanguageChoice('pl'), 'consent-required');
    }
    assert.deepEqual(storage.calls, []);
    assert.equal(storage.data.get(CONTENT_LANGUAGE_KEY), 'de');
});

test('accepting and withdrawing consent take effect without a reload', () => {
    const storage = memoryStorage({});
    installEnvironment({ storage, settings: DENIED });
    assert.equal(writeContentLanguageChoice('pl'), 'consent-required');

    (scope.document as { cookie: string }).cookie = consentCookie();
    assert.equal(writeContentLanguageChoice('pl'), 'saved');
    assert.equal(readContentLanguageChoice(), 'pl');

    (scope.document as { cookie: string }).cookie = consentCookie({
        version: '1.0',
        functional: false,
    });
    assert.equal(readContentLanguageChoice(), '');
    assert.equal(writeContentLanguageChoice('nl'), 'consent-required');
    assert.equal(storage.data.get(CONTENT_LANGUAGE_KEY), 'pl');
});

test('consent is read in the released format: version equal, key strictly true', () => {
    const cases: Array<[string, boolean]> = [
        [`other=1; ${consentCookie()}; tail=2`, true],
        [consentCookie({ version: '1.0', functional: true, extra: 'x' }), true],
        [consentCookie({ version: '0.9', functional: true }), false],
        [consentCookie({ version: '1.0', functional: 'yes' }), false],
        [consentCookie({ version: '1.0', functional: 1 }), false],
        [consentCookie({ version: '1.0' }), false],
        [consentCookie(null), false],
        ['iarf_cookie_consent=%7Bbroken', false],
        ['iarf_cookie_consent=', false],
        ['', false],
        ['session=abc', false],
        [
            `xiarf_cookie_consent=${encodeURIComponent(JSON.stringify({ version: '1.0', functional: true }))}`,
            false,
        ],
    ];
    for (const [cookie, expected] of cases) {
        assert.equal(consentCookieGranted(cookie, RULE), expected, cookie);
    }
    assert.equal(consentCookieGranted(consentCookie(), { ...RULE, key: 'other' }), false);
    assert.equal(consentCookieGranted(consentCookie(), null), false);
    assert.equal(consentCookieGranted(consentCookie(), []), false);
    assert.equal(
        consentCookieGranted(consentCookie(), { name: 'iarf_cookie_consent', version: '1.0' }),
        false,
    );
});

test('a throwing store is unavailable, never an exception or a false save', () => {
    const storage = memoryStorage({}, true);
    installEnvironment({ storage, settings: ALLOWED });
    assert.equal(writeContentLanguageChoice('pl'), 'unavailable');
});

test('no window, no document and no store never throw', () => {
    installEnvironment({ withoutWindow: true });
    assert.equal(readContentLanguageChoice(), '');
    assert.equal(writeContentLanguageChoice('pl'), 'unavailable');
    assert.doesNotThrow(() => clearContentLanguageChoice());
    assert.equal(themeLanguageApi(), undefined);

    installEnvironment({ withoutStorage: true, settings: ALLOWED });
    assert.equal(readContentLanguageChoice(), '');
    assert.equal(writeContentLanguageChoice('pl'), 'unavailable');
    assert.doesNotThrow(() => clearContentLanguageChoice());

    delete scope.document;
    installEnvironment({ withoutWindow: true });
    assert.equal(readContentLanguageChoice(), '');
});

test('a malformed theme API is ignored in favour of the plain key', () => {
    const malformed = [
        { version: '2', get: () => 'pl', set: () => 'saved', clear: () => {} },
        { version: 1, get: () => 'pl', set: () => 'saved', clear: () => {} },
        { version: '1', get: 'pl', set: () => 'saved', clear: () => {} },
        { version: '1', get: () => 'pl', set: () => 'saved' },
        'IARFContentLanguage',
        null,
    ];

    for (const api of malformed) {
        const storage = memoryStorage({ [CONTENT_LANGUAGE_KEY]: 'de' });
        installEnvironment({ storage, settings: ALLOWED, api });
        assert.equal(themeLanguageApi(), undefined);
        assert.equal(readContentLanguageChoice(), 'de');
        assert.equal(writeContentLanguageChoice('nl'), 'saved');
        assert.equal(storage.data.get(CONTENT_LANGUAGE_KEY), 'nl');
    }
});

test('clear uses the theme API when present and removes the plain key otherwise', () => {
    const theme = themeApi();
    installEnvironment({ storage: memoryStorage(), api: theme.api });
    clearContentLanguageChoice();
    assert.deepEqual(theme.calls, ['clear']);

    const storage = memoryStorage({ [CONTENT_LANGUAGE_KEY]: 'de' });
    installEnvironment({ storage });
    clearContentLanguageChoice();
    assert.deepEqual(storage.calls, ['remove:iarf-content-language']);
    assert.equal(storage.data.has(CONTENT_LANGUAGE_KEY), false);
});

test('functionalStorageAllowed follows the server answer and the cookie it names', () => {
    assert.equal(functionalStorageAllowed(), false);
    installEnvironment({ settings: ALLOWED });
    assert.equal(functionalStorageAllowed(), true);
    installEnvironment({ settings: DENIED, cookie: consentCookie() });
    assert.equal(functionalStorageAllowed(), true);
    installEnvironment({
        settings: DENIED,
        cookie: consentCookie({ version: '1.0', functional: false }),
    });
    assert.equal(functionalStorageAllowed(), false);
    installEnvironment({ withoutWindow: true });
    assert.equal(functionalStorageAllowed(), false);
});

test('the theme forwards when it owns the choice or its runtime is present', () => {
    installEnvironment({ storage: memoryStorage() });
    assert.equal(themeForwardsContentLanguage({ content_language_control: 'theme' }), true);
    assert.equal(themeForwardsContentLanguage({ content_language_control: '' }), false);
    assert.equal(themeForwardsContentLanguage(null), false);

    installEnvironment({ storage: memoryStorage(), api: themeApi().api });
    assert.equal(themeForwardsContentLanguage({ content_language_control: '' }), true);

    installEnvironment({ storage: memoryStorage(), api: { version: '2', get: () => 'pl' } });
    assert.equal(themeForwardsContentLanguage({ content_language_control: '' }), false);

    installEnvironment({ withoutWindow: true });
    assert.equal(themeForwardsContentLanguage({}), false);
});

test('loadedPath reads the path the document loaded at', () => {
    installEnvironment({ loaded: [{ name: 'https://example.org/pl/network/courses/x/?a=1#b' }] });
    assert.equal(loadedPath(), '/pl/network/courses/x/');
    installEnvironment({ loaded: [] });
    assert.equal(loadedPath(), '');
    installEnvironment({ loaded: [{ name: 'not a url' }] });
    assert.equal(loadedPath(), '');
    installEnvironment({});
    assert.equal(loadedPath(), '');
    installEnvironment({ withoutWindow: true });
    assert.equal(loadedPath(), '');
});

test('the loaded route is the theme’s; in-app navigation elsewhere is the app’s', () => {
    const owned = { content_language_control: 'theme' };
    const course = 'https://example.org/network/courses/example';
    installEnvironment({ loaded: [{ name: course }] });
    assert.equal(themeDecidedRoute({}), false, 'no theme runtime, no theme decision');
    assert.equal(themeDecidedRoute(owned), true, 'the loaded route, trailing slash or not');
    installEnvironment({ loaded: [{ name: course }], api: themeApi().api });
    assert.equal(themeDecidedRoute({}), true, 'the API alone counts');
    installEnvironment({
        loaded: [{ name: course }],
        pathname: '/network/courses/example/content/',
    });
    assert.equal(themeDecidedRoute(owned), false, 'in-app navigation to another path');
    installEnvironment({});
    assert.equal(themeDecidedRoute(owned), true, 'unknown load path defers to the theme');
    // The in-app canonical redirect writes uppercase escapes; the server lowercase.
    installEnvironment({
        loaded: [{ name: 'https://example.org/network/courses/%e6%97%a5%e6%9c%ac/' }],
        pathname: '/network/courses/%E6%97%A5%E6%9C%AC',
    });
    assert.equal(themeDecidedRoute(owned), true, 'escaping does not make a new route');
    installEnvironment({
        loaded: [{ name: 'https://example.org/network/courses/%zz/' }],
        pathname: '/network/courses/%zz/',
    });
    assert.equal(themeDecidedRoute(owned), true, 'a malformed escape compares as written');
});

test('themeOwnsContentLanguage only follows the theme owner', () => {
    assert.equal(themeOwnsContentLanguage({ content_language_control: 'theme' }), true);
    assert.equal(themeOwnsContentLanguage({ content_language_control: '' }), false);
    assert.equal(themeOwnsContentLanguage({ content_language_control: 'plugin' }), false);
    assert.equal(themeOwnsContentLanguage({}), false);
    assert.equal(themeOwnsContentLanguage(null), false);
    assert.equal(themeOwnsContentLanguage(undefined), false);
    assert.equal(themeOwnsContentLanguage({ content_language_control: 'THEME' }), false);
});
