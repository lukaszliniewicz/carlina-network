import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    mergeNewestThreadPage,
    nextThreadPageParam,
    type ThreadPages,
} from '../src/features/messaging/chatThreadPages.ts';

// The newest page is refreshed on its own. These tests fix what the cache keeps: the history
// below the newest page, the messages that fell out of the newest window, and optimistic sends.

type Entry = { id: number | string; message: { rendered: string } };
const range = (from: number, to: number): Entry[] =>
    Array.from({ length: to - from + 1 }, (_, index) => ({
        id: from + index,
        message: { rendered: `Message ${from + index}` },
    }));
const page = (messages: Entry[]) => ({ id: 101, subject: 'Chat', recipients: [], messages });
const idsOf = (value: { messages: Entry[] }) => value.messages.map((entry) => entry.id);

test('a newest page with nothing new keeps the older history as it was', () => {
    const old = {
        pages: [page(range(81, 100)), page(range(61, 80))],
        pageParams: [0, 81],
    } as unknown as ThreadPages;
    const merged = mergeNewestThreadPage(old, page(range(81, 100)) as never);
    assert.deepEqual(idsOf(merged.pages[0] as never), idsOf(page(range(81, 100))));
    assert.deepEqual(idsOf(merged.pages[1] as never), idsOf(page(range(61, 80))));
    assert.deepEqual(merged.pageParams, [0, 81]);
});

test('messages that fell out of the newest window stay in place between the pages', () => {
    const old = {
        pages: [page(range(81, 100)), page(range(61, 80))],
        pageParams: [0, 81],
    } as unknown as ThreadPages;
    const merged = mergeNewestThreadPage(old, page(range(85, 104)) as never);
    assert.deepEqual(idsOf(merged.pages[0] as never), idsOf(page(range(81, 104))));
    assert.deepEqual(idsOf(merged.pages[1] as never), idsOf(page(range(61, 80))));
    assert.deepEqual(merged.pageParams, [0, 81]);
});

test('a message received after the fetch began is not dropped', () => {
    const old = { pages: [page(range(81, 105))], pageParams: [0] } as unknown as ThreadPages;
    const merged = mergeNewestThreadPage(old, page(range(81, 100)) as never);
    assert.deepEqual(idsOf(merged.pages[0] as never), idsOf(page(range(81, 105))));
});

test('an optimistic message of a send in flight stays at the end', () => {
    const cached = [...range(81, 100), { id: 'temp-key-1', message: { rendered: 'Sending' } }];
    const old = { pages: [page(cached)], pageParams: [0] } as unknown as ThreadPages;
    const merged = mergeNewestThreadPage(old, page(range(81, 100)) as never);
    assert.deepEqual(idsOf(merged.pages[0] as never), [
        ...idsOf(page(range(81, 100))),
        'temp-key-1',
    ]);
});

test('a newest page that starts above everything cached replaces the cache, so no gap is made', () => {
    const old = {
        pages: [page(range(81, 100)), page(range(61, 80))],
        pageParams: [0, 81],
    } as unknown as ThreadPages;
    const merged = mergeNewestThreadPage(old, page(range(200, 219)) as never);
    assert.equal(merged.pages.length, 1);
    assert.deepEqual(merged.pageParams, [0]);
    assert.deepEqual(idsOf(merged.pages[0] as never), idsOf(page(range(200, 219))));
});

test('with nothing cached, the fresh page is the cache', () => {
    const merged = mergeNewestThreadPage(undefined, page(range(1, 5)) as never);
    assert.equal(merged.pages.length, 1);
    assert.deepEqual(idsOf(merged.pages[0] as never), idsOf(page(range(1, 5))));
});

test('the next page is requested after a full page, and also after a newest page that grew', () => {
    assert.equal(nextThreadPageParam(page(range(81, 100)) as never), 81);
    assert.equal(nextThreadPageParam(page(range(81, 104)) as never), 81);
    assert.equal(nextThreadPageParam(page(range(81, 99)) as never), undefined);
});

test('a page the newest page reaches into is dropped, so the history can still be paged', () => {
    const old = {
        pages: [page(range(41, 60)), page(range(21, 40))],
        pageParams: [0, 41],
    } as unknown as ThreadPages;
    // Messages 41 to 50 were deleted, so the newest twenty now reach down into the page of 21 to 40.
    const fresh = [...range(31, 40), ...range(51, 60)];
    const merged = mergeNewestThreadPage(old, page(fresh) as never);
    // Messages 1 to 30 are still to be loaded, so the last page must still offer a cursor for them.
    const last = merged.pages[merged.pages.length - 1];
    assert.equal(nextThreadPageParam(last as never), 31);
    assert.deepEqual(merged.pageParams, [0]);
    assert.deepEqual(idsOf(merged.pages[0] as never), idsOf(page(fresh)));
});
