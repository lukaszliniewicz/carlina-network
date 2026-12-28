import { readAppearanceSource } from './helpers/appearance-source.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/* LMS dark screenshot refinements, 24 Sep 2026 (LMS tranche, dark only).
 * Covers the reported states with stable hooks + matched semantic
 * tokens: collapsed About fade, syllabus rows, ribbon dividers, filter
 * panel, switches, partner card and the partner settings heading.
 * Source-only; rendered Chromium proof lives under
 * ~/.local/state/iarf-dark-final-20260924/lms/ and is NOT claimed here. */
const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const readSrc = (file) => readAppearanceSource(path.join(frontendRoot, file));
const polishCss = () => readSrc('src/shared/appearance/lms-calendar-polish.scss');
const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const darkBlocks = () =>
    [...stripComments(polishCss()).matchAll(/([^{}]+)\{([^{}]*)\}/g)]
        .filter(([, selectors]) => selectors.includes("data-iarf-mode='dark'"))
        .map(([, selectors, body]) => ({ selectors, body }));

test('stable hooks exist at the actual components', () => {
    const description = readSrc('src/features/lms/pages/CourseView/tabs/AboutDescription.tsx');
    const syllabus = readSrc('src/features/lms/pages/CourseView/tabs/AboutSyllabus.tsx');
    assert.match(description, /course-description-fade/, 'collapsed About fade hook exists');
    assert.match(syllabus, /course-syllabus-row/, 'syllabus row hook exists');
    assert.match(syllabus, /course-syllabus-upcoming/, 'upcoming syllabus hook exists');
    assert.ok(
        description.includes('bg-gradient-to-t from-white to-transparent'),
        'light fade utilities stay intact (dark is override-only)',
    );
    assert.ok(
        syllabus.includes('border-primary/40'),
        'light upcoming row utilities stay intact (dark is override-only)',
    );

    const catalog = readSrc('src/features/lms/pages/CourseCatalog/index.tsx');
    assert.match(catalog, /course-catalog-filter-panel/, 'filter sidebar hook exists');
    assert.match(catalog, /catalog-type-toggle-track/, 'type switch track hook exists');
    assert.match(catalog, /catalog-type-toggle-label/, 'type switch label hook exists');
    assert.ok(
        catalog.includes('peer-checked:bg-primary'),
        'light switch utilities stay intact (dark is override-only)',
    );

    const ribbon = readSrc('src/features/lms/pages/CourseCatalog/UpcomingSessionsRibbon.tsx');
    for (const hook of [
        'upcoming-sessions-ribbon',
        'upcoming-sessions-bar',
        'upcoming-sessions-cell',
        'upcoming-sessions-date',
    ]) {
        assert.match(ribbon, new RegExp(hook), `ribbon carries the ${hook} hook`);
    }
    assert.ok(
        ribbon.includes('border-gray-100'),
        'light divider utilities stay intact (dark is override-only)',
    );

    const gateway = readSrc('src/features/lms/pages/CourseCatalog/PartnerLearningGateway.tsx');
    for (const hook of [
        'partner-learning-gateway',
        'partner-learning-gateway-visual',
        'partner-learning-gateway-kicker',
        'partner-learning-gateway-title',
        'partner-learning-gateway-body',
    ]) {
        assert.match(gateway, new RegExp(hook), `partner card carries the ${hook} hook`);
    }
    assert.ok(
        gateway.includes('text-slate-950'),
        'light title utility stays intact (dark is override-only)',
    );

    const settings = readSrc(
        'src/features/lms/pages/CourseCatalog/PartnerLearningSettingsPanel.tsx',
    );
    assert.match(settings, /partner-learning-enable-track/, 'settings switch hook exists');
    assert.match(
        settings,
        /partner-learning-settings-title/,
        'settings heading hook exists (text-slate-950 is outside shared exact-match text rules)',
    );
});

