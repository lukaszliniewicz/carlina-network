import assert from 'node:assert/strict';
import test from 'node:test';
import { createPreferenceSaveQueue } from '../src/features/calendar/utils/preferenceSaveQueue.ts';

type Preferences = Parameters<typeof createPreferenceSaveQueue>[0]['initial'];
type Request = Record<string, unknown> & { expected_revision: number };

const preferences = (revision = 7): Preferences => ({
    schema_version: 1,
    revision,
    timezone: 'Europe/London',
    conflict_warnings: false,
    reminder_defaults: { lead_minutes: 1440, channels: ['email', 'in_app'] },
    default_view_id: '',
    views: [
        {
            id: 'a',
            name: 'Council week',
            mode: 'calendar',
            calendar_view: 'timeGridWeek',
            sources: [],
            conflicts_only: false,
        },
        {
            id: 'b',
            name: 'Courses',
            mode: 'list',
            calendar_view: 'dayGridMonth',
            sources: [],
            conflicts_only: false,
        },
    ],
    updated_at: '',
});

/** A server that applies the same revision guard as the preferences service. */
const server = (start: Preferences) => {
    let stored = start;
    const requests: Request[] = [];
    const answers: Array<() => void> = [];
    const send = (request: Request) => {
        requests.push(request);
        return new Promise<Preferences>((resolve, reject) => {
            answers.push(() => {
                if (request.expected_revision !== stored.revision) {
                    reject(Object.assign(new Error('changed elsewhere'), { status: 409 }));
                    return;
                }
                const { expected_revision: _revision, ...patch } = request;
                stored = {
                    ...stored,
                    ...(patch as Partial<Preferences>),
                    revision: stored.revision + 1,
                };
                resolve(stored);
            });
        });
    };
    return {
        send,
        requests,
        answerNext: async () => {
            answers.shift()?.();
            await new Promise((resolve) => setTimeout(resolve, 0));
        },
        changeElsewhere: () => {
            stored = { ...stored, revision: stored.revision + 1 };
        },
        stored: () => stored,
    };
};

const harness = (initial = preferences()) => {
    const api = server(initial);
    const statuses: string[] = [];
    const saved: Preferences[] = [];
    const errors: unknown[] = [];
    const queue = createPreferenceSaveQueue({
        initial,
        send: api.send as never,
        onSaved: (value) => saved.push(value),
        onError: (error) => errors.push(error),
        onStatus: (status) => statuses.push(status),
    });
    return { api, queue, statuses, saved, errors };
};

test('quick changes in a row never fail the revision guard and carry the latest revision', async () => {
    const { api, queue, statuses, errors } = harness();
    queue.enqueue(() => ({ timezone: 'Europe/Warsaw' }));
    queue.enqueue((current) => ({
        reminder_defaults: { ...current.reminder_defaults, lead_minutes: 60 },
    }));
    queue.enqueue((current) => ({
        reminder_defaults: { ...current.reminder_defaults, channels: ['push'] },
    }));
    assert.equal(api.requests.length, 1, 'one request at a time');
    assert.equal(api.requests[0].expected_revision, 7);
    await api.answerNext();
    assert.equal(api.requests.length, 2, 'the waiting changes leave together');
    assert.equal(api.requests[1].expected_revision, 8);
    assert.deepEqual(api.requests[1].reminder_defaults, { lead_minutes: 60, channels: ['push'] });
    await api.answerNext();
    assert.deepEqual(errors, []);
    assert.equal(api.stored().revision, 9);
    assert.equal(api.stored().timezone, 'Europe/Warsaw');
    assert.deepEqual(api.stored().reminder_defaults, { lead_minutes: 60, channels: ['push'] });
    assert.deepEqual(statuses, ['saving', 'saving', 'saved']);
});

test('each change builds on the earlier ones, so two quick deletions both stick', async () => {
    const { api, queue } = harness();
    queue.enqueue(() => ({ conflict_warnings: true }));
    for (const id of ['a', 'b'])
        queue.enqueue((current) => ({
            views: current.views.filter((view) => view.id !== id),
        }));
    await api.answerNext();
    await api.answerNext();
    assert.deepEqual(api.stored().views, []);
    assert.equal(api.stored().conflict_warnings, true);
});

test('a change made elsewhere still fails with the conflict and drops the waiting changes', async () => {
    const { api, queue, statuses, errors, saved } = harness();
    api.changeElsewhere();
    queue.enqueue(() => ({ timezone: 'Asia/Tokyo' }));
    queue.enqueue(() => ({ conflict_warnings: true }));
    await api.answerNext();
    assert.equal(errors.length, 1);
    assert.equal((errors[0] as { status: number }).status, 409);
    assert.deepEqual(saved, []);
    assert.equal(api.requests.length, 1, 'nothing is sent on top of the conflict');
    assert.deepEqual(statuses, ['saving', 'error']);
});

test('success callbacks run once their change is saved, and a newer server copy is adopted when idle', async () => {
    const { api, queue } = harness();
    let named = '';
    queue.enqueue(
        () => ({ default_view_id: 'a' }),
        (value) => {
            named = value.default_view_id;
        },
    );
    queue.observe(preferences(20));
    assert.equal(queue.current().revision, 7, 'no adoption while a save is under way');
    await api.answerNext();
    assert.equal(named, 'a');
    queue.observe(preferences(20));
    assert.equal(queue.current().revision, 20);
});
