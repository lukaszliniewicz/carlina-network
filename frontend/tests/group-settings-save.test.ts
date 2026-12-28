import assert from 'node:assert/strict';
import test from 'node:test';

import { changedSettingsPayload } from '../src/features/groups/components/groupSettingsPayload.ts';

const values = {
    name: 'Choir',
    description: 'Weekly rehearsals',
    status: 'private' as const,
    features: { tasks: true, forum: false },
    task_settings: { feed_widget_enabled: true, preview_count: 3 },
};

test('a Save sends nothing the person did not change', () => {
    assert.deepEqual(changedSettingsPayload(values, {}), {});
});

test('a Save sends only the fields that changed', () => {
    assert.deepEqual(changedSettingsPayload(values, { name: true }), { name: 'Choir' });
    assert.deepEqual(changedSettingsPayload(values, { status: true }), { status: 'private' });
    assert.deepEqual(changedSettingsPayload(values, { features: { tasks: true } }), {
        features: { tasks: true, forum: false },
    });
});
