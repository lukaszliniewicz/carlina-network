import assert from 'node:assert/strict';
import test from 'node:test';
import {
    opensWholeCourse,
    shareTargets,
    shareTokenFromHash,
    sharedWithVisitor,
    unitSharedUntil,
    withShareToken,
} from '../src/features/lms/share/shareLinks.ts';

const TOKEN = 'abcdefghijklm-_p0123456789abcdef0123456789abcdef';
const soon = '2035-02-01T10:00:00Z';
const later = '2035-03-01T10:00:00Z';
const course = (share_access?: unknown, can_view_content = false) =>
    ({
        capabilities: { can_view_content },
        share_access,
        syllabus: [{ id: 10 }, { id: 20 }],
    }) as unknown as Parameters<typeof sharedWithVisitor>[0];

test('the token travels after the # and comes back out of it', () => {
    const link = withShareToken('https://example.org/c/1/?lang=de#old', TOKEN);
    assert.equal(link, `https://example.org/c/1/?lang=de#share=${TOKEN}`);
    assert.equal(shareTokenFromHash(new URL(link).hash), TOKEN);
    assert.equal(shareTokenFromHash(''), '');
    assert.equal(shareTokenFromHash('#session-about'), '');
});

test("each network's link carries the whole address and title, encoded", () => {
    const address = 'https://example.org/c/1/?lang=de&x=1';
    for (const { id, href } of shareTargets(address, 'Peace & quiet')) {
        const link = new URL(href);
        const carried = [...link.searchParams.values()].join('\n');
        assert.ok(carried.includes(address), `${id} loses part of the address`);
        assert.match(link.protocol, id === 'email' ? /^mailto:$/ : /^https:$/);
    }
});

test('a link to one session opens it and its time slots, nothing else', () => {
    const shared = course({ whole: null, units: [{ id: 10, expires_at: soon }] });
    assert.equal(unitSharedUntil(shared, { id: 10 }), soon);
    assert.equal(unitSharedUntil(shared, { id: 11, parent_id: 10 }), soon);
    assert.equal(unitSharedUntil(shared, { id: 20 }), null);
    assert.equal(opensWholeCourse(shared), false);
    assert.deepEqual(sharedWithVisitor(shared), { whole: false, until: soon, units: [{ id: 10 }] });
});

test('a link to the whole item opens everything', () => {
    const shared = course({ whole: later, units: [] });
    assert.equal(unitSharedUntil(shared, { id: 20 }), later);
    assert.equal(opensWholeCourse(shared), true);
    assert.equal(sharedWithVisitor(shared)?.whole, true);
});

test('without a link, or for someone who has access anyway, there is nothing to say', () => {
    assert.equal(sharedWithVisitor(course()), null);
    assert.equal(sharedWithVisitor(course({ whole: later, units: [] }, true)), null);
    assert.equal(opensWholeCourse(course(undefined, true)), true);
    assert.equal(unitSharedUntil(course(), { id: 10 }), null);
});
