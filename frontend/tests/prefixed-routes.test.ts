import test from 'node:test';
import assert from 'node:assert/strict';
import {
    classifyPrefixedRoute,
    clearCourseEquivalents,
    courseEquivalentLanguages,
    courseRouteKey,
    prefixedRouteHref,
    recordCourseEquivalents,
    rememberServedCourse,
    resolvePrefixedNavigation,
    resolveRoutePrefix,
    searchWithoutLanguage,
    staysInPrefixedApp,
    stripRoutePrefix,
} from '../src/shared/navigation/prefixedRoutes.ts';

const APP_ROOT = '/network';
const COURSE = '/network/courses/test-course/';
const known = (languages: Record<string, readonly string[]>) => (course: string) =>
    languages[course];

const navigate = (
    previousPathname: string,
    pathname: string,
    {
        search = '',
        hash = '',
        languages = { 'test-course': ['pl'] } as Record<string, readonly string[]>,
        prefixedCatalogue = true,
    } = {},
) =>
    resolvePrefixedNavigation({
        previousPathname,
        pathname,
        search,
        hash,
        language: 'pl',
        appRoot: APP_ROOT,
        courseLanguages: known(languages),
        prefixedCatalogue,
    });

test('prefixed mode needs an accepted, launched content language on its own prefix', () => {
    const settings = { content_language: 'pl', public_content_languages: ['de', 'pl'] };
    assert.equal(resolveRoutePrefix(settings, '/pl/network/courses/x/'), 'pl');
    assert.equal(resolveRoutePrefix(settings, '/pl'), 'pl');
    assert.equal(resolveRoutePrefix(settings, '/network/courses/x/'), '');
    assert.equal(resolveRoutePrefix(settings, '/plx/network/courses/x/'), '');
    assert.equal(
        resolveRoutePrefix({ ...settings, public_content_languages: ['de'] }, '/pl/network/'),
        '',
    );
    assert.equal(resolveRoutePrefix({ ...settings, content_language: 'PL' }, '/PL/network/'), '');
    assert.equal(resolveRoutePrefix({ ...settings, content_language: null }, '/pl/network/'), '');
    assert.equal(resolveRoutePrefix(undefined, '/pl/network/'), '');
});

test('routes are classified like the server: catalogue, learner, members-only, the rest', () => {
    assert.deepEqual(classifyPrefixedRoute('/network/courses', APP_ROOT), { kind: 'catalogue' });
    assert.deepEqual(classifyPrefixedRoute('/network/courses/', APP_ROOT), { kind: 'catalogue' });
    for (const path of [
        COURSE,
        '/network/courses/test-course',
        '/network/courses/test-course/about/',
        '/network/courses/test-course/content/',
        '/network/courses/test-course/content/session-one/',
        '/network/courses/test-course/resources/',
        '/network/courses/test-course/contributors/',
        '/network/courses/test-course/discussion/',
        '/network/courses/test-course/notifications/',
        '/network/courses/test-course/progress/?x=1#y',
    ]) {
        assert.deepEqual(
            classifyPrefixedRoute(path, APP_ROOT),
            { kind: 'learner', course: 'test-course' },
            path,
        );
    }
    for (const [path, segment] of [
        ['/network/courses/test-course/edit/', 'edit'],
        ['/network/courses/test-course/manage/content/', 'manage'],
        ['/network/courses/test-course/work/', 'work'],
        ['/network/courses/Test-Course/work/12/attempt/3', 'work'],
        ['/network/courses/test-course/students/', 'students'],
    ]) {
        assert.deepEqual(
            classifyPrefixedRoute(path, APP_ROOT),
            { kind: 'members', course: 'test-course', segment },
            path,
        );
    }
    for (const path of [
        '/network/courses/create',
        '/network/courses/test-course/unknown/',
        '/network/courses/test-course/content/a/b/',
        '/network/courses//content/',
        '/network/activity',
        '/networkish/courses/x/',
        '/library/',
    ]) {
        assert.deepEqual(classifyPrefixedRoute(path, APP_ROOT), { kind: 'other' }, path);
    }
});

