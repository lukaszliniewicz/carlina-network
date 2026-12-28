import assert from 'node:assert/strict';
import { test } from 'node:test';
import { rosterContainerPayload } from '../src/features/groups/components/roster/containerSettingsPayload.ts';
import type { ContainerSettingsFormValues } from '../src/features/groups/components/roster/rosterModels.ts';

const form = (patch: Partial<ContainerSettingsFormValues>): ContainerSettingsFormValues => ({
    name: 'Sunday Service',
    description: '',
    container_type: 'schedule',
    period_type: 'weekly',
    item_name_singular: 'Event',
    item_name_plural: 'Events',
    name_field_label: 'Title',
    role_fields: ['Host', 'Guest'],
    guest_role_map: '',
    enable_sharing: false,
    regenerate_token: false,
    one_per_weekend: false,
    enable_courses: false,
    guest_start_date: '',
    guest_end_date: '',
    contact_email: '',
    reminder_hours_before: 24,
    notify_on_submission: false,
    ...patch,
});

test('a schedule without a contact address sends the empty values that clear them', () => {
    const body = rosterContainerPayload(form({ container_type: 'schedule' }), [
        { value: 'Host' },
        { value: 'Guest' },
    ]);
    assert.equal(body.period_type, null);
    assert.equal(body.contact_email, '');
    assert.equal(body.guest_start_date, null);
    assert.equal(body.guest_end_date, null);
});

test('a duty roster sends its cadence and an empty contact address, which the route accepts', () => {
    const body = rosterContainerPayload(
        form({ container_type: 'duty_roster', period_type: 'monthly' }),
        [{ value: 'Assignee' }],
    );
    assert.equal(body.period_type, 'monthly');
    assert.equal(body.contact_email, '');
    assert.deepEqual(body.role_fields, ['Assignee']);
});
