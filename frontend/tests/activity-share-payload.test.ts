import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildActivitySharePayload,
    getShareableCourses,
} from '../src/features/activity/utils/activitySharePayload.ts';
import type { Course } from '../src/types/index.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const course = (id: number, title: string, allowed?: boolean): Course =>
    ({
        id,
        title,
        ...(allowed === undefined ? {} : { capabilities: { can_join_discussion: allowed } }),
    }) as Course;

test('profile shares preserve the original reference and optional message', () => {
    assert.deepEqual(buildActivitySharePayload(17, '', 'profile'), {
        type: 'activity_share',
        secondary_item_id: 17,
        content: '',
        component: 'activity',
        item_id: 0,
    });
});

test('group IDs and course IDs are distinct destinations', () => {
    const group = buildActivitySharePayload(17, 'Read this', 'group:12');
    const course = buildActivitySharePayload(17, 'Read this', 'course:12');
    assert.equal(group.component, 'groups');
    assert.equal(group.item_id, 12);
    assert.equal(group.tags, undefined);
    assert.equal(course.component, 'activity');
    assert.equal(course.item_id, 0);
    assert.equal(course.secondary_item_id, 17);
    assert.equal(course.tags, 'course-12,type:discussion');
    assert.equal(course.hide_sitewide, true);
});

test('course shares retain a message without copying source metadata', () => {
    const payload = buildActivitySharePayload(17, 'For our next session', 'course:3');
    assert.equal(payload.content, 'For our next session');
    assert.equal(payload.tags, 'course-3,type:discussion');
    assert.equal('attachments' in payload, false);
    assert.equal('primary_item_id' in payload, false);
});

test('invalid destinations never silently fall back to a public profile', () => {
    for (const destination of [
        '',
        '12',
        'course:0',
        'group:-1',
        'course:01',
        'course:1.5',
        'course:12x',
        'course:9007199254740993',
    ]) {
        assert.throws(
            () => buildActivitySharePayload(17, '', destination),
            /valid sharing destination/,
        );
    }
});

test('invalid source IDs are rejected', () => {
    for (const id of [0, -1, NaN, 1.5, Number.MAX_SAFE_INTEGER + 1]) {
        assert.throws(
            () => buildActivitySharePayload(id, '', 'profile'),
            /original post is invalid/,
        );
    }
});

test('only server-authorized discussion destinations are offered', () => {
    const available = getShareableCourses([
        course(1, 'Accessible course', true),
        course(2, 'Enrollment required', false),
        course(3, 'Capabilities missing'),
        course(4, 'Managed draft', true),
        course(0, 'Invalid ID', true),
    ]);
    assert.deepEqual(
        available.map((item) => item.id),
        [1, 4],
    );
});

test('catalogue and instructor destinations are deduplicated and sorted', () => {
    const available = getShareableCourses([
        course(2, 'Zoology', true),
        course(1, 'Art', true),
        course(1, 'Art', true),
    ]);
    assert.deepEqual(
        available.map((item) => item.id),
        [1, 2],
    );
});
