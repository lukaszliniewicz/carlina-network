import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');
const exists = (file) => fs.existsSync(path.join(repoRoot, file));

const groupView = read('src/features/groups/pages/GroupView.tsx');
const groupTasks = read('src/features/groups/pages/GroupTasks.tsx');
const identityBarPath = 'src/features/groups/components/GroupIdentityBar.tsx';
const identityBar = exists(identityBarPath) ? read(identityBarPath) : '';
const headerCssPath = 'src/features/groups/components/group-header.css';
const headerCss = exists(headerCssPath) ? read(headerCssPath) : '';

test('Tasks route fills the app frame while other tabs keep the 1100px cap', () => {
    assert.match(
        groupView,
        /isTasksTab\s*\?\s*'iarf-group-view iarf-group-view--tasks pb-8'/,
        'the Tasks wrapper carries the full-width class and no 1100px cap',
    );
    assert.match(groupView, /'iarf-group-view max-w-\[1100px\] mx-auto pb-8'/);
    assert.doesNotMatch(
        groupView,
        /bg-white rounded-xl shadow-sm border border-border relative z-40 mb-6/,
        'the old bordered, shadowed header card is gone from the final return',
    );
});

test('exactly one h1 is rendered in each header state and search keeps its trigger contract', () => {
    // The restricted (non-member) header keeps its own h1; the member header
    // and the identity bar replace each other, so a rendered page has one h1.
    // The group name is plain text now, so the restricted header's h1 may be written as an element.
    assert.equal((groupView.match(/as="h1"|<h1[\s>]/g) || []).length, 2);
    assert.match(identityBar, /as="h1"/);
    assert.equal((identityBar.match(/as="h1"/g) || []).length, 1);
    for (const source of [groupView, identityBar]) {
        assert.match(source, /data-iarf-search-trigger/);
        assert.match(source, /data-iarf-search-scope="group"/);
        assert.match(source, /data-iarf-search-group-id=\{group\.id\}/);
        assert.match(source, /data-iarf-search-group-name=\{group\.name\}/);
        assert.match(source, /data-iarf-search-group-slug=\{group\.slug\}/);
    }
    assert.match(identityBar, /aria-label=\{__\('Search this group', 'iarf-network'\)\}/);
});

test('identity bar is one line with avatar, status name, details disclosure and a 640px search label', () => {
    assert.match(identityBar, /data-testid="group-identity-bar"/);
    assert.match(identityBar, /Group details/);
    assert.match(identityBar, /aria-expanded=\{detailsOpen\}/);
    assert.match(identityBar, /aria-controls="group-details-panel"/);
    assert.match(identityBar, /role="img"/);
    assert.match(headerCss, /\.iarf-group-identity-bar\s*\{[^}]*height:\s*48px/);
    assert.match(headerCss, /\.iarf-group-identity-bar__avatar\s*\{[^}]*width:\s*28px/);
    assert.match(
        headerCss,
        /@media \(min-width:\s*640px\)\s*\{[^}]*\.iarf-group-identity-bar__search-label,[^}]*\.iarf-group-identity-bar__details-label\s*\{[^}]*display:\s*inline/,
    );
});

test('scroll collapse uses a sentinel observer, a sticky bar below the shell header and reduced motion', () => {
    assert.match(groupView, /data-testid="group-header-sentinel"/);
    assert.match(groupView, /new IntersectionObserver\(/);
    assert.match(groupView, /rootMargin:\s*'-72px 0px 100000px 0px'/);
    assert.match(groupView, /sticky top-\[72px\] z-40/);
    assert.match(headerCss, /@media \(prefers-reduced-motion:\s*reduce\)/);
    // The spacer reserves the full header height when the bar replaces it,
    // so the content below the header does not jump.
    assert.match(groupView, /reservedHeaderHeight/);
    assert.match(groupView, /ResizeObserver/);
});

test('phones on the Tasks route pull the frame padding back so the board is edge to edge', () => {
    assert.match(headerCss, /@media \(max-width:\s*639px\)/);
    assert.match(headerCss, /\.iarf-group-view--tasks\s*\{[^}]*margin-inline:\s*-10px/);
    assert.match(headerCss, /@media \(min-width:\s*640px\)\s*and \(max-width:\s*767px\)/);
    assert.match(headerCss, /\.iarf-group-view--tasks\s*\{[^}]*margin-inline:\s*-24px/);
});

test('GroupTasks mounts Pandatask embedded as a boolean and adds no frame of its own', () => {
    const mount = groupTasks.match(/mountBoard\([\s\S]*?\{([\s\S]*?)\}\);/);
    assert.ok(mount, 'GroupTasks calls mountBoard with an options object');
    assert.match(mount[1], /embedded:\s*true/);
    assert.match(groupTasks, /<div ref=\{containerRef\} \/>/);
    assert.doesNotMatch(
        groupTasks,
        /group-tasks-wrapper[^"]*(?:\bp-\d|\bborder\b)/,
        'the board mount wrapper carries no padding or border',
    );
    const compat = read('src/legacy-compat.d.ts');
    assert.match(compat, /embedded\?:\s*boolean/);
});

test('the content keeps the gap below the header that the old card gave it', () => {
    assert.match(
        headerCss,
        /\.iarf-group-view > \.group-body \{\s*margin-top: 1\.5rem;/,
        '24px between the header and the content on every tab but Tasks',
    );
    assert.match(
        headerCss,
        /\.iarf-group-view--tasks > \.group-body \{\s*margin-top: 1rem;/,
        '16px on Tasks, so the board still starts high',
    );
    assert.match(
        groupView,
        /data-testid="group-header-sentinel"[\s\S]*?<div className="group-body animate-fade-in">/,
        'the content follows the sentinel, so the margin is the same in both header states',
    );
});
