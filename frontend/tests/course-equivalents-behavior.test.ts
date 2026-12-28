import test from 'node:test';
import assert from 'node:assert/strict';
import {
    courseReadLanguage,
    courseSubPath,
    isCourseOverviewPath,
    resolveCourseLanguageChoice,
    resolveCourseEquivalentRedirect,
} from '../src/features/lms/pages/CourseView/prefixedContentLanguage.ts';
import { resolveCourseContentLanguagePreference } from '../src/features/lms/pages/CourseView/contentLanguagePreference.ts';
import { coursePath, pathSegment, sameSlug } from '../src/features/lms/utils/permalinks.ts';

const APP_ROOT = '/network';

// Router-level prefix handling (basename, navigation guard, registry) is
// covered in prefixed-routes.test.ts.

test('a prefixed request language outranks ?lang, storage and the browser', () => {
    const preference = resolveCourseContentLanguagePreference({
        explicitContentLanguage: 'pl',
        explicitLanguage: 'de',
        savedLanguage: 'nl',
        browserLanguage: 'ja',
        siteLocale: 'en-US',
        documentLanguage: 'en-US',
    });
    assert.equal(preference.requestedLanguage, 'pl');
    assert.equal(preference.origin, 'explicit');
    assert.equal(preference.useSiteDefaultFallback, false);
});

test('without a prefix the existing precedence is unchanged', () => {
    assert.equal(
        resolveCourseContentLanguagePreference({ explicitLanguage: 'de', savedLanguage: 'pl' })
            .origin,
        'explicit',
    );
    assert.equal(
        resolveCourseContentLanguagePreference({ savedLanguage: 'pl', browserLanguage: 'ja' })
            .origin,
        'saved',
    );
    assert.equal(
        resolveCourseContentLanguagePreference({ browserLanguage: 'ja' }).origin,
        'automatic',
    );
});

const equivalents = {
    pl: 'https://iarf.test/pl/network/courses/test-course/',
    de: 'https://iarf.test/de/network/courses/test-course/',
};

test('a saved translated preference forwards to its equivalent once', () => {
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'pl',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
        }),
        equivalents['pl'],
    );
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'pl-PL',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
        }),
        equivalents['pl'],
    );
});

test('no forward for the source language, no equivalent, explicit choices or sub-routes', () => {
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'en',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
        }),
        undefined,
    );
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'nl',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
        }),
        undefined,
    );
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'explicit',
            requestedLanguage: 'pl',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
        }),
        undefined,
    );
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'pl',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: false,
        }),
        undefined,
    );
});

test('signed-in readers are not forwarded; a forward keeps query and hash', () => {
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'pl',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
            signedIn: true,
        }),
        undefined,
    );
    assert.equal(
        resolveCourseEquivalentRedirect({
            origin: 'saved',
            requestedLanguage: 'pl',
            sourceLanguage: 'en',
            equivalents,
            isOverviewRoute: true,
            search: '?utm_source=news&lang=de&ref=a%26b',
            hash: '#about',
        }),
        'https://iarf.test/pl/network/courses/test-course/?utm_source=news&ref=a%26b#about',
    );
});

test('anonymous bare reads follow the URL, not a saved or browser language', () => {
    assert.equal(
        courseReadLanguage({ origin: 'saved', requestedLanguage: 'pl', signedIn: false }),
        undefined,
    );
    assert.equal(
        courseReadLanguage({ origin: 'automatic', requestedLanguage: 'pl', signedIn: false }),
        undefined,
    );
    assert.equal(
        courseReadLanguage({ origin: 'explicit', requestedLanguage: 'de', signedIn: false }),
        'de',
    );
    assert.equal(
        courseReadLanguage({ origin: 'saved', requestedLanguage: 'pl', signedIn: true }),
        'pl',
    );
    assert.equal(
        courseReadLanguage({ origin: 'automatic', requestedLanguage: 'pl', signedIn: true }),
        'pl',
    );
});

test('the path below a course overview is read from bare application paths', () => {
    assert.equal(
        courseSubPath('/network/courses/x/content/session-one/', APP_ROOT),
        'content/session-one/',
    );
    assert.equal(courseSubPath('/network/courses/x/discussion', APP_ROOT), 'discussion/');
    assert.equal(courseSubPath('/network/courses/x/', APP_ROOT), '');
    assert.equal(courseSubPath('/network/courses/', APP_ROOT), '');
    assert.equal(courseSubPath('/network/activity', APP_ROOT), '');
});

test('only the overview counts as the overview route', () => {
    assert.equal(isCourseOverviewPath('/network/courses/x/', APP_ROOT), true);
    assert.equal(isCourseOverviewPath('/network/courses/x', APP_ROOT), true);
    assert.equal(isCourseOverviewPath('/network/courses/x/content/3', APP_ROOT), false);
    assert.equal(isCourseOverviewPath('/network/courses/', APP_ROOT), false);
});

