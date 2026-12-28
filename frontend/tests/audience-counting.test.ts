import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createAudienceQueue } from '../src/features/lms/audience/audienceQueue.ts';
import { createWatchSteps } from '../src/features/lms/audience/watchSteps.ts';
import { columnTop, labelledColumns } from '../src/shared/components/charts/columnScale.ts';

/** Plays from one place to another in the quarter seconds a player reports. */
const play = (
    progress: (position: number, duration: number, playing: boolean) => void,
    from: number,
    to: number,
    duration: number,
    playing = true,
) => {
    for (let at = from; at <= to; at += 0.25) progress(at, duration, playing);
};

test('a recording watched through counts every step once, in order', () => {
    const steps: string[] = [];
    const progress = createWatchSteps((step) => steps.push(step));
    play(progress, 0, 600, 600);
    play(progress, 0, 600, 600);
    assert.deepEqual(steps, ['start', 'reached_25', 'reached_50', 'reached_75', 'finished']);
});

test('a glance is not a play', () => {
    const steps: string[] = [];
    const progress = createWatchSteps((step) => steps.push(step));
    play(progress, 0, 4, 600);
    assert.deepEqual(steps, []);
    play(progress, 4.25, 6, 600);
    assert.deepEqual(steps, ['start']);
});

test('drawing the marker along a paused recording is not playing it', () => {
    const steps: string[] = [];
    const progress = createWatchSteps((step) => steps.push(step));
    play(progress, 0, 60, 60, false);
    assert.deepEqual(steps, []);
    play(progress, 60, 61, 60);
    assert.deepEqual(steps, []);
});

test('jumping about counts nothing until the recording plays from there', () => {
    const steps: string[] = [];
    const progress = createWatchSteps((step) => steps.push(step));
    for (const place of [0, 100, 300, 590, 20, 580]) progress(place, 600, true);
    assert.deepEqual(steps, []);
    play(progress, 400, 410, 600);
    // Whoever watches from two thirds in has got past a quarter and a half.
    assert.deepEqual(steps, ['start', 'reached_25', 'reached_50']);
});

test('a paused player, an unknown length and a very short clip are handled', () => {
    const steps: string[] = [];
    const progress = createWatchSteps((step) => steps.push(step));
    for (let tick = 0; tick < 100; tick += 1) progress(12, 600, true);
    progress(13, Number.NaN, true);
    progress(13, 0, true);
    assert.deepEqual(steps, []);
    const clip: string[] = [];
    play(
        createWatchSteps((step) => clip.push(step)),
        0,
        12,
        12,
    );
    assert.deepEqual(clip, ['start', 'reached_25', 'reached_50', 'reached_75', 'finished']);
});

const queueFor = (clock: { now: number }) => {
    const sent: Array<[number, number]> = [];
    const left: Array<[number, number]> = [];
    const flushes: Array<() => void> = [];
    const queue = createAudienceQueue({
        send: (courseId, events) => {
            sent.push([courseId, events.length]);
            return Promise.reject(new Error('offline'));
        },
        sendOnLeave: (courseId, events) => left.push([courseId, events.length]),
        schedule: (flush) => flushes.push(flush),
        now: () => clock.now,
    });
    return { queue, sent, left, flush: () => flushes.splice(0).forEach((run) => run()) };
};

test('the same page opened again within half an hour is one visit', () => {
    const clock = { now: 0 };
    const { queue, sent, flush } = queueFor(clock);
    const open = { object: 'session', id: 3, metric: 'open' } as const;
    queue.count(7, open);
    queue.count(7, open);
    clock.now = 29 * 60_000;
    queue.count(7, open);
    flush();
    assert.deepEqual(sent, [[7, 1]]);
    clock.now = 31 * 60_000;
    queue.count(7, open);
    flush();
    assert.deepEqual(sent, [
        [7, 1],
        [7, 1],
    ]);
});

test('counts travel together, course by course, in batches the server takes', () => {
    const { queue, sent, flush } = queueFor({ now: 0 });
    for (let id = 1; id <= 25; id += 1) queue.count(7, { object: 'resource', id, metric: 'open' });
    queue.count(8, { object: 'course', id: 8, metric: 'open' });
    queue.count(0, { object: 'course', id: 1, metric: 'open' });
    queue.count(8, { object: 'text', id: 0, metric: 'open' });
    flush();
    assert.deepEqual(sent, [
        [7, 20],
        [7, 5],
        [8, 1],
    ]);
});

test('what still waits when the page goes away leaves once', () => {
    const { queue, sent, left, flush } = queueFor({ now: 0 });
    queue.count(7, { object: 'video', id: 3, metric: 'start' });
    queue.leave();
    queue.leave();
    flush();
    assert.deepEqual(left, [[7, 1]]);
    assert.deepEqual(sent, []);
});

test('a chart of counts reaches a round number with a whole half', () => {
    const tops = [0, 1, 2, 3, 5, 9, 10, 11, 27, 41, 99, 100, 101, 1234];
    assert.deepEqual(tops.map(columnTop), [2, 2, 2, 4, 6, 10, 10, 20, 30, 50, 100, 100, 200, 2000]);
});

test('labels below a chart stay few and start with the first column', () => {
    assert.deepEqual(labelledColumns(4), [0, 1, 2, 3]);
    assert.deepEqual(labelledColumns(23), [0, 5, 10, 15, 20]);
    for (let count = 1; count <= 400; count += 1) {
        const labelled = labelledColumns(count);
        assert.ok(labelled.length <= 6, String(count));
        assert.ok(labelled.every((index) => index < count));
    }
});
