import assert from 'node:assert/strict';
import test from 'node:test';

import {
    buildGroupNavigationTree,
    flattenGroupNavigationTree,
    getGroupNavigationParentOptions,
    isUnavailableGroupNavigationRoute,
    moveGroupNavigationItem,
    moveGroupNavigationSibling,
    renamedTabNames,
    shouldShowGroupWorkLogsOffState,
} from '../src/features/groups/navigation/groupNavigation.ts';

const native = (slug: string) => ({
    slug,
    name: slug,
    is_native: true,
    link: `/${slug}`,
});

const custom = (id: number, slug: string, parentId = 0) => ({
    id,
    slug,
    name: slug,
    parent_id: parentId,
    is_native: true,
    link: `/${slug}`,
    page_type: 'standard' as const,
});

test('a navigation save keeps only the native tab names an administrator chose', () => {
    // An Events tab still showing its default translation is not a choice; a renamed Polls tab is.
    const items = [
        { ...native('events'), name: 'Événements' },
        { ...native('polls'), name: 'Sondages', renamed: true },
        { ...custom(9, 'private-notes'), name: 'Notes', renamed: true },
    ];
    assert.deepEqual(renamedTabNames(items), { polls: 'Sondages' });
});

test('buildGroupNavigationTree preserves recursively nested branches', () => {
    const tree = buildGroupNavigationTree([
        native('home'),
        custom(10, 'resources'),
        custom(11, 'policies', 10),
        custom(12, 'archive', 11),
        native('members'),
    ]);

    assert.deepEqual(
        tree.map((item) => item.slug),
        ['home', 'resources', 'members'],
    );
    assert.deepEqual(
        tree[1].children.map((item) => item.slug),
        ['policies'],
    );
    assert.deepEqual(
        tree[1].children[0].children.map((item) => item.slug),
        ['archive'],
    );
    assert.deepEqual(
        flattenGroupNavigationTree(tree).map((item) => item.slug),
        ['home', 'resources', 'policies', 'archive', 'members'],
    );
});

test('malformed missing parents and cycles remain visible as roots', () => {
    const tree = buildGroupNavigationTree([
        custom(10, 'missing-parent', 999),
        custom(11, 'cycle-a', 12),
        custom(12, 'cycle-b', 11),
    ]);

    assert.deepEqual(
        tree.map((item) => item.slug),
        ['missing-parent', 'cycle-a', 'cycle-b'],
    );
});

test('arrow moves are scoped to siblings and retain complete branches', () => {
    const items = [
        native('home'),
        custom(10, 'resources'),
        custom(11, 'alpha', 10),
        custom(12, 'beta', 10),
        native('members'),
    ];

    assert.deepEqual(
        moveGroupNavigationSibling(items, 'beta', 'up').map((item) => item.slug),
        ['home', 'resources', 'beta', 'alpha', 'members'],
    );
    assert.deepEqual(
        moveGroupNavigationSibling(items, 'alpha', 'up').map((item) => item.slug),
        items.map((item) => item.slug),
    );
});

test('drag moves complete branches and prevents invalid native nesting', () => {
    const items = [
        native('home'),
        custom(10, 'resources'),
        custom(11, 'policies', 10),
        custom(20, 'about'),
        native('members'),
    ];

    const nested = moveGroupNavigationItem(items, 'about', 'resources', 'inside');
    assert.deepEqual(
        nested.map((item) => item.slug),
        ['home', 'resources', 'policies', 'about', 'members'],
    );
    assert.equal(nested.find((item) => item.slug === 'about')?.parent_id, 10);

    const movedBranch = moveGroupNavigationItem(items, 'resources', 'members', 'after');
    assert.deepEqual(
        movedBranch.map((item) => item.slug),
        ['home', 'about', 'members', 'resources', 'policies'],
    );

    assert.deepEqual(moveGroupNavigationItem(items, 'home', 'resources', 'inside'), items);
    assert.deepEqual(moveGroupNavigationItem(items, 'resources', 'policies', 'inside'), items);
});

test('parent choices include deep custom branches but exclude the edited branch', () => {
    const items = [
        native('home'),
        custom(10, 'resources'),
        custom(11, 'policies', 10),
        custom(12, 'archive', 11),
        custom(20, 'about'),
    ];

    assert.deepEqual(getGroupNavigationParentOptions(items), [
        { id: 10, label: 'resources', depth: 0 },
        { id: 11, label: 'policies', depth: 1 },
        { id: 12, label: 'archive', depth: 2 },
        { id: 20, label: 'about', depth: 0 },
    ]);
    assert.deepEqual(getGroupNavigationParentOptions(items, 10), [
        { id: 20, label: 'about', depth: 0 },
    ]);
});

test('server-gated routes are unavailable when omitted from authenticated navigation', () => {
    const items = [native('home'), native('members'), native('polls')];

    assert.equal(isUnavailableGroupNavigationRoute(items, 'polls'), false);
    assert.equal(isUnavailableGroupNavigationRoute(items, 'manage'), true);
    assert.equal(isUnavailableGroupNavigationRoute(items, 'work-logs'), true);
    assert.equal(
        isUnavailableGroupNavigationRoute([...items, native('work-logs')], 'work-logs'),
        false,
    );
    assert.equal(isUnavailableGroupNavigationRoute(items, 'address-book'), true);
    assert.equal(
        isUnavailableGroupNavigationRoute([...items, native('address-book')], 'address-book'),
        false,
    );
    assert.equal(isUnavailableGroupNavigationRoute(items, 'unknown-custom-page'), false);
});

test('the work-logs off-state explanation shows only to members while the section is off', () => {
    const items = [native('home'), native('members')];

    // A member on the work-logs tab sees Pandatask's own explanation.
    assert.equal(shouldShowGroupWorkLogsOffState(items, 'work-logs', true), true);
    // Everyone else keeps the generic unavailable state.
    assert.equal(shouldShowGroupWorkLogsOffState(items, 'work-logs', false), false);
    assert.equal(shouldShowGroupWorkLogsOffState(items, 'manage', true), false);
    assert.equal(shouldShowGroupWorkLogsOffState(items, 'home', true), false);
    // When the section is on, the tab renders normally for members.
    assert.equal(
        shouldShowGroupWorkLogsOffState([...items, native('work-logs')], 'work-logs', true),
        false,
    );
});
