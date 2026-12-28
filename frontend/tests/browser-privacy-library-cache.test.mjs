import assert from 'node:assert/strict';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { readFileSync } from 'node:fs';

// Free Library stores a member's opened books under these prefixes
// (free_library_typescript readerBookCacheScope.ts pins the same strings).
const BOOK_CACHE = 'free-library-books-';
const BOOK_INDEX = 'freeLibraryBookCache:';

class MemoryStorage {
    constructor(entries = {}) {
        this.map = new Map(Object.entries(entries));
    }
    get length() {
        return this.map.size;
    }
    key(index) {
        return [...this.map.keys()][index] ?? null;
    }
    getItem(key) {
        return this.map.has(key) ? this.map.get(key) : null;
    }
    setItem(key, value) {
        this.map.set(key, String(value));
    }
    removeItem(key) {
        this.map.delete(key);
    }
}

const fakeCaches = (names) => ({
    names: new Set(names),
    async keys() {
        return [...this.names];
    },
    async delete(name) {
        return this.names.delete(name);
    },
});

let privacy;
before(async () => {
    const compiled = await build({
        entryPoints: [
            fileURLToPath(new URL('../src/shared/utils/browserPrivacy.ts', import.meta.url)),
        ],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
    });
    const module = { exports: {} };
    new Function('module', 'exports', compiled.outputFiles[0].text)(module, module.exports);
    privacy = module.exports;
});

const setUp = (local, cacheNames) => {
    globalThis.window = {
        localStorage: new MemoryStorage(local),
        sessionStorage: new MemoryStorage({ 'iarf-network-shell-notifications-preview-v1': 'x' }),
    };
    globalThis.caches = fakeCaches(cacheNames);
};

test('the Library book-cache prefixes are the ones the Library writes', () => {
    assert.equal(privacy.LIBRARY_BOOK_CACHE_PREFIX, BOOK_CACHE);
    assert.equal(privacy.LIBRARY_BOOK_INDEX_PREFIX, BOOK_INDEX);
});

test('signing out removes every Library book copy and index, and nothing else', async () => {
    setUp(
        {
            [`${BOOK_INDEX}v1:1049`]: '{}',
            [`${BOOK_INDEX}v1:public`]: '{}',
            'free-library-pdf-fit-v1': 'page',
            'iarf-network-browser-user-v1': '1049',
        },
        [
            `${BOOK_CACHE}v1-1049`,
            `${BOOK_CACHE}v1-public`,
            'iarf-static-assets',
            'workbox-precache-v2',
        ],
    );
    await privacy.clearPrivateBrowserState();
    assert.deepEqual([...globalThis.caches.names].sort(), [
        'iarf-static-assets',
        'workbox-precache-v2',
    ]);
    assert.equal(window.localStorage.getItem(`${BOOK_INDEX}v1:1049`), null);
    assert.equal(window.localStorage.getItem(`${BOOK_INDEX}v1:public`), null);
    assert.equal(window.localStorage.getItem('free-library-pdf-fit-v1'), 'page');
    assert.equal(window.localStorage.getItem('iarf-network-browser-user-v1'), '1049');
    assert.equal(
        window.sessionStorage.getItem('iarf-network-shell-notifications-preview-v1'),
        null,
    );
});

test('the index keys go before the caches, so an interrupted sign-out leaves nothing readable', () => {
    setUp({ [`${BOOK_INDEX}v1:1049`]: '{}' }, [`${BOOK_CACHE}v1-1049`]);
    void privacy.clearPrivateBrowserState();
    assert.equal(window.localStorage.getItem(`${BOOK_INDEX}v1:1049`), null);
});

test('a different person, or nobody, on the next Network page clears the books too', async () => {
    setUp({ 'iarf-network-browser-user-v1': '1049', [`${BOOK_INDEX}v1:1049`]: '{}' }, [
        `${BOOK_CACHE}v1-1049`,
    ]);
    privacy.syncBrowserUserBoundary(0);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(globalThis.caches.names.size, 0);
    assert.equal(window.localStorage.getItem('iarf-network-browser-user-v1'), '0');

    setUp({ 'iarf-network-browser-user-v1': '1049', [`${BOOK_INDEX}v1:1049`]: '{}' }, [
        `${BOOK_CACHE}v1-1049`,
    ]);
    privacy.syncBrowserUserBoundary(1049);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(globalThis.caches.names.size, 1, 'the same person keeps their books');
});

test('no Cache API and unavailable storage are not errors', async () => {
    globalThis.window = {
        get localStorage() {
            throw new Error('denied');
        },
        sessionStorage: new MemoryStorage(),
    };
    delete globalThis.caches;
    await privacy.clearPrivateBrowserState();
});

test('a first Network page with no recorded person still clears another person’s books', async () => {
    setUp({ [`${BOOK_INDEX}v1:1049`]: '{}' }, [`${BOOK_CACHE}v1-1049`]);
    privacy.syncBrowserUserBoundary(0);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(window.localStorage.getItem(`${BOOK_INDEX}v1:1049`), null);
    assert.equal(globalThis.caches.names.size, 0);

    setUp({ [`${BOOK_INDEX}v1:1049`]: '{}' }, [`${BOOK_CACHE}v1-1049`]);
    privacy.syncBrowserUserBoundary(1049);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(globalThis.caches.names.size, 1, 'the person’s own books stay');

    setUp({ [`${BOOK_INDEX}v1:public`]: '{}' }, [`${BOOK_CACHE}v1-public`]);
    privacy.syncBrowserUserBoundary(0);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(
        globalThis.caches.names.size,
        1,
        'signed-out copies stay for a signed-out visitor',
    );
});