test("a course text's own page is a learner page, exactly as the server's path kind accepts it", () => {
    // tests/course_equivalents_test.php requests these same paths under /pl and /de.
    const accepted = [
        '/network/courses/test-course/content/session-one/text/7/',
        '/network/courses/test-course/content/session-one/text/7',
        '/network/courses/test-course/content/session-one/text/1234567890123456789/',
        '/network/courses/%e6%97%a5%e6%9c%ac/content/%e5%85%a5%e9%96%80/text/7/',
    ];
    for (const path of accepted)
        assert.equal(classifyPrefixedRoute(path, APP_ROOT).kind, 'learner', path);
    for (const path of [
        '/network/courses/test-course/content/session-one/text/0/',
        '/network/courses/test-course/content/session-one/text/07/',
        '/network/courses/test-course/content/session-one/text/abc/',
        '/network/courses/test-course/content/session-one/text/12345678901234567890/',
        '/network/courses/test-course/content/session-one/text/7/extra/',
        '/network/courses/test-course/content/session-one/text/',
        '/network/courses/test-course/content/session-one/texts/7/',
        '/network/courses/test-course/content//text/7/',
        '/network/courses/test-course/about/session-one/text/7/',
    ])
        assert.deepEqual(classifyPrefixedRoute(path, APP_ROOT), { kind: 'other' }, path);

    // The document href the reading side writes, and the move from a session to its text.
    assert.equal(
        prefixedRouteHref({
            path: '/network/courses/test-course/content/session-one/text/7/',
            language: 'pl',
            appRoot: APP_ROOT,
            courseLanguages: known({ 'test-course': ['pl'] }),
            prefixedCatalogue: true,
        }),
        '/pl/network/courses/test-course/content/session-one/text/7/',
    );
    assert.ok(
        staysInPrefixedApp(
            '/network/courses/test-course/content/session-one/',
            '/network/courses/test-course/content/session-one/text/7/',
            APP_ROOT,
        ),
    );
    assert.deepEqual(
        navigate(
            '/network/courses/test-course/content/session-one/',
            '/network/courses/test-course/content/session-one/text/7/',
        ),
        { kind: 'stay' },
    );
});

test('one course key whatever the slug escaping', () => {
    assert.equal(courseRouteKey('%E6%97%A5%E6%9C%AC'), courseRouteKey('%e6%97%a5%e6%9c%ac'));
    assert.equal(courseRouteKey('Test-Course'), 'test-course');
    assert.equal(courseRouteKey(41), '41');
    assert.equal(courseRouteKey('100%'), '100%');
});

test('same-course learner navigation stays in the app under the prefix', () => {
    assert.deepEqual(navigate(COURSE, '/network/courses/test-course/content/session-one/'), {
        kind: 'stay',
    });
    assert.deepEqual(
        navigate(
            '/network/courses/test-course/content/session-one/',
            '/network/courses/test-course/discussion/',
        ),
        { kind: 'stay' },
    );
    assert.deepEqual(
        navigate('/network/courses/%E6%97%A5/content/', '/network/courses/%e6%97%a5/about/'),
        { kind: 'stay' },
    );
});

test('the initial route, hash-only and query-only changes do nothing', () => {
    assert.deepEqual(navigate(COURSE, COURSE), { kind: 'stay' });
    assert.deepEqual(navigate(COURSE, COURSE, { hash: '#overview' }), { kind: 'stay' });
    assert.deepEqual(navigate(COURSE, COURSE, { search: '?view=working_draft' }), {
        kind: 'stay',
    });
});

test('the catalogue loads the prefixed catalogue when this prefix has one', () => {
    assert.deepEqual(navigate(COURSE, '/network/courses'), {
        kind: 'document',
        href: '/pl/network/courses/',
    });
    assert.deepEqual(navigate(COURSE, '/network/courses/', { search: '?lang=de&type=webinar' }), {
        kind: 'document',
        href: '/pl/network/courses/?type=webinar',
    });
});