test('collapsed About fade dissolves into the dark surface', () => {
    const blocks = darkBlocks().filter(({ selectors }) =>
        selectors.includes('.course-description-fade'),
    );
    assert.ok(blocks.length > 0, 'fade must have a dark-gated rule');
    assert.ok(
        blocks.every(({ selectors }) => selectors.includes('.iarf-course-view-shell')),
        'fade rule stays inside the owned course-view subtree',
    );
    const body = blocks.map(({ body }) => body).join('\n');
    assert.match(body, /--iarf-appearance-surface/, 'fade blends from the surface token');
    assert.doesNotMatch(body, /#fff/i, 'fade introduces no white hex');
});

test('upcoming syllabus rows use the calm decorative border', () => {
    const blocks = darkBlocks().filter(({ selectors }) =>
        selectors.includes('.course-syllabus-upcoming'),
    );
    assert.ok(blocks.length > 0, 'upcoming rows must have a dark-gated rule');
    const body = blocks.map(({ body }) => body).join('\n');
    assert.match(body, /--iarf-appearance-border/, 'static card border is decorative');
    assert.match(body, /--tw-ring-color/, 'bright action ring is re-homed');
    assert.doesNotMatch(
        body,
        /--iarf-appearance-(control-border|action)/,
        'static cards must not use control/action paint',
    );
});

test('upcoming strip dividers re-home to the calm border', () => {
    const css = stripComments(polishCss());
    for (const hook of [
        '.upcoming-sessions-bar',
        '.upcoming-sessions-cell',
        '.upcoming-sessions-date',
    ]) {
        const at = css.indexOf(hook);
        assert.ok(at >= 0, `${hook} must be styled`);
        const before = css.slice(Math.max(0, at - 900), at);
        assert.match(before, /data-iarf-mode='dark'/, `${hook} is dark-gated`);
        assert.match(before, /\.iarf-lms-catalog/, `${hook} stays in the catalogue subtree`);
    }
    const blocks = darkBlocks().filter(
        ({ selectors }) =>
            selectors.includes('.upcoming-sessions-bar') ||
            selectors.includes('.upcoming-sessions-cell') ||
            selectors.includes('.upcoming-sessions-date'),
    );
    const body = blocks.map(({ body }) => body).join('\n');
    assert.match(body, /--iarf-appearance-border/, 'dividers use the decorative border');
    assert.doesNotMatch(
        body,
        /--iarf-appearance-(control-border|action)/,
        'dividers must not use control/action paint',
    );
});

test('filter panel outline is calm and switch labels stay readable', () => {
    const blocks = darkBlocks().filter(
        ({ selectors }) =>
            selectors.includes('.course-catalog-filter-panel') ||
            selectors.includes('.catalog-type-toggle-label'),
    );
    assert.ok(blocks.length >= 2, 'panel and label each need a dark-gated rule');
    const body = blocks.map(({ body }) => body).join('\n');
    assert.match(body, /--iarf-appearance-border/, 'panel outline is decorative');
    assert.match(body, /--iarf-appearance-text/, 'toggle labels use the text pair');
});

test('active switches use the dark selection wash with a focus ring', () => {
    const css = stripComments(polishCss());
    const marker = ':where(.peer):checked ~ .peer-checked\\:bg-primary';
    const at = css.indexOf(marker);
    assert.ok(at >= 0, 'checked-switch correction must exist');
    const block = css.slice(at, css.indexOf('}', at));
    assert.match(block, /--iarf-appearance-selection/, 'checked track is the selection wash');
    assert.doesNotMatch(
        block,
        /background-color: var\(--iarf-appearance-action\)/,
        'checked track is never the full pale action fill',
    );
    const focusAt = css.indexOf('.catalog-type-toggle-track');
    assert.ok(focusAt >= 0, 'switch track hooks must be styled');
    const focusWindow = css.slice(focusAt, focusAt + 4000);
    assert.match(
        css,
        /:where\(\.peer\):focus-visible \+ :is\(\.catalog-type-toggle-track, \.partner-learning-enable-track\)/,
        'keyboard focus keeps a track ring',
    );
    assert.match(css, /--iarf-appearance-focus/, 'focus ring uses the focus token');
    assert.ok(focusWindow.length > 0, 'track hook block is reachable');
});

test('partner card type uses matched semantic pairs on a calm card', () => {
    const blocks = darkBlocks().filter(({ selectors }) =>
        selectors.includes('.partner-learning-gateway'),
    );
    assert.ok(blocks.length >= 4, 'card, title, kicker/visual and body need rules');
    const body = blocks.map(({ body }) => body).join('\n');
    assert.match(body, /--iarf-appearance-text/, 'title/body use the text pair');
    assert.match(body, /--iarf-appearance-info/, 'kicker/icon use the info pair');
    assert.match(body, /--iarf-appearance-info-surface/, 'icon tile rests on info-surface');
    assert.match(body, /--iarf-appearance-border/, 'static card border is decorative');
    assert.doesNotMatch(
        body,
        /--iarf-appearance-(control-border|action)/,
        'partner card must not use control/action paint',
    );
    assert.doesNotMatch(body, /#0(f172a|f172a)|#075985/i, 'no raw sky hex in dark rules');
});

test('partner settings heading uses the matched text pair', () => {
    const blocks = darkBlocks().filter(({ selectors }) =>
        selectors.includes('.partner-learning-settings-title'),
    );
    assert.ok(blocks.length > 0, 'settings heading must have a dark-gated rule');
    assert.ok(
        blocks.every(({ selectors }) => selectors.includes('.iarf-lms-catalog')),
        'settings heading rule stays inside the owned catalogue subtree',
    );
    const body = blocks.map(({ body }) => body).join('\n');
    assert.match(body, /--iarf-appearance-text/, 'settings heading uses the text pair');
});

test('refinements stay dark-gated, owned and light-safe', () => {
    const css = stripComments(polishCss());
    for (const hook of [
        '.course-description-fade',
        '.course-syllabus-upcoming',
        '.upcoming-sessions-cell',
        '.course-catalog-filter-panel',
        '.catalog-type-toggle-track',
        '.partner-learning-gateway-title',
        '.partner-learning-settings-title',
    ]) {
        const at = css.indexOf(hook);
        assert.ok(at >= 0, `${hook} must be styled`);
        const before = css.slice(Math.max(0, at - 900), at);
        assert.match(before, /data-iarf-mode='dark'/, `${hook} is dark-gated`);
    }
    assert.doesNotMatch(
        stripComments(css),
        /prefers-color-scheme/,
        'React-only layer keeps no OS-dark mirror',
    );
    const social = readSrc('src/shared/appearance/network-polish.scss');
    for (const hook of [
        'course-description-fade',
        'course-syllabus-upcoming',
        'upcoming-sessions-cell',
        'course-catalog-filter-panel',
        'catalog-type-toggle-track',
        'partner-learning-gateway',
        'partner-learning-settings-title',
    ]) {
        assert.ok(!social.includes(hook), `social layer stays untouched by ${hook}`);
    }
});
