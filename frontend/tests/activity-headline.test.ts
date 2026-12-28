import assert from 'node:assert/strict';
import test from 'node:test';
import {
    ACTOR_ONLY,
    activityHeadlineMessage,
} from '../src/features/activity/components/activityHeadlineMessage.ts';
import type { Activity } from '../src/types/index.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();
window.IARF_Settings = { identity: { short_name: 'Riverside' } };

const activity = (fields: Partial<Activity>): Activity =>
    ({
        id: 1,
        user_id: 7,
        type: 'activity_update',
        action: '',
        content: '',
        date: '2026-11-20T10:00:00',
        ...fields,
    }) as Activity;

const inGroup = { component: 'groups', group_slug: 'trustees', group_name: 'Trustees' };

test('posts name the actor alone in a group feed and add the group elsewhere', () => {
    assert.equal(activityHeadlineMessage(activity(inGroup), false), ACTOR_ONLY);
    assert.equal(
        activityHeadlineMessage(activity(inGroup), true),
        '<actor/> posted in the group <group/>',
    );
    assert.equal(
        activityHeadlineMessage(activity({ component: 'activity' }), true),
        '<actor/> posted',
    );
    assert.equal(
        activityHeadlineMessage(activity({ ...inGroup, type: 'activity_status' }), true),
        '<actor/> posted in the group <group/>',
    );
});

test('a payload without the group name drops the group rather than guessing it', () => {
    assert.equal(
        activityHeadlineMessage(activity({ component: 'groups', group_slug: 'trustees' }), true),
        '<actor/> posted',
    );
});

test('shares say whose post was shared and where', () => {
    const own = { shared_activity: activity({ id: 2, user_id: 7 }) };
    const other = { shared_activity: [activity({ id: 2, user_id: 9 })] };
    assert.equal(
        activityHeadlineMessage(activity({ type: 'activity_share', ...own }), true),
        '<actor/> shared their post',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'activity_share', ...inGroup, ...own }), true),
        '<actor/> shared their post in the group <group/>',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'activity_share', ...other }), true),
        '<actor/> shared a post by <author/>',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'activity_share', ...inGroup, ...other }), false),
        '<actor/> shared a post by <author/>',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'activity_share' }), true),
        '<actor/> shared a post',
    );
    assert.equal(
        activityHeadlineMessage(
            activity({ type: 'activity_share', iarf_activity_tags: ['course-12'], ...other }),
            true,
        ),
        '<actor/> shared a post to a course',
    );
});

test("Network's own types get whole sentences", () => {
    assert.equal(
        activityHeadlineMessage(activity({ type: 'iarf_poll', ...inGroup }), true),
        '<actor/> posted a poll in the group <group/>',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'new_group_meeting', ...inGroup }), false),
        '<actor/> created a meeting',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'iarf_cal_new_event_sitewide' }), true),
        '<actor/> posted an event',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'new_course', user_id: 0 }), true),
        'Riverside published a course',
    );
    assert.equal(
        activityHeadlineMessage(activity({ type: 'new_course' }), true),
        '<actor/> published a course',
    );
});

test('other types keep the server headline', () => {
    for (const type of [
        'joined_group',
        'new_blog_post',
        'friendship_created',
        'new_library_item',
    ]) {
        assert.equal(activityHeadlineMessage(activity({ type }), true), null, type);
    }
});
