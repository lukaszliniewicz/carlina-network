import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// TR-32b: the Translations page at ${ROOT}/translations, its sidebar entry for reviewers, and
// the reader's form on a translated post. The behaviour is in the E2E harness
// (e2e/tests/translations.spec.ts); this pins the wiring the harness cannot see.

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');

const app = read('src/App.tsx');
const preloads = read('src/shared/navigation/routePreloads.tsx');
const page = read('src/features/translations/TranslationsPage.tsx');
const notice = read('src/features/activity/components/ActivityTranslationNotice.tsx');
const action = read('src/features/translations/SuggestAction.tsx');
const form = read('src/features/translations/SuggestCorrection.tsx');

test('the route serves the page, which handles signing in itself', () => {
    const start = app.indexOf('path={`${ROOT}/translations`}');
    assert.ok(start >= 0, 'a Route for ${ROOT}/translations');
    const route = app.slice(start, app.indexOf('<Route', start));
    assert.match(route, /element=\{<TranslationsPage \/>\}/);
    assert.doesNotMatch(route, /AuthenticatedRoute|CapabilityRoute/);
    assert.match(page, /'Sign in to review translations\.'/);
});

test('the page is lazy-loaded and preloaded like the other features', () => {
    assert.match(
        preloads,
        /const moduleTranslations = inPart\(\s*'translations',\s*\(\) => import\('@\/features\/translations\/TranslationsPage'\),\s*\);/,
    );
    assert.match(
        preloads,
        /export const TranslationsPage = lazyWithPreload\(moduleTranslations\);/,
    );
    assert.match(preloads, /if \(path === '\/translations'\) return preload\(TranslationsPage\);/);
});

test('a declared workbench takes the address, on this host only', () => {
    assert.match(page, /settings\?\.translations\?\.workbench_url/);
    assert.match(page, /workbench\.origin === window\.location\.origin/);
    assert.match(page, /window\.location\.replace\(url\)/);
});

test('the sidebar offers Translations to reviewers only, the workbench as a page of its own', () => {
    const menu = read('src/shared/components/sidebar/menu.ts');
    assert.match(
        menu,
        /when\(settings\.translations\?\.reviewer === true, \{[\s\S]*?_x\('Translations', 'translation review', 'iarf-network'\),\s*href: workbench \|\| `\$\{root\}\/translations`/,
    );
    // Inside the app, an address outside it loads a page.
    assert.match(
        read('src/shared/components/Sidebar.tsx'),
        /shouldUseDocumentNavigation\(to, pathname\) \? \(\s*<a /,
    );
});

test('the reader’s action sits in the notice, only while a suggestible translation shows', () => {
    assert.match(
        notice,
        /!showOriginal &&\s*suggestible &&\s*activityId > 0 &&\s*language !== '' &&\s*Number\(window\.IARF_Settings\?\.user_id\) > 0/,
    );
    assert.match(notice, /<SuggestAction\s/);
    // The feed and the course discussions carry none of it until a reader sees a translation.
    assert.match(
        notice,
        /lazy\(\(\) =>\s*loadChunkWithRecovery\(\(\) => import\('@\/features\/translations\/SuggestAction'\)\),?\s*\)/,
    );
    assert.doesNotMatch(notice, /^import SuggestAction/m);
    assert.match(
        read('src/features/activity/components/ActivityItem.tsx'),
        /activityId=\{Number\(item\.id\) \|\| 0\}/,
    );
    // The feed's projection says which posts take suggestions; no post asks the site to learn it.
    assert.match(
        read('src/features/activity/components/ActivityItem.tsx'),
        /suggestible=\{item\.content_translation\?\.suggestible === true\}/,
    );
    assert.doesNotMatch(action, /useQuery|IntersectionObserver|fetchSuggestionPassages/);
});

test('the form loads with its stylesheet on first use, outside the translations route', () => {
    assert.match(action, /lazy\(\(\) => import\('\.\/SuggestCorrection'\)\)/);
    assert.doesNotMatch(action, /review\.css|reviewWording|PassageEditor/);
    assert.match(
        form,
        /import '..\/..\/..\/..\/wp-content\/plugins\/iarf-network\/inc\/review-v1\/ui\/review\.css';/,
    );
});

test('a handed-in comparison is read as text: Edit opens the editor and a way back returns to it', () => {
    const item = read('src/features/translations/ReviewItemScreen.tsx');
    const css = read('src/features/translations/translations.css');
    // A focus or key trigger on the comparison destroyed it as soon as a keyboard user reached it (WCAG 3.2.1).
    assert.doesNotMatch(item, /onFocus=\{openCompare\}/);
    assert.doesNotMatch(item, /className="iarf-translations-compare"\s+role="button"/);
    assert.match(item, /className="iarf-translations-compare">/);
    assert.match(
        item,
        /className="iarf-review-button iarf-translations-compare__edit"[\s\S]*?onClick=\{openCompare\}/,
    );
    assert.match(item, /iarf-translations-compare__back[\s\S]*?Show the comparison/);
    assert.match(
        item,
        /!isChanged\s+&&/,
        'a way back is offered only while nothing typed would be lost',
    );
    assert.match(css, /\.iarf-translations-compare__edit/);
});
