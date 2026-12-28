import assert from 'node:assert/strict';
import test from 'node:test';
import {
    getNavigationItemSignature,
    getVisibleNavigationRootIds,
    hasActiveNavigationDescendant,
} from '../src/shared/components/responsiveNavigationHelpers.ts';

test('hasActiveNavigationDescendant finds deep descendants without treating siblings as active', () => {
    const tree = {
        id: 'learning',
        label: 'Learning',
        children: [
            {
                id: 'courses',
                label: 'Courses',
                children: [{ id: 'course-42', label: 'Course 42' }],
            },
            { id: 'calendar', label: 'Calendar' },
        ],
    };

    assert.equal(hasActiveNavigationDescendant(tree, 'course-42'), true);
    assert.equal(hasActiveNavigationDescendant(tree.children[0], 'course-42'), true);
    assert.equal(hasActiveNavigationDescendant(tree.children[1], 'course-42'), false);
    assert.equal(hasActiveNavigationDescendant(tree), false);
});

test('getNavigationItemSignature changes for navigation-relevant nested changes', () => {
    const items = [
        {
            id: 'library',
            label: 'Library',
            children: [{ id: 'files', label: 'Files', href: '/files' }],
        },
    ];
    const initial = getNavigationItemSignature(items);

    assert.notEqual(
        initial,
        getNavigationItemSignature([
            { ...items[0], children: [{ ...items[0].children![0], href: '/documents' }] },
        ]),
    );
    assert.notEqual(
        initial,
        getNavigationItemSignature([
            { ...items[0], children: [{ ...items[0].children![0], disabled: true }] },
        ]),
    );
});

test('responsive allocation promotes the complete active root branch', () => {
    const items = [
        { id: 'home', label: 'Home' },
        {
            id: 'resources',
            label: 'Resources',
            children: [{ id: 'policies', label: 'Policies' }],
        },
        { id: 'members', label: 'Members' },
    ];
    const widths = new Map([
        ['home', 70],
        ['resources', 120],
        ['members', 100],
    ]);

    assert.deepEqual(getVisibleNavigationRootIds(items, widths, 230, 48, 8, 'policies'), [
        'resources',
    ]);
    assert.deepEqual(getVisibleNavigationRootIds(items, widths, 500, 48, 8, 'policies'), [
        'home',
        'resources',
        'members',
    ]);
});
