import test from 'node:test';
import assert from 'node:assert/strict';
import type { AxiosInstance } from 'axios';
import {
    postActivityFromComposer,
    postActivityFromFeed,
    postActivityReply,
    postGroupTopic,
} from '../src/features/activity/utils/activityCreateRequest.ts';

type Sent = { url: string; body: Record<string, unknown>; config?: unknown };

function recorder() {
    const sent: Sent[] = [];
    const client = {
        post: async (url: string, body: Record<string, unknown>, config?: unknown) => {
            sent.push({ url, body, config });
            return { data: { id: 91, success: true } };
        },
    };
    return { sent, client: client as unknown as Pick<AxiosInstance, 'post'> };
}

const KEY = 'publish-key-0001-aaaaaaaa';
const headerOf = (sent: Sent) =>
    (sent.config as { headers?: Record<string, string> } | undefined)?.headers?.['Idempotency-Key'];

test('a post from the activity composer carries its key as the Idempotency-Key header only', () => {
    const { sent, client } = recorder();
    void postActivityFromComposer(client, {
        content: '<p>Hello</p>',
        tags: ['news'],
        title: 'Topic',
        idempotencyKey: KEY,
    });

    assert.equal(sent[0].url, 'iarf/v1/activity');
    assert.equal(headerOf(sent[0]), KEY);
    assert.equal('idempotencyKey' in sent[0].body, false);
    assert.equal('idempotency_key' in sent[0].body, false);
});

test('a post from the feed and a group topic carry their key', () => {
    const { sent, client } = recorder();
    void postActivityFromFeed(
        client,
        { content: '<p>Feed</p>', idempotencyKey: KEY },
        { activeTopic: null, activeTheme: null, tag: 'climate' },
    );
    void postGroupTopic(
        client,
        { content: '<p>Group</p>', title: 'Topic', idempotencyKey: `${KEY}-group` },
        { groupId: 12, activeTopic: null, activeTheme: null },
    );

    assert.equal(headerOf(sent[0]), KEY);
    assert.equal(headerOf(sent[1]), `${KEY}-group`);
    assert.equal(sent[1].body.component, 'groups');
});

test('a reply carries its key, and a send without one leaves the header to the client', () => {
    const { sent, client } = recorder();
    void postActivityReply(client, {
        content: '<p>Reply</p>',
        rootId: 5,
        targetId: 7,
        attachments: [],
        notificationSubject: '',
        notificationAudience: null,
        idempotencyKey: KEY,
    });
    void postActivityReply(client, {
        content: '<p>Reply</p>',
        rootId: 5,
        targetId: 0,
        attachments: [],
        notificationSubject: '',
        notificationAudience: null,
    });

    assert.equal(headerOf(sent[0]), KEY);
    assert.equal(sent[0].body.primary_item_id, 5);
    assert.equal(sent[0].body.secondary_item_id, 7);
    assert.equal(sent[1].config, undefined);
});
