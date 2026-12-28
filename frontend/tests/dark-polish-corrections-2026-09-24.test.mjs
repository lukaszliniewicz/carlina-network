import { readAppearanceSource } from './helpers/appearance-source.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/* Screenshot-driven dark corrections, 24 Sep 2026 (Network integration).
 * Covers actual selectors/classes for the six owned surfaces. Source-only;
 * no browser proof is claimed. */
const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const readSrc = (file) => readAppearanceSource(path.join(frontendRoot, file));
const polishCss = () => readSrc('src/shared/appearance/network-polish.scss');
const searchCss = () => readSrc('src/search/search-dialog.css');

test('forum desktop panel is transparent with no border and no shadow', () => {
    const css = polishCss();
    const media = css.slice(css.indexOf('@media (min-width: 1024px)'));
    assert.match(media, /\.forum-sidebar/, 'desktop guard must target the sidebar hook');
    assert.match(media, /background: transparent/, 'desktop stays transparent');
    assert.match(
        media,
        /\.forum-sidebar[\s\S]*?border: 0/,
        'desktop carries no border at all per latest review',
    );
    assert.match(
        media,
        /\.forum-sidebar[\s\S]*?border-color: transparent/,
        'no faint outline remains on the panel edge',
    );
    assert.match(
        media,
        /\.forum-sidebar[\s\S]*?box-shadow: none/,
        'desktop drops the content.scss shadow-2xl override',
    );
});

test('topic latest strip and reply context use dark surface pairs', () => {
    const topic = readSrc('src/features/activity/components/TopicList.tsx');
    assert.match(topic, /topic-latest-strip/, 'latest strip carries a stable hook');
    assert.match(topic, /topic-latest-name/, 'latest name carries a stable hook');
    /* The compact main/group feed renders through CompactActivityCard,
     * not only TopicList: both renderers must carry the strip hooks. */
    const compact = readSrc('src/features/activity/components/CompactActivityCard.tsx');
    assert.match(compact, /topic-latest-strip/, 'compact feed strip carries a stable hook');
    assert.match(compact, /topic-latest-name/, 'compact feed name carries a stable hook');
    const item = readSrc('src/features/activity/components/ActivityItem.tsx');
    assert.match(item, /activity-reply-context/, 'reply context carries a stable hook');
    const css = polishCss();
    for (const hook of ['.topic-latest-strip', '.activity-reply-context']) {
        assert.match(
            css,
            new RegExp(
                `${hook.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}[\\s\\S]*?--iarf-appearance-sunken`,
            ),
            `${hook} must rest on sunken`,
        );
    }
    assert.match(
        css,
        /\.topic-latest-name[\s\S]*?--iarf-appearance-text/,
        'latest name lifts to text',
    );
    /* Every non-name strip child (meta/excerpt wrappers shared by both
     * renderers) resolves to muted through the explicit hook-structural
     * winner, and the decorative glyph calms to muted as well. */
    assert.match(
        css,
        /\.topic-latest-strip :is\(div, span\):not\(\.topic-latest-name\)[\s\S]*?--iarf-appearance-muted/,
        'strip children rest on muted',
    );
    assert.match(
        css,
        /\.topic-latest-strip \.iarf-icon[\s\S]*?--iarf-appearance-muted/,
        'strip glyph calms to muted',
    );
    assert.match(
        css,
        /\.activity-reply-context button:hover[\s\S]*?--iarf-appearance-link-hover/,
        'reply context view action keeps a link hover',
    );
});

test('website post and library cards keep text/excerpt hierarchy', () => {
    const factory = readSrc('src/shared/components/ActivityCardFactory.tsx');
    assert.match(factory, /wp-post-activity-card/, 'post card root hook exists');
    assert.match(factory, /wp-post-activity-title/, 'post title hook exists');
    assert.match(factory, /wp-post-activity-excerpt/, 'post excerpt hook exists');
    const card = readSrc('src/shared/components/RecommendationCard.tsx');
    assert.match(card, /library-recommendation-card/, 'library card root hook exists');
    assert.match(card, /library-recommendation-title/, 'library title hook exists');
    assert.match(card, /library-recommendation-excerpt/, 'library excerpt hook exists');
    assert.match(card, /library-recommendation-cta/, 'library CTA hook exists');
    const css = polishCss();
    assert.match(
        css,
        /\.wp-post-activity-title[\s\S]*?--iarf-appearance-text/,
        'post title is text',
    );
    assert.match(
        css,
        /\.wp-post-activity-excerpt[\s\S]*?--iarf-appearance-muted/,
        'post excerpt is muted',
    );
    assert.match(
        css,
        /\.library-recommendation-cta:hover[\s\S]*?--iarf-appearance-on-action/,
        'library CTA hover pairs action fill with on-action text',
    );
});