test('while only canary courses are public in a language, the catalogue link is bare', () => {
    assert.deepEqual(navigate(COURSE, '/network/courses', { prefixedCatalogue: false }), {
        kind: 'document',
        href: '/network/courses/',
    });
    assert.deepEqual(
        navigate(COURSE, '/network/courses/', {
            prefixedCatalogue: false,
            search: '?lang=pl&type=webinar',
        }),
        { kind: 'document', href: '/network/courses/?type=webinar' },
    );
});

test('another course keeps the prefix only when it has that equivalent', () => {
    const languages = { 'test-course': ['pl'], other: ['pl', 'de'], german: ['de'] };
    assert.deepEqual(navigate(COURSE, '/network/courses/other/', { languages }), {
        kind: 'document',
        href: '/pl/network/courses/other/',
    });
    assert.deepEqual(
        navigate(COURSE, '/network/courses/other/content/s/', {
            languages,
            search: '?lang=pl',
            hash: '#player',
        }),
        { kind: 'document', href: '/pl/network/courses/other/content/s/#player' },
    );
    assert.deepEqual(navigate(COURSE, '/network/courses/german/', { languages }), {
        kind: 'document',
        href: '/network/courses/german/',
    });
    assert.deepEqual(navigate(COURSE, '/network/courses/unknown-course/', { languages }), {
        kind: 'document',
        href: '/network/courses/unknown-course/',
    });
    // From the catalogue every course is another course.
    assert.deepEqual(navigate('/network/courses/', COURSE), {
        kind: 'document',
        href: '/pl/network/courses/test-course/',
    });
});

test("the same course's work and students pages open bare with the language as ?lang", () => {
    assert.deepEqual(navigate(COURSE, '/network/courses/test-course/work/7/'), {
        kind: 'document',
        href: '/network/courses/test-course/work/7/?lang=pl',
    });
    assert.deepEqual(
        navigate(
            '/network/courses/test-course/content/s/',
            '/network/courses/test-course/students/',
            {
                search: '?lang=de&tab=a',
                hash: '#top',
            },
        ),
        { kind: 'document', href: '/network/courses/test-course/students/?tab=a&lang=pl#top' },
    );
});

test('other members-only and non-LMS paths open the bare document without lang', () => {
    for (const path of [
        '/network/courses/test-course/manage/content/',
        '/network/courses/test-course/edit/',
        '/network/courses/other/work/7/',
        '/network/courses/create',
        '/network/activity',
        '/network/members/someone',
    ]) {
        assert.deepEqual(
            navigate(COURSE, path, { search: '?lang=pl&tab=a', hash: '#top' }),
            { kind: 'document', href: `${path}?tab=a#top` },
            path,
        );
    }
});

test('document hrefs keep the prefix only where the server serves it', () => {
    const href = (
        path: string,
        languages: Record<string, readonly string[]> = {},
        { prefixedCatalogue = true, currentCourse = '' } = {},
    ) =>
        prefixedRouteHref({
            path,
            language: 'pl',
            appRoot: APP_ROOT,
            courseLanguages: known(languages),
            prefixedCatalogue,
            currentCourse,
        });
    assert.equal(href('/network/courses/'), '/pl/network/courses/');
    assert.equal(href('/network/courses/', {}, { prefixedCatalogue: false }), '/network/courses/');
    assert.equal(
        href('/network/courses/x/work/', {}, { currentCourse: 'x' }),
        '/network/courses/x/work/?lang=pl',
    );
    assert.equal(
        href('/network/courses/x/students/?tab=a#top', {}, { currentCourse: 'x' }),
        '/network/courses/x/students/?tab=a&lang=pl#top',
    );
    assert.equal(
        href('/network/courses/x/work/', {}, { currentCourse: 'y' }),
        '/network/courses/x/work/',
    );
    assert.equal(
        href('/network/courses/x/edit/', {}, { currentCourse: 'x' }),
        '/network/courses/x/edit/',
    );
    assert.equal(
        href('/network/courses/x/content/s/', { x: ['pl'] }),
        '/pl/network/courses/x/content/s/',
    );
    assert.equal(
        href('/network/courses/x/content/s/', { x: ['de'] }),
        '/network/courses/x/content/s/',
    );
    assert.equal(href('/network/courses/x/manage/', { x: ['pl'] }), '/network/courses/x/manage/');
    assert.equal(href('/network/groups/a'), '/network/groups/a');
    assert.equal(
        href('https://elsewhere.test/network/courses/'),
        'https://elsewhere.test/network/courses/',
    );
    assert.equal(href('//elsewhere.test/network/courses/'), '//elsewhere.test/network/courses/');
    assert.equal(
        prefixedRouteHref({
            path: '/network/courses/',
            language: '',
            appRoot: APP_ROOT,
            courseLanguages: known({}),
            prefixedCatalogue: true,
        }),
        '/network/courses/',
    );
});

