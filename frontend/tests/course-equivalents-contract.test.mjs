import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (...parts) => fs.readFileSync(path.join(frontendRoot, ...parts), 'utf8');

const app = read('src', 'App.tsx');
const client = read('src', 'api', 'client.ts');
const types = read('src', 'types', 'index.ts');
const context = read('src', 'features', 'lms', 'pages', 'CourseView', 'CourseContext.tsx');
const routes = read('src', 'shared', 'navigation', 'prefixedRoutes.ts');
const routePrefix = read('src', 'shared', 'navigation', 'routePrefix.ts');
const guard = read('src', 'shared', 'navigation', 'PrefixedRouteGuard.tsx');
const main = read('src', 'main.tsx');
const navPolicy = read('src', 'shared', 'navigation', 'networkNavPolicy.ts');
const catalogue = read('src', 'features', 'lms', 'pages', 'CourseCatalog', 'index.tsx');
const grid = read('src', 'features', 'lms', 'pages', 'CourseCatalog', 'CourseGrid.tsx');
const courseView = ['src', 'features', 'lms', 'pages', 'CourseView'];
const courseHeader = read(...courseView, 'header', 'CoursePageHeader.tsx');
const inCoursePath = read(...courseView, 'useContentLanguagePath.ts');
const courseLoginUrl = read('src', 'features', 'lms', 'pages', 'CourseView', 'courseLoginUrl.ts');
const routeLink = read('src', 'features', 'lms', 'components', 'CourseRouteLink.tsx');
const preloads = read('src', 'shared', 'navigation', 'routePreloads.tsx');
const lmsApi = read('src', 'api', 'lms.ts');

