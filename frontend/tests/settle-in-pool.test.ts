import assert from 'node:assert/strict';
import test from 'node:test';
import { settleInPool } from '../src/shared/utils/settleInPool.ts';

// A batch upload sends a few files at once and keeps what succeeded when one file is refused.

const pause = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

test('no more files than the limit are in flight at once', async () => {
    let inFlight = 0;
    let most = 0;
    await settleInPool(
        Array.from({ length: 10 }, (_, i) => i),
        3,
        async () => {
            inFlight += 1;
            most = Math.max(most, inFlight);
            await pause(5);
            inFlight -= 1;
        },
    );
    assert.equal(most, 3);
});

test('a refused file does not stop the others, and each outcome is kept in the order of the files', async () => {
    const outcomes = await settleInPool([0, 1, 2, 3, 4, 5], 3, async (n) => {
        await pause(n % 2 === 0 ? 1 : 3);
        if (n === 2) throw new Error('The file is too large.');
        return `uploaded ${n}`;
    });

    assert.equal(outcomes.length, 6);
    assert.deepEqual(
        outcomes.map((outcome) => outcome.status),
        ['fulfilled', 'fulfilled', 'rejected', 'fulfilled', 'fulfilled', 'fulfilled'],
    );
    assert.equal(outcomes[0].status === 'fulfilled' && outcomes[0].value, 'uploaded 0');
    assert.equal(outcomes[5].status === 'fulfilled' && outcomes[5].value, 'uploaded 5');
});

test('an empty batch has no outcomes and starts nothing', async () => {
    let started = 0;
    const outcomes = await settleInPool([], 3, async () => {
        started += 1;
    });
    assert.deepEqual(outcomes, []);
    assert.equal(started, 0);
});
