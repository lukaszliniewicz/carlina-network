import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildNotificationsCollectionUrl,
    notificationsCollectionParams,
} from '../src/shared/utils/notificationsQuery.ts';

type NotificationRow = {
    id: number;
    date_notified: string;
};

// BuddyPress BP_Notifications_Notification::get() reads order_by and sort_order
// (defaults: id, ASC) and ignores orderby and order.
function queryNotifications(rows: NotificationRow[], params: URLSearchParams) {
    const orderBy = params.get('order_by') || 'id';
    const descending = (params.get('sort_order') || 'ASC').toUpperCase() === 'DESC';
    const perPage = Number(params.get('per_page') || rows.length);
    const sorted = [...rows].sort((a, b) => {
        const compare =
            orderBy === 'date_notified'
                ? a.date_notified.localeCompare(b.date_notified)
                : a.id - b.id;
        return descending ? -compare : compare;
    });
    return sorted.slice(0, perPage);
}

const rows: NotificationRow[] = [
    { id: 1, date_notified: '2026-01-01T08:00:00' },
    { id: 2, date_notified: '2026-01-02T08:00:00' },
    { id: 3, date_notified: '2026-01-03T08:00:00' },
    { id: 4, date_notified: '2026-01-04T08:00:00' },
];

test('the shared notification address uses the parameters BuddyPress declares', () => {
    for (const perPage of [12, 50]) {
        const url = new URL(buildNotificationsCollectionUrl(perPage), 'https://example.test/');
        assert.equal(url.pathname, '/buddypress/v1/notifications');
        assert.equal(url.searchParams.get('context'), 'edit');
        assert.equal(url.searchParams.get('per_page'), String(perPage));
        assert.equal(url.searchParams.get('order_by'), 'date_notified');
        assert.equal(url.searchParams.get('sort_order'), 'DESC');
        assert.equal(url.searchParams.get('orderby'), null);
        assert.equal(url.searchParams.get('order'), null);
    }
});

test('the generated address returns the newest unread rows first', () => {
    const flyout = new URL(buildNotificationsCollectionUrl(12), 'https://example.test/')
        .searchParams;
    assert.deepEqual(
        queryNotifications(rows, flyout).map((row) => row.id),
        [4, 3, 2, 1],
    );

    const limited = new URL(buildNotificationsCollectionUrl(2), 'https://example.test/')
        .searchParams;
    assert.deepEqual(
        queryNotifications(rows, limited).map((row) => row.id),
        [4, 3],
    );

    assert.deepEqual(
        queryNotifications(
            rows,
            new URLSearchParams(notificationsCollectionParams(1) as Record<string, string>),
        ).map((row) => row.id),
        [4],
    );
});
