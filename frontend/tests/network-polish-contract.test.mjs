import { readAppearanceSource } from './helpers/appearance-source.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/* Network interaction polish (dark correction pass, 24 September 2026).
 * Regression coverage for actual selectors and interactive states, not
 * only token presence. LMS/Calendar selectors must never appear here;
 * that surface belongs to the companion agent.
 *
 * Single-path design: one bound dark declaration list, no no-JS mirror
 * (every target is a client-rendered interactive surface with no no-JS
 * markup; content.scss already covers generic no-JS utilities). */
const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const readSrc = (file) => readAppearanceSource(path.join(frontendRoot, file));

const polishCss = () => readSrc('src/shared/appearance/network-polish.scss');
const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const parseRules = (css) =>
    [...stripComments(css).matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((m) => ({
        selectors: m[1].trim(),
        declarations: m[2].trim(),
    }));

test('polish layer is imported through the owned appearance entry after content', () => {
    const entry = readSrc('src/shared/appearance/appearance.css');
    assert.match(entry, /network-polish\.scss/, 'appearance.css must import the polish layer');
    assert.ok(
        fs.existsSync(path.join(frontendRoot, 'src/shared/appearance/network-polish.scss')),
        'network-polish.scss must exist',
    );
    assert.ok(
        entry.indexOf('content.scss') < entry.indexOf('network-polish.scss'),
        'polish must load after content so ties resolve toward the correction',
    );
});

test('Network and LMS corrections are both included exactly once', () => {
    const css = readSrc('src/shared/appearance/appearance.css');
    assert.equal((css.match(/@import ['"]\.\/network-polish\.scss['"];/g) || []).length, 1);
    assert.equal((css.match(/@import ['"]\.\/lms-calendar-polish\.scss['"];/g) || []).length, 1);
});

test('polish never touches LMS or calendar surfaces', () => {
    const css = stripComments(polishCss()).toLowerCase();
    for (const banned of [
        'lms',
        'coursewizard',
        'translationworkspace',
        'subtitleworkspace',
        'mediatrackmatrix',
        'resourcedocumentoptions',
        'calendar',
        'iarf-fc',
        'iarf-cal',
        'personalcalendar',
        'fullcalendar',
        '--fc-',
    ]) {
        assert.doesNotMatch(
            css,
            new RegExp(banned.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')),
            `polish must not target ${banned}`,
        );
    }
});

test('polish never uses global inversion, document takeover or a .dark class', () => {
    const css = stripComments(polishCss());
    assert.doesNotMatch(css, /filter\s*:\s*invert\(/, 'must not invert');
    assert.doesNotMatch(css, /(^|\s)\.dark[\s,{]/, 'must not use a .dark class');
    assert.doesNotMatch(css, /(^|\n)\s*(html|body)\s*\{/, 'must not restyle html/body');
    assert.doesNotMatch(
        css,
        /\[data-iarf-appearance=(['"]?)legacy-light\1/,
        'polish adds no legacy islands',
    );
});

test('polish only styles owned v1 boundaries and never redefines tokens', () => {
    const css = polishCss();
    const scoped = css.match(/\[data-iarf-appearance=(['"]?)v1\1/g) || [];
    assert.ok(scoped.length > 40, 'expected broad v1 scoping');
    const rules = parseRules(css).filter((r) =>
        /background|color|border|outline/.test(r.declarations),
    );
    for (const rule of rules) {
        assert.match(
            rule.selectors,
            /data-iarf-appearance/,
            `every paint rule must carry the owned scope, got: ${rule.selectors.slice(0, 120)}`,
        );
    }
    const definitions = [...stripComments(css).matchAll(/(--iarf-appearance-[a-z-]+)\s*:/g)].map(
        (m) => m[1],
    );
    assert.deepEqual(definitions, [], `must not redefine tokens: ${definitions.join(', ')}`);
    assert.doesNotMatch(stripComments(css), /@import/, 'polish layer must not re-import');
});

test('single semantic path: no duplicated no-JS palette mirror', () => {
    const css = polishCss();
    assert.doesNotMatch(
        css,
        /prefers-color-scheme:\s*dark/,
        'polish keeps one bound path; generic no-JS utilities stay in content.scss',
    );
    assert.doesNotMatch(css, /No-JS fallback/, 'no fallback mirror section may exist');
    const rules = parseRules(css).filter((r) =>
        /background|color|border|outline/.test(r.declarations),
    );
    assert.ok(rules.length >= 40, `expected a broad bound list, got ${rules.length}`);
    for (const rule of rules) {
        assert.match(
            rule.selectors,
            /data-iarf-mode='dark'/,
            `every paint rule must be bound-dark gated, got: ${rule.selectors.slice(0, 120)}`,
        );
    }
});

test('polish targets hooks, never bare Tailwind utilities', () => {
    const css = stripComments(polishCss());
    for (const banned of [
        'bg-rose-50',
        'bg-blue-50\\\\/',
        'bg-white\\\\/',
        'bg-primary\\\\/',
        'text-rose-700',
        'border-rose-100',
        'hover\\\\:bg-rose-100',
        'hover\\\\:bg-blue-100',
        'hover\\\\:bg-blue-50',
        'hover\\\\:bg-white',
        'hover\\\\:border-primary',
        'border-primary',
    ]) {
        assert.doesNotMatch(
            css,
            new RegExp(banned),
            `polish must use component hooks instead of the ${banned} utility`,
        );
    }
});

test('post action buttons carry a legible base plus dark hover/focus', () => {
    const css = polishCss();
    assert.match(
        css,
        /\.activity-action-button[\s\S]*?--iarf-appearance-muted/,
        'dim ghost text lifts to muted',
    );
    assert.match(
        css,
        /\.activity-action-button:hover[\s\S]*?--iarf-appearance-elevated/,
        'post action hover lifts instead of flashing white',
    );
    assert.match(
        css,
        /\.activity-action-button:focus-visible/,
        'keyboard focus shares the hover treatment',
    );
    assert.match(
        css,
        /\.activity-action-bar[\s\S]*?--iarf-appearance-sunken/,
        'action bar wash follows the palette',
    );
});

test('shared controls own their palette and are absent from the correction layer', () => {
    const css = readSrc('src/shared/components/ui/controls.scss');
    assert.doesNotMatch(polishCss(), /\.iarf-ui-(?:button|field)/);
    assert.match(css, /--network-control-selection: var\(--iarf-appearance-selection\)/);
    assert.match(css, /--network-control-on-action: var\(--iarf-appearance-on-action\)/);
    assert.match(css, /--network-control-field-border: var\(--network-field-border\)/);
    assert.match(css, /\.iarf-ui-button:focus-visible[\s\S]*?outline: 2px solid/);
});

test('forums sidebars keep transparent canvas with faint row washes only', () => {
    const css = polishCss();
    assert.match(css, /\.forum-sidebar/, 'sidebar container hook must be styled');
    assert.match(
        css,
        /@media \(min-width: 1024px\)[\s\S]*?\.forum-sidebar[\s\S]*?background: transparent/,
        'desktop sidebar stays transparent page canvas',
    );
    assert.match(css, /\.forum-theme-item\.is-active/, 'active theme row hook must be styled');
    assert.match(
        css,
        /\.forum-theme-item\.is-active[\s\S]*?--iarf-appearance-selection/,
        'active theme uses a faint selection wash, never a panel fill',
    );
    assert.match(
        css,
        /\.forum-theme-item\.is-active \.forum-theme-label[\s\S]*?--iarf-appearance-link/,
        'active theme label stays a link tone',
    );
});

test('notification flyout, chat header, threads and launcher menu are covered', () => {
    const css = polishCss();
    for (const token of [
        '.flyout-list li a:hover',
        '.quick-message-title',
        '.quick-message-header-button:hover',
        '.quick-message-new-button',
        '.quick-message-thread.is-active',
        '.message-sidebar-header',
        '.message-sidebar-icon-button:hover',
        '.iarf-universal-action-menu',
        '.iarf-universal-action-menu-item:hover',
        '.chat-participant-profile:hover',
        '.activity-sidebar-toggle:hover',
        '.composer-segment-option:hover',
        '.composer-book-result.is-selected',
        '.composer-dropzone.is-active',
        '.composer-tag-suggestion:hover',
    ]) {
        assert.ok(css.includes(token), `polish must cover ${token}`);
    }
});

test('component hooks exist where plain utilities cannot be matched', () => {
    const forum = readSrc('src/features/activity/components/ForumSidebar.tsx');
    assert.match(forum, /forum-sidebar/, 'ForumSidebar root carries the guard hook');
    assert.match(forum, /forum-theme-item/, 'theme rows carry the polish hook');
    assert.match(forum, /is-active/, 'active theme row is flagged');
    assert.match(forum, /forum-theme-label/, 'theme label carries the polish hook');
    const thread = readSrc('src/features/messaging/components/ThreadItem.tsx');
    assert.match(thread, /quick-message-thread/, 'thread rows carry the polish hook');
    assert.match(thread, /is-active/, 'active thread is flagged');
    const collapsible = readSrc('src/features/activity/components/CollapsibleActivitySidebar.tsx');
    assert.match(collapsible, /activity-sidebar-toggle/, 'collapse/expand buttons carry the hook');
    const chat = readSrc('src/features/messaging/components/ChatConversationHeader.tsx');
    assert.match(chat, /chat-participant-profile/, 'participant profile link carries the hook');
    const composer = readSrc('src/shared/components/PostUpdateModal.tsx');
    const bookSearch = readSrc('src/shared/components/PostBookSearchPanel.tsx');
    assert.match(composer, /<PostBookSearchPanel\s+retrieval=\{bookRetrieval\}/);
    assert.match(bookSearch, /composer-book-result/);
    assert.match(bookSearch, /is-selected/);
    for (const hook of [
        'composer-segment-option',
        'composer-dropzone',
        'composer-tag-suggestion',
        'is-selected',
        'is-active',
    ]) {
        assert.match(composer, new RegExp(hook), `composer carries the ${hook} hook`);
    }
});

test('launcher mounts inside owned v1 boundaries on every route', () => {
    const shell = readSrc('src/network-shell.tsx');
    assert.match(shell, /data-iarf-appearance', 'v1'/, 'shell root declares v1');
    assert.match(
        shell,
        /QuickMessagesShellLauncherLite/,
        'shell renders the message/translate launcher on every route, including home',
    );
    const layout = readSrc('src/shared/components/Layout.tsx');
    assert.match(layout, /QuickMessagesShellLauncher/, 'Network layout renders the launcher');
});