test("only moves between one course's learner pages route in the app", () => {
    assert.equal(
        staysInPrefixedApp(COURSE, '/network/courses/test-course/content/s/', APP_ROOT),
        true,
    );
    assert.equal(staysInPrefixedApp('/network/courses/test-course/about/', COURSE, APP_ROOT), true);
    assert.equal(staysInPrefixedApp(COURSE, '/network/courses/other/', APP_ROOT), false);
    assert.equal(staysInPrefixedApp(COURSE, '/network/courses/', APP_ROOT), false);
    assert.equal(staysInPrefixedApp(COURSE, '/network/courses/test-course/work/', APP_ROOT), false);
    assert.equal(staysInPrefixedApp(COURSE, '/network/members/x', APP_ROOT), false);
    assert.equal(staysInPrefixedApp('/network/courses/', COURSE, APP_ROOT), false);
});

test('the prefix comes off a path once, and never off a bare page', () => {
    assert.equal(stripRoutePrefix('/pl/network/courses/x/', 'pl'), '/network/courses/x/');
    assert.equal(stripRoutePrefix('/pl', 'pl'), '/');
    assert.equal(stripRoutePrefix('/network/courses/x/', 'pl'), '/network/courses/x/');
    assert.equal(stripRoutePrefix('/plx/network/', 'pl'), '/plx/network/');
    assert.equal(stripRoutePrefix('/pl/network/', ''), '/pl/network/');
});

test('the registry learns equivalents from course reads and list items', () => {
    clearCourseEquivalents();
    assert.equal(courseEquivalentLanguages('test-course'), undefined);
    recordCourseEquivalents({
        id: 41,
        slug: 'test-course',
        equivalents: {
            pl: 'https://iarf.test/pl/network/courses/test-course/',
            'de-DE': 'https://iarf.test/de/network/courses/test-course/',
        },
    });
    assert.deepEqual(courseEquivalentLanguages('test-course'), ['pl', 'de']);
    assert.deepEqual(courseEquivalentLanguages('41'), ['pl', 'de']);
    assert.deepEqual(courseEquivalentLanguages('Test-Course'), ['pl', 'de']);

    // `{}` (and PHP's empty `[]`) means no equivalent; a missing field means unknown.
    recordCourseEquivalents({ id: 42, slug: '%e6%97%a5', equivalents: {} });
    assert.deepEqual(courseEquivalentLanguages('%E6%97%A5'), []);
    recordCourseEquivalents({ id: 44, slug: 'array-course', equivalents: [] });
    assert.deepEqual(courseEquivalentLanguages('array-course'), []);
    recordCourseEquivalents({ id: 43, slug: 'no-field' });
    assert.equal(courseEquivalentLanguages('no-field'), undefined);
    recordCourseEquivalents(null);
    clearCourseEquivalents();
    assert.equal(courseEquivalentLanguages('test-course'), undefined);
});

test('a course served under the prefix keeps it, whatever a later read says', () => {
    clearCourseEquivalents();
    rememberServedCourse('as-written', 'pl');
    assert.deepEqual(courseEquivalentLanguages('as-written'), ['pl']);
    // Not translated: the read names no equivalent, and the page stays where it is.
    recordCourseEquivalents({ id: 45, slug: 'as-written', equivalents: {} });
    assert.deepEqual(courseEquivalentLanguages('as-written'), ['pl']);
    recordCourseEquivalents({
        id: 45,
        slug: 'as-written',
        equivalents: { de: 'https://iarf.test/de/network/courses/as-written/' },
    });
    assert.deepEqual(courseEquivalentLanguages('as-written'), ['pl', 'de']);
    clearCourseEquivalents();
    assert.equal(courseEquivalentLanguages('as-written'), undefined);
});