test('choosing a course language opens equivalents from the overview only', () => {
    const base = {
        sourceLanguage: 'en',
        equivalents: { pl: 'https://example.test/pl/network/courses/x/' },
        bareUrl: 'https://example.test/network/courses/x/',
    };
    assert.deepEqual(
        resolveCourseLanguageChoice({
            ...base,
            language: 'pl',
            contentLanguage: null,
            isOverviewRoute: true,
        }),
        { kind: 'navigate', url: 'https://example.test/pl/network/courses/x/' },
    );
    assert.deepEqual(
        resolveCourseLanguageChoice({
            ...base,
            language: 'pl',
            contentLanguage: null,
            isOverviewRoute: false,
        }),
        { kind: 'in-place' },
    );
    assert.deepEqual(
        resolveCourseLanguageChoice({
            ...base,
            language: 'en',
            contentLanguage: 'pl',
            isOverviewRoute: true,
        }),
        { kind: 'navigate', url: 'https://example.test/network/courses/x/' },
    );
    assert.deepEqual(
        resolveCourseLanguageChoice({
            ...base,
            language: 'de',
            contentLanguage: 'pl',
            isOverviewRoute: true,
        }),
        { kind: 'navigate', url: 'https://example.test/network/courses/x/?lang=de' },
    );
    assert.deepEqual(
        resolveCourseLanguageChoice({
            ...base,
            language: 'de',
            contentLanguage: null,
            isOverviewRoute: true,
        }),
        { kind: 'in-place' },
    );
});

test('a prefixed sub-route opens the same page in the chosen language', () => {
    const base = {
        sourceLanguage: 'en',
        equivalents: {
            pl: 'https://example.test/pl/network/courses/x/',
            de: 'https://example.test/de/network/courses/x/',
        },
        bareUrl: 'https://example.test/network/courses/x/',
        contentLanguage: 'pl',
        isOverviewRoute: false,
        subPath: 'content/session-one/',
    };
    assert.deepEqual(resolveCourseLanguageChoice({ ...base, language: 'de' }), {
        kind: 'navigate',
        url: 'https://example.test/de/network/courses/x/content/session-one/',
    });
    assert.deepEqual(resolveCourseLanguageChoice({ ...base, language: 'en' }), {
        kind: 'navigate',
        url: 'https://example.test/network/courses/x/content/session-one/',
    });
    assert.deepEqual(resolveCourseLanguageChoice({ ...base, language: 'nl' }), {
        kind: 'navigate',
        url: 'https://example.test/network/courses/x/content/session-one/?lang=nl',
    });
    // A bare sub-route keeps the in-place switch.
    assert.deepEqual(
        resolveCourseLanguageChoice({ ...base, contentLanguage: null, language: 'de' }),
        { kind: 'in-place' },
    );
    // The overview ignores a sub-path.
    assert.deepEqual(
        resolveCourseLanguageChoice({ ...base, isOverviewRoute: true, language: 'de' }),
        { kind: 'navigate', url: 'https://example.test/de/network/courses/x/' },
    );
});

test('stored percent-encoded slugs are encoded once in course paths', () => {
    assert.equal(pathSegment('discussion-series'), 'discussion-series');
    assert.equal(pathSegment('%e6%97%a5%e6%9c%ac'), '%E6%97%A5%E6%9C%AC');
    assert.equal(pathSegment('100%'), '100%25');
    const globals = globalThis as unknown as { window?: unknown };
    const previousWindow = globals.window;
    globals.window = { IARF_Settings: { app_root: '/network' } };
    try {
        assert.equal(
            coursePath({ id: 43, slug: '%e6%97%a5%e6%9c%ac' }, 'content', {
                slug: '%e5%85%a5%e9%96%80',
            }),
            '/network/courses/%E6%97%A5%E6%9C%AC/content/%E5%85%A5%E9%96%80/',
        );
    } finally {
        globals.window = previousWindow;
    }
});

test('a stored percent-encoded slug matches the decoded route parameter', () => {
    // The slug WordPress stored for a title ending in 自由宗教.
    const stored = 'understanding-free-religion-jiyu-shukyo-%e8%87%aa%e7%94%b1%e5%ae%97%e6%95%99';
    assert.equal(sameSlug(stored, 'understanding-free-religion-jiyu-shukyo-自由宗教'), true);
    assert.equal(
        sameSlug(
            stored,
            'understanding-free-religion-jiyu-shukyo-%E8%87%AA%E7%94%B1%E5%AE%97%E6%95%99',
        ),
        true,
    );
    assert.equal(sameSlug(stored, decodeURIComponent(pathSegment(stored))), true);
    assert.equal(
        sameSlug(
            'free-religion-and-the-tokyo-kiitsu-kyokai',
            'free-religion-and-the-tokyo-kiitsu-kyokai',
        ),
        true,
    );
    assert.equal(sameSlug(stored, 'understanding-free-religion-jiyu-shukyo'), false);
    assert.equal(sameSlug('100%', '100%'), true);
    assert.equal(sameSlug(undefined, 'undefined'), false);
    assert.equal(sameSlug('', ''), false);
});