test('meeting date/Zoom links restore authored white; hue untouched', () => {
    const factory = readSrc('src/shared/components/ActivityCardFactory.tsx');
    assert.match(factory, /meeting-activity-card/, 'meeting root hook exists');
    assert.match(factory, /meeting-activity-title/, 'meeting title hook exists');
    assert.match(factory, /meeting-activity-description/, 'meeting description hook exists');
    assert.match(factory, /meeting-activity-date-panel/, 'date panel hook exists');
    assert.match(factory, /meeting-activity-date-link/, 'date link hook exists');
    assert.match(factory, /meeting-activity-zoom-link/, 'zoom link hook exists');
    const css = polishCss();
    assert.match(
        css,
        /\.meeting-activity-description[\s\S]*?--iarf-appearance-info-surface/,
        'description uses the info wash',
    );
    /* Authored white never wins the cascade against the generic link
     * colour, so the foreground is restored explicitly (white on the
     * default #246FBD measures 5.14:1; on-action would be 3.09:1). */
    for (const state of ['', ':hover', ':focus-visible']) {
        for (const hook of ['.meeting-activity-date-link', '.meeting-activity-zoom-link']) {
            const pattern = `${hook.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}${state}[\\s\\S]*?#ffffff`;
            assert.match(
                css,
                new RegExp(pattern, 'i'),
                `${hook}${state || ' resting'} resolves white`,
            );
        }
    }
    /* The per-meeting-type hue is functional identity (also encoded in
     * the collection dot and detail-modal type label): no background,
     * shadow or filter override may touch the panel. */
    const panelBlocks = [...css.matchAll(/\.meeting-activity-date-panel[^{]*\{([^}]*)\}/g)].map(
        (m) => m[1],
    );
    assert.ok(panelBlocks.length === 0, 'date panel keeps its inline hue, no override block');
});

test('event cards trace to GroupEvents EventCard with hook pairs', () => {
    /* EventCard lives in groups/components and renders only the GroupEvents
     * card view; ActivityCardFactory never imports it (post, library,
     * meeting, poll and task cards are the factory outputs). */
    const card = readSrc('src/features/groups/components/EventCard.tsx');
    for (const hook of [
        'event-card',
        'event-card-title',
        'event-card-meta',
        'event-card-accent',
        'event-card-date-badge',
        'event-card-date-day',
        'event-card-copy-button',
        'event-card-featured',
        'event-card-media-fallback',
        'event-card-footnote',
    ]) {
        assert.match(card, new RegExp(hook), `EventCard carries the ${hook} hook`);
    }
    const events = readSrc('src/features/groups/pages/GroupEvents.tsx');
    assert.match(
        events,
        /import EventCard from '\.\.\/components\/EventCard'/,
        'GroupEvents renders EventCard',
    );
    const factory = readSrc('src/shared/components/ActivityCardFactory.tsx');
    assert.doesNotMatch(factory, /EventCard/, 'factory never imports EventCard');
    const css = polishCss();
    assert.match(css, /\.event-card-title[\s\S]*?--iarf-appearance-text/, 'event title is text');
    assert.match(css, /\.event-card-meta[\s\S]*?--iarf-appearance-muted/, 'event meta is muted');
    assert.match(
        css,
        /\.event-card-accent[\s\S]*?--iarf-appearance-link/,
        'event accents lift to link',
    );
    assert.match(
        css,
        /\.event-card-date-badge[\s\S]*?--iarf-appearance-surface/,
        'date badge rests on surface',
    );
    assert.match(
        css,
        /\.event-card-featured[\s\S]*?--iarf-appearance-warning/,
        'featured pill uses the warning pair',
    );
    assert.match(
        css,
        /\.event-card-copy-button:hover[\s\S]*?--iarf-appearance-selection/,
        'copy button hover keeps a visible pair',
    );
});
test('people directory footer and avatar chrome stop flashing bright', () => {
    const members = readSrc('src/features/directory/directory/DirectoryMemberCards.tsx');
    assert.match(members, /member-directory-card/, 'directory card hook exists');
    assert.match(members, /member-directory-footer/, 'directory footer hook exists');
    const avatar = readSrc('src/shared/components/Avatar.tsx');
    assert.match(avatar, /avatar-status-dot/, 'status dot carries a stable hook');
    const css = polishCss();
    assert.match(
        css,
        /\.member-directory-footer[\s\S]*?--iarf-appearance-sunken/,
        'footer rests on sunken',
    );
    assert.match(
        css,
        /\.member-directory-footer a:hover[\s\S]*?--iarf-appearance-link/,
        'footer links keep a link hover',
    );
    assert.match(
        css,
        /\.avatar-status-dot[\s\S]*?--tw-ring-color/,
        'status ring re-homes from white',
    );
});