test('lang leaves the query string and nothing else does', () => {
    assert.equal(searchWithoutLanguage('?lang=pl'), '');
    assert.equal(searchWithoutLanguage('?a=1&lang=pl&b=2'), '?a=1&b=2');
    assert.equal(searchWithoutLanguage(''), '');
});

test('on a prefixed page, app hrefs and navigation links follow the same rule', async () => {
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: {
            IARF_Settings: {
                app_root: '/network',
                content_language: 'pl',
                public_content_languages: ['de', 'pl'],
                prefixed_catalogue: true,
            },
            location: {
                origin: 'https://iarf.test',
                href: 'https://iarf.test/pl/network/courses/test-course/content/s/',
                pathname: '/pl/network/courses/test-course/content/s/',
            },
            IARF_NETWORK_SHELL_MODE: false,
        },
    });
    clearCourseEquivalents();
    const { ROUTE_PREFIX, PREFIXED_CATALOGUE, courseListHref, withRoutePrefix } =
        await import('../src/shared/navigation/routePrefix.ts');
    const { toDocumentHref, shouldUseDocumentNavigation } =
        await import('../src/shared/navigation/networkNavPolicy.ts');
    assert.equal(ROUTE_PREFIX, 'pl');
    assert.equal(PREFIXED_CATALOGUE, true);

    // The page's own course was accepted under the prefix.
    assert.deepEqual(courseEquivalentLanguages('test-course'), ['pl']);
    assert.equal(
        withRoutePrefix('/network/courses/test-course/about/'),
        '/pl/network/courses/test-course/about/',
    );
    assert.equal(
        withRoutePrefix('/network/courses/test-course/students/'),
        '/network/courses/test-course/students/?lang=pl',
    );
    assert.equal(
        withRoutePrefix('/network/courses/test-course/manage/'),
        '/network/courses/test-course/manage/',
    );
    assert.equal(withRoutePrefix('/network/courses/'), '/pl/network/courses/');
    assert.equal(withRoutePrefix('/network/courses/other/'), '/network/courses/other/');
    // From the catalogue a course opens in the reader's language, translated or not.
    assert.equal(courseListHref('/network/courses/other/', {}), '/pl/network/courses/other/');
    assert.equal(
        withRoutePrefix('/network/courses/other/', {
            slug: 'other',
            equivalents: { pl: 'https://iarf.test/pl/network/courses/other/' },
        }),
        '/pl/network/courses/other/',
    );
    assert.equal(withRoutePrefix('/network/activity'), '/network/activity');

    assert.equal(
        toDocumentHref('/network/courses/test-course/content/'),
        '/pl/network/courses/test-course/content/',
    );
    assert.equal(toDocumentHref('/network/groups/a'), '/network/groups/a');
    assert.equal(toDocumentHref('/network/members/a/tasks'), '/network/members/a/tasks/');

    // Loading routePrefix.ts on a prefixed page installed its rules: only this
    // course's learner pages route in the app, from the router's path or the
    // address alike.
    const current = '/network/courses/test-course/content/s/';
    for (const from of [current, `/pl${current}`]) {
        assert.equal(
            shouldUseDocumentNavigation('/network/courses/test-course/', from, false),
            false,
        );
        assert.equal(shouldUseDocumentNavigation('/network/courses', from, false), true);
        assert.equal(shouldUseDocumentNavigation('/network/courses/other/', from, false), true);
        assert.equal(
            shouldUseDocumentNavigation('/network/courses/test-course/work/', from, false),
            true,
        );
        assert.equal(shouldUseDocumentNavigation('/network/groups/a', from, false), true);
    }
    // Without the prefix rules (a bare page or the shell) only the app root decides.
    assert.equal(shouldUseDocumentNavigation('/network/groups/a', current, false, null), false);
});