test('clearing settles even where a service worker never becomes ready', async () => {
    setUp({ [`${BOOK_INDEX}v1:1049`]: '{}' }, [`${BOOK_CACHE}v1-1049`]);
    const original = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', {
        value: { serviceWorker: { ready: new Promise(() => {}) } },
        configurable: true,
    });
    try {
        await privacy.clearPrivateBrowserState();
        assert.equal(globalThis.caches.names.size, 0);
    } finally {
        if (original) Object.defineProperty(globalThis, 'navigator', original);
    }
});

test('signed-out pages remove other people’s kept books, the login page included', () => {
    const php = readFileSync(
        fileURLToPath(
            new URL('../../wp-content/plugins/iarf-network/iarf-network.php', import.meta.url),
        ),
        'utf8',
    );
    const body = php.match(
        /function iarf_network_print_library_book_cleanup\(\) \{([\s\S]*?)\n\}\n/,
    )?.[1];
    assert.ok(body, 'the cleanup function exists');
    assert.match(body, /if \( is_user_logged_in\(\) \) \{\s*return;/);
    assert.match(body, new RegExp(`indexOf\\('${BOOK_INDEX}'\\) === 0`));
    assert.match(body, new RegExp(`indexOf\\('${BOOK_CACHE}'\\) === 0`));
    assert.match(body, /!\/:public\$\/\.test\(key\)/);
    assert.match(body, /!\/-public\$\/\.test\(name\)/);
    assert.match(php, /add_action\( 'wp_footer', 'iarf_network_print_library_book_cleanup', 5 \);/);
    assert.match(
        php,
        /add_action\( 'login_footer', 'iarf_network_print_library_book_cleanup', 5 \);/,
    );
});

test('the course-text draft and learner-place prefixes are the ones the editor and the course view write', () => {
    assert.equal(privacy.COURSE_DEVICE_DRAFT_PREFIX, 'iarf-lms-text-draft:');
    assert.equal(privacy.LEARNER_PLACE_PREFIX, 'iarf-learner-place:');
});

test('signing out removes the unsaved course texts and learner places kept on this device, and nothing else', async () => {
    setUp(
        {
            'iarf-lms-text-draft:5:6': '{"title":"Draft"}',
            'iarf-lms-text-draft:5:6:fr': '{"title":"Brouillon"}',
            'iarf-learner-place:5:6': '{"value":1}',
            'iarf-network-browser-user-v1': '1049',
            'iarf-network-unrelated-v1': 'keep',
        },
        [],
    );
    await privacy.clearOnSignOut();
    assert.deepEqual([...globalThis.window.localStorage.map.keys()].sort(), [
        'iarf-network-browser-user-v1',
        'iarf-network-unrelated-v1',
    ]);
});

const COURSE_TEXT = 'iarf-lms-text-draft:5:6';
const LEARNER_PLACE = 'iarf-learner-place:5:6';
const LAST_SIGNED_IN = 'iarf-network-last-signed-in-v1';

const stored = (key) => globalThis.window.localStorage.getItem(key);

/** A person signed in once, with a course text and a learner place kept on the device. */
const signedInWithCourseMaterial = () => {
    setUp({}, []);
    privacy.syncBrowserUserBoundary(1049);
    globalThis.window.localStorage.setItem(COURSE_TEXT, '{"title":"Draft"}');
    globalThis.window.localStorage.setItem(LEARNER_PLACE, '{"value":1}');
};

test('a page that loads for nobody keeps the course texts and learner places', () => {
    signedInWithCourseMaterial();
    privacy.syncBrowserUserBoundary(0);
    assert.notEqual(stored(COURSE_TEXT), null);
    assert.notEqual(stored(LEARNER_PLACE), null);
    assert.equal(stored(LAST_SIGNED_IN), '1049');
});

test('the same person signing in again after the session ran out keeps the course texts and learner places', () => {
    signedInWithCourseMaterial();
    privacy.syncBrowserUserBoundary(0);
    privacy.syncBrowserUserBoundary(1049);
    assert.notEqual(stored(COURSE_TEXT), null);
    assert.notEqual(stored(LEARNER_PLACE), null);
});

test('a different person who signs in removes the course texts and learner places, after a page for nobody', () => {
    signedInWithCourseMaterial();
    privacy.syncBrowserUserBoundary(0);
    privacy.syncBrowserUserBoundary(2008);
    assert.equal(stored(COURSE_TEXT), null);
    assert.equal(stored(LEARNER_PLACE), null);
    assert.equal(stored(LAST_SIGNED_IN), '2008');
});

test('with no last person known, the course texts and learner places stay', () => {
    setUp(
        {
            'iarf-network-browser-user-v1': '1049',
            [COURSE_TEXT]: '{"title":"Draft"}',
            [LEARNER_PLACE]: '{"value":1}',
        },
        [],
    );
    privacy.syncBrowserUserBoundary(2008);
    assert.notEqual(stored(COURSE_TEXT), null);
    assert.notEqual(stored(LEARNER_PLACE), null);
    assert.equal(stored(LAST_SIGNED_IN), '2008');
});
