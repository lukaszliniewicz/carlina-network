import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    mergeNotificationPages,
    notificationTime,
} from '../src/features/directory/components/member-tabs/notificationPages.ts';
import { buildNotificationsCollectionUrl } from '../src/shared/utils/notificationsQuery.ts';

const note = (id: number, date: string) => ({ id, date_notified: date });

test('read and unread notifications are listed together, newest first, each once', () => {
    const unread = [note(9, '2026-12-24T10:00:00'), note(7, '2026-12-22T10:00:00')];
    const read = [
        note(8, '2026-12-23T10:00:00'),
        note(7, '2026-12-22T10:00:00'),
        note(2, '2026-12-01T10:00:00'),
    ];
    assert.deepEqual(
        mergeNotificationPages([unread, read]).map((item) => item.id),
        [9, 8, 7, 2],
    );
});

test('notifications made at the same time keep the later id first, and undated ones go last', () => {
    const same = '2026-12-20T08:00:00';
    const merged = mergeNotificationPages([[note(3, same), { id: 5 }], [note(4, same)]]);
    assert.deepEqual(
        merged.map((item) => item.id),
        [4, 3, 5],
    );
});

test('a notification without a usable date has time zero', () => {
    assert.equal(notificationTime({ id: 1 }), 0);
    assert.equal(notificationTime({ id: 1, date: 'not a date' }), 0);
});

test('the read list asks BuddyPress for read notifications, one page at a time', () => {
    const params = new URL(
        buildNotificationsCollectionUrl(20, { isNew: false, page: 2 }),
        'https://network.invalid/',
    ).searchParams;
    assert.equal(params.get('is_new'), 'false');
    assert.equal(params.get('page'), '2');
    assert.equal(params.get('per_page'), '20');
});

test('without a state the request keeps BuddyPress unread-only default', () => {
    const params = new URL(buildNotificationsCollectionUrl(12), 'https://network.invalid/')
        .searchParams;
    assert.equal(params.has('is_new'), false);
    assert.equal(params.has('page'), false);
});
