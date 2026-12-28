import { readAppearanceSource } from './helpers/appearance-source.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repoRoot = path.resolve(frontendRoot, '..');
const readSrc = (file) => readAppearanceSource(path.join(frontendRoot, file));
const readRepo = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');

const contentCss = () => readSrc('src/shared/appearance/content.scss');

test('content layer is imported through the owned appearance entry', () => {
    const entry = readSrc('src/shared/appearance/appearance.css');
    assert.match(entry, /content\.scss/, 'appearance.css must import the content layer');
    assert.ok(
        fs.existsSync(path.join(frontendRoot, 'src/shared/appearance/content.scss')),
        'content.scss must exist',
    );
});

const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

/* Split a stylesheet into { selectors, declarations } rules (flat only). */
const parseRules = (css) =>
    [...stripComments(css).matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((m) => ({
        selectors: m[1].trim(),
        declarations: m[2].trim(),
    }));

/* Utility/component classes a dark rule actually covers. */
const coveredVariants = (selectors) =>
    new Set([...selectors.matchAll(/\.((?:hover|focus)\\:)?[a-z][\w-]*/g)].map((m) => m[0]));

test('content layer never uses global inversion or document takeover', () => {
    const css = stripComments(contentCss());
    const searchCss = stripComments(readSrc('src/search/search-dialog.css'));
    for (const [name, body] of [
        ['content.scss', css],
        ['search-dialog.css', searchCss],
    ]) {
        assert.doesNotMatch(body, /filter\s*:\s*invert\(/, `${name} must not invert`);
        assert.doesNotMatch(body, /(^|\s)\.dark[\s,{]/, `${name} must not use a .dark class`);
        assert.doesNotMatch(
            body,
            /(^|\n)\s*(html|body)\s*\{/,
            `${name} must not restyle html/body`,
        );
    }
});

test('content layer only styles owned v1 boundaries', () => {
    const css = contentCss();
    const scoped = css.match(/\[data-iarf-appearance=(['"]?)v1\1/g) || [];
    assert.ok(scoped.length > 30, 'expected broad v1 scoping');
    assert.doesNotMatch(
        css,
        /\[data-iarf-appearance=(['"]?)legacy-light\1/,
        'content layer adds no legacy islands',
    );
});

test('route canvas is a migrated v1 boundary bound to its owner', () => {
    const layout = readSrc('src/shared/components/Layout.tsx');
    assert.match(layout, /data-iarf-appearance="v1"/, 'canvas must be v1');
    assert.match(layout, /data-iarf-product="network"/, 'canvas must carry the product');
    assert.doesNotMatch(layout, /legacy-light/, 'canvas must not be a light island');
    assert.doesNotMatch(
        layout,
        /iarf-app-content relative w-full bg-white/,
        'canvas surface comes from tokens, not bg-white',
    );
    assert.match(layout, /useAppearanceDescendant\(contentRef\)/, 'canvas binds to the app owner');
});

test('sidebar flyout no longer opts out as a light island', () => {
    const sidebar = readSrc('src/shared/components/Sidebar.tsx');
    assert.doesNotMatch(sidebar, /legacy-light/, 'no sidebar light-island guard should remain');
});

test('feedback toasts/dialogs mount inside an owned v1 boundary', () => {
    const mount = readSrc('src/shared/feedback/mountFeedbackSystem.ts');
    assert.match(mount, /AppearanceProvider/, 'feedback root uses the appearance provider');
    assert.match(mount, /data-iarf-appearance.*v1/, 'feedback root declares v1');
});

test('search dialog binds its overlay to the owned boundary', () => {
    const dialog = readSrc('src/search/search-dialog.ts');
    assert.match(dialog, /bindAppearanceBoundary\(this\.root, this\.root/, 'search root is bound');
    assert.match(dialog, /data-iarf-appearance.*v1/, 'search root declares v1');
});

test('translation workspace portals through the scoped boundary', () => {
    const workspace = translationWorkspaceSource();
    assert.match(workspace, /ScopedPortal/, 'workspace uses the scoped portal');
    assert.doesNotMatch(workspace, /createPortal\s*\(/, 'workspace must not use a raw body portal');
});

test('mermaid/time/code runtimes mount inside an owned v1 boundary', () => {
    const main = readSrc('src/main.tsx');
    assert.match(main, /iarf-mermaid-runtime/, 'runtime container exists');
    assert.match(main, /data-iarf-appearance.*v1/, 'runtime container declares v1');
    assert.match(main, /<AppearanceProvider/, 'runtime subtree has a provider');
});

test('content layer covers every shipped colour family and state', () => {
    const css = contentCss();
    const required = [
        '.bg-white',
        '.bg-gray-50',
        '.text-gray-900',
        '.text-gray-500',
        '.border-gray-200',
        '.border-gray-300',
        '.bg-blue-50',
        '.text-blue-700',
        '.bg-red-50',
        '.text-red-600',
        '.bg-amber-50',
        '.text-amber-700',
        '.bg-green-50',
        '.text-green-700',
        '.bg-indigo-50',
        '.ProseMirror',
        '.iarf-fc',
        '--fc-button-bg-color',
        'color-scheme: dark',
        'forced-colors',
        'prefers-reduced-motion',
    ];
    for (const token of required) {
        assert.ok(css.includes(token), `content layer must cover ${token}`);
    }
});

test('messaging authored chrome converts shell, input and focus', () => {
    const css = contentCss();
    for (const token of [
        '.message-search-shell',
        '.message-search-input',
        '.message-search-input::placeholder',
        '.message-search-input:focus',
    ]) {
        assert.ok(css.includes(token), `content layer must cover ${token}`);
    }
});

test('white text is only re-homed on filled action backgrounds', () => {
    const css = stripComments(contentCss());
    const blocks = css.split('}');
    const whiteBlocks = blocks.filter((block) => block.includes('.text-white'));
    assert.ok(whiteBlocks.length > 0, 'an on-action guard must exist');
    for (const block of whiteBlocks) {
        const selector = block.split('{')[0];
        assert.match(
            selector,
            /\.bg-primary/,
            `text-white remap must sit on an action fill, got: ${selector.trim().slice(0, 160)}`,
        );
    }
    assert.ok(
        css.includes('--iarf-appearance-on-action'),
        'action text must use the on-action token',
    );
});

test('authored colours and media keep fidelity', () => {
    const css = contentCss();
    assert.match(css, /\[style\]/, 'authored inline colours are preserved in prose');
    assert.match(css, /:is\(img, video, iframe/, 'media is guarded against filters');
    assert.match(css, /\.iarf-mermaid-stage/, 'diagram stage keeps its editorial surface');
});

test('embedded calendar roots are migrated; guest roster stays guarded', () => {
    const display = readRepo(
        'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-display.php',
    );
    for (const root of [
        'iarf-cal-embed',
        'iarf-cal-individual-event',
        'iarf-cal-ribbon-wrapper',
        'Event not found',
    ]) {
        assert.ok(display.includes(root), `calendar display must render ${root}`);
    }
    const v1Count = (display.match(/data-iarf-appearance="v1"/g) || []).length;
    assert.ok(v1Count >= 4, `expected v1 on main/individual/ribbon/notfound roots, got ${v1Count}`);
    const bootstrap = readRepo(
        'wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php',
    );
    assert.match(bootstrap, /iarf-cal-appearance/, 'appearance companion is registered');
    const companion = readRepo(
        'wp-content/plugins/iarf-network/inc/modules/events/calendar/assets/css/iarf-cal-appearance.css',
    );
    for (const covered of [
        '.iarf-cal-modal-content',
        '.iarf-cal-error',
        '.iarf-cal-success',
        '.iarf-cal-day.is-available',
        '.iarf-cal-day.is-taken',
        '.iarf-cal-day.is-disabled',
        'color-scheme: dark',
        ':focus-visible',
    ]) {
        assert.ok(companion.includes(covered), `calendar companion must cover ${covered}`);
    }
});

test('bound dark and no-JS fallback cover the same variants', () => {
    const css = contentCss();
    const boundSection = css.slice(0, css.indexOf('@media (prefers-color-scheme: dark)'));
    const fallbackSection = css.slice(
        css.indexOf('@media (prefers-color-scheme: dark)'),
        css.indexOf('@media (forced-colors: active)'),
    );
    assert.ok(boundSection.length > 1000, 'bound dark section must exist');
    assert.ok(
        fallbackSection.includes('@media (prefers-color-scheme: dark)'),
        'fallback needs the OS query',
    );
    const boundRules = parseRules(boundSection).filter((r) =>
        r.selectors.includes("html[data-iarf-mode='dark'] :is("),
    );
    const fallbackRules = parseRules(fallbackSection);
    const boundVariants = new Set();
    for (const rule of boundRules) {
        for (const v of coveredVariants(rule.selectors)) boundVariants.add(v);
    }
    const fallbackVariants = new Set();
    for (const rule of fallbackRules) {
        for (const v of coveredVariants(rule.selectors)) fallbackVariants.add(v);
    }
    const missing = [...boundVariants].filter((v) => !fallbackVariants.has(v));
    const extra = [...fallbackVariants].filter((v) => !boundVariants.has(v));
    assert.deepEqual(missing, [], `fallback omits bound variants: ${missing.join(', ')}`);
    assert.deepEqual(extra, [], `fallback adds unbound variants: ${extra.join(', ')}`);
    assert.ok(boundRules.length >= 30, `expected a broad bound list, got ${boundRules.length}`);
    assert.equal(fallbackRules.length, boundRules.length, 'fallback must mirror every bound rule');
});

test('explicit Light always wins over the OS-dark fallback', () => {
    const css = contentCss();
    const fallbackSection = css.slice(
        css.indexOf('@media (prefers-color-scheme: dark)'),
        css.indexOf('@media (forced-colors: active)'),
    );
    const fallbackRules = parseRules(fallbackSection);
    assert.ok(fallbackRules.length > 0, 'fallback must exist to be guarded');
    for (const rule of fallbackRules) {
        assert.match(
            rule.selectors,
            /html:not\(\[data-iarf-mode\]\)/,
            `fallback must not fire under an explicit document mode: ${rule.selectors.slice(0, 120)}`,
        );
        assert.match(
            rule.selectors,
            /:not\(\[data-iarf-mode\]\)/,
            `fallback must not fire on a bound root: ${rule.selectors.slice(0, 120)}`,
        );
    }
});

test('content layer consumes tokens without redefining the shared contract', () => {
    const css = stripComments(contentCss());
    assert.doesNotMatch(css, /@import/, 'content layer must not re-import tokens');
    const definitions = [...css.matchAll(/(--iarf-appearance-[a-z-]+)\s*:/g)].map((m) => m[1]);
    assert.deepEqual(definitions, [], `must not redefine tokens: ${definitions.join(', ')}`);
});

test('search dark covers tiles, menus, pills, kbd, footer, skeletons and alerts', () => {
    const css = readSrc('src/search/search-dialog.css');
    const darkSection = css.slice(css.indexOf('--search-accent: var(--iarf-appearance-link);'));
    const required = [
        '.iarf-network-search__source-tile',
        '.iarf-network-search__mobile-source-menu',
        '.iarf-network-search__mobile-source-trigger',
        '.iarf-network-search__mobile-source-row',
        '.iarf-network-search__provider',
        '.iarf-network-search__badge',
        '.iarf-network-search__source-visual.is-calendar',
        '.iarf-network-search__source-visual.is-book',
        '.iarf-network-search__source-visual.is-course',
        '.iarf-network-search__source-check',
        '.iarf-network-search__selection-alert',
        '.iarf-network-search__empty',
        '.iarf-network-search__footer',
        '.iarf-network-search__privacy',
        'kbd',
        '.iarf-network-search__result-skeleton',
        '.iarf-network-search__source-tile-skeleton',
        '.iarf-network-search__mobile-source-row-skeleton',
        '.iarf-network-search mark',
        '.iarf-network-search__error button',
    ];
    for (const token of required) {
        assert.ok(darkSection.includes(token), `search dark must cover ${token}`);
    }
});