test('a prefixed page routes under its prefix with a browser router basename', () => {
    assert.match(
        app,
        /import \{ PREFIXED_CATALOGUE, ROUTE_PREFIX \} from '@\/shared\/navigation\/routePrefix';/,
    );
    assert.match(
        app,
        /ROUTE_PREFIX \?\s*\(\s*<BrowserRouter basename=\{`\/\$\{ROUTE_PREFIX\}`\} useTransitions>\s*<PrefixedRouteGuard\s+language=\{ROUTE_PREFIX\}\s+appRoot=\{ROOT\}\s+prefixedCatalogue=\{PREFIXED_CATALOGUE\}\s*\/>/,
    );
    assert.match(app, /<BrowserRouter basename=\{settings\.base_path\} useTransitions>/);
    assert.doesNotMatch(
        app,
        /PrefixedIslandNavigationGuard|INITIAL_ENTRY|resolvePrefixedNavigationTarget/,
    );
    assert.match(routePrefix, /resolveRoutePrefix\(settings, window\.location\.pathname\)/);
    assert.match(routes, /if \(!launched\.includes\(language\)\) return '';/);
    assert.match(main, /const ROUTER_BASENAME = ROUTE_PREFIX\s*\?\s*`\/\$\{ROUTE_PREFIX\}`/);
});

test('the guard keeps same-course learner moves in the app and replaces everything else', () => {
    assert.match(guard, /resolvePrefixedNavigation\(\{/);
    assert.match(guard, /courseLanguages: courseEquivalentLanguages,\s*prefixedCatalogue,/);
    assert.match(
        guard,
        /window\.location\.replace\(new URL\(decision\.href, window\.location\.origin\)\.toString\(\)\)/,
    );
    assert.doesNotMatch(guard, /location\.assign/);
    assert.match(
        routes,
        /if \(staysInPrefixedApp\(previousPathname, pathname, appRoot\)\) return \{ kind: 'stay' \};/,
    );
    assert.match(
        routes,
        /return current\.kind === 'learner' && current\.course === target\.course;/,
    );
});

test('prefixed hrefs come from one rule shared by links, documents and the navigation policy', () => {
    assert.match(
        navPolicy,
        /isAppRelativePath\(href\) && prefixedNavigation\s*\?\s*prefixedNavigation\.href\(href\)/,
    );
    assert.match(navPolicy, /prefixed = prefixedNavigation,/);
    assert.match(
        navPolicy,
        /\(prefixed !== null && !prefixed\.staysInApp\(current, targetPathname\)\)/,
    );
    assert.match(routePrefix, /installPrefixedNavigation\(\{/);
    assert.match(routePrefix, /prefixedCatalogue: PREFIXED_CATALOGUE,/);
    assert.match(routePrefix, /settings\?\.prefixed_catalogue === true/);
    // The shell loads the navigation policy but never the prefix rules.
    assert.doesNotMatch(navPolicy, /from '\.\/(?:routePrefix|prefixedRoutes)/);
    // Under a prefix every course link from a list is a document link.
    assert.match(
        routeLink,
        /if \(ROUTE_PREFIX\) \{\s*return \(\s*<a href=\{courseListHref\(to, course\)\} className=\{className\}>/,
    );
    assert.match(grid, /<CourseRouteLink[\s\S]*?to=\{localizedCoursePath\}/);
    assert.match(grid, /localizedPublicReadsEnabled && resolvedCourseLanguage && !ROUTE_PREFIX/);
    // Sign-in returns to the prefixed document URL (the course page and its join address).
    assert.match(courseLoginUrl, /withRoutePrefix\(targetPath\)/);
    assert.match(
        inCoursePath,
        /ROUTE_PREFIX \? searchWithoutLanguage\(location\.search\) : location\.search/,
    );
    // A course tab outside its learner pages is followed as a document link.
    assert.match(
        courseHeader,
        /if \(shouldUseDocumentNavigation\(item\.href, location\.pathname\)\) return;\s*event\.preventDefault\(\);\s*navigate\(item\.href\);/,
    );
    // Hover preloading matches routes without the prefix.
    assert.match(preloads, /stripRoutePrefix\(pathname, ROUTE_PREFIX\)/);
});

test('a prefixed catalogue reads in its prefix language and feeds the registry', () => {
    assert.match(
        catalogue,
        /pageLanguagePreference\(window\.location\.search, ROUTE_PREFIX \|\| undefined\)/,
    );
    // Only the prefixed catalogue asks the list read for equivalents.
    assert.match(catalogue, /ROUTE_PREFIX && scope === 'all' \? \{ equivalents: 1 \} : \{\}/);
    // The Calendar view lists the same catalogue read as the Catalog section.
    assert.match(catalogue, /const listScope = scope === 'calendar' \? 'all' : scope;/);
    assert.match(catalogue, /\.\.\.catalogueEquivalents\(listScope\),/);
    assert.match(catalogue, /getCatalogue\(contentLanguage, Boolean\(ROUTE_PREFIX\)\)/);
    assert.match(lmsApi, /equivalents\?: 1;/);
    assert.match(catalogue, /courses\?\.forEach\(recordCourseEquivalents\)/);
    assert.match(catalogue, /!CONTENT_LANGUAGE_OWNED && !ROUTE_PREFIX &&/);
});

test('settings expose the launch set and content language through the existing type', () => {
    assert.match(client, /content_language\?: string \| null;/);
    assert.match(client, /public_content_languages\?: string\[\];/);
    assert.match(client, /prefixed_catalogue\?: boolean;/);
});

test('course types expose equivalents and the bare URL', () => {
    assert.match(types, /equivalents\?: Record<string, string>;/);
    assert.match(types, /bare_url\?: string;/);
});

test('the course view takes its language from the prefix and forwards a saved preference', () => {
    assert.match(
        context,
        /pageLanguagePreference\(\s*location\.search,\s*window\.IARF_Settings\?\.content_language,/,
    );
    assert.match(context, /resolveCourseEquivalentRedirect\(\{/);
    assert.match(context, /window\.location\.replace\(target\)/);
    assert.match(context, /isOverviewRoute: isCourseOverviewPath\(\s*location\.pathname,/);
});

test('a prefixed course page records its equivalents and stays where the server served it', () => {
    assert.match(context, /recordCourseEquivalents\(course\);/);
    // One forwarder is left: the saved language preference, on the course's front page.
    assert.equal(context.match(/window\.location\.replace\(/g)?.length, 1);
});