test('discovery search headings, footer, close and icon washes are dark', () => {
    const css = searchCss();
    for (const token of [
        '.iarf-network-search__sources-title',
        '.iarf-network-search__source-label',
        '.iarf-network-search__source-description',
        '.iarf-network-search__footer',
        '.iarf-network-search__close:hover',
        '.iarf-network-search__source-visual.is-groups',
        '.iarf-network-search__source-visual.is-discussion',
        '.iarf-network-search__source-visual.is-member',
        '.iarf-network-search__source-visual.is-message',
        '.iarf-network-search__source-visual.is-document',
        '.iarf-network-search__media',
        '.iarf-network-search__welcome h3',
        ".iarf-network-search__source-tile[aria-checked='true']",
        '.iarf-network-search__source-check',
    ]) {
        assert.ok(css.includes(token), `search dark must cover ${token}`);
    }
    const darkTail = css.slice(css.indexOf('Discovery pass (24 Sep 2026)'));
    assert.match(darkTail, /--iarf-appearance-text/, 'headings use the text tone');
    assert.match(darkTail, /--iarf-appearance-sunken/, 'footer/media use sunken');
    assert.match(darkTail, /--iarf-appearance-success-surface/, 'icon washes stay semantic');
});

test('notification cards share a calm border with no ring or shadow', () => {
    const chrome = readSrc('src/styles/network-shell-chrome.css');
    const rule = (selector) => {
        const at = chrome.indexOf(`.iarf-network ${selector} {`);
        assert.ok(at >= 0, selector);
        return chrome.slice(at, chrome.indexOf('}', at));
    };
    const card = rule('.sidebar-preview-card');
    assert.match(card, /background: var\(--iarf-appearance-surface/);
    assert.match(card, /border: 1px solid var\(--iarf-appearance-border/);
    assert.match(card, /box-shadow: none/);
    // Genuine keyboard focus keeps the outline of the sidebar.
    assert.doesNotMatch(card, /outline/);
    // Unread shows in the icon, the weight and the dot, never in a bright outline.
    assert.doesNotMatch(chrome, /\.sidebar-preview-card\.is-unread \{/);
    assert.match(rule('.sidebar-preview-card.is-unread .sidebar-preview-card-title'), /700/);
    assert.match(rule('.sidebar-preview-unread-dot'), /--iarf-appearance-link/);
});

test('the panels beside the menu take every colour from the theme', () => {
    const chrome = readSrc('src/styles/network-shell-chrome.css');
    const block = chrome.slice(
        chrome.indexOf('/* What the panels beside the menu are made of. */'),
        chrome.indexOf('.iarf-network .btn-icon {'),
    );
    const plain = block
        .split('\n')
        .filter((line) => /(?:background|color|border(?:-color)?):/.test(line))
        .filter((line) => !/var\(--iarf-appearance-|: 0;|transparent/.test(line));
    assert.deepEqual(plain, []);
});

test('quick messages widget header rests on surface, not the action fill', () => {
    const widget = readSrc('src/features/messaging/components/QuickMessagesWidget.tsx');
    assert.match(widget, /quick-message-widget-header/, 'header carries a stable hook');
    assert.match(widget, /quick-message-title/, 'title carries a stable hook');
    const css = polishCss();
    assert.match(
        css,
        /\.quick-message-widget-header[\s\S]*?--iarf-appearance-surface/,
        'header rests on surface instead of bg-primary',
    );
    assert.match(
        css,
        /\.quick-message-widget-header \.quick-message-title[\s\S]*?--iarf-appearance-text/,
        'header title is legible text',
    );
    assert.match(
        css,
        /\.quick-message-widget-header[\s\S]*?--iarf-appearance-muted/,
        'header chrome re-homes to muted',
    );
    assert.match(
        css,
        /\.quick-message-widget-header[\s\S]*?--iarf-appearance-sunken/,
        'header buttons keep a sunken hover',
    );
});

test('corrections stay dark-gated and avoid a broad link reset', () => {
    const css = polishCss();
    assert.doesNotMatch(
        css,
        /(^|\n)\s*a\s*\{/,
        'no generic anchor reset (another agent owns theme underlining)',
    );
    const paintRules = [...css.matchAll(/([^{}]+)\{([^{}]*--iarf-appearance-[a-z-]+[^{}]*)\}/g)];
    assert.ok(
        paintRules.length >= 50,
        `expected broad bound corrections, got ${paintRules.length}`,
    );
    for (const [, selectors] of paintRules) {
        if (selectors.includes('.forum-sidebar') && selectors.includes('@media')) continue;
        assert.match(
            selectors,
            /data-iarf-mode='dark'/,
            `paint must be dark-gated: ${selectors.slice(0, 100)}`,
        );
    }
});
