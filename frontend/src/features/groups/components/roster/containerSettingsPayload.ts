import type { RosterContainerInput } from '@/api';
import type { ContainerSettingsFormValues } from './rosterModels';

/**
 * The body a roster container is created or saved with. A duty roster keeps its cadence and contact
 * e-mail, a schedule keeps its guest settings; the fields that do not apply to the type are cleared.
 */
export function rosterContainerPayload(
    data: ContainerSettingsFormValues,
    roles: ReadonlyArray<{ value: string }>,
): RosterContainerInput {
    const normalizedRoles = roles.map((role) => role.value.trim()).filter(Boolean);
    const fallbackRoles = data.container_type === 'schedule' ? ['Host', 'Guest'] : ['Assignee'];
    const payload: RosterContainerInput = {
        name: data.name || 'New Plan',
        container_type: data.container_type,
        period_type: data.period_type || null,
        item_name_singular: data.item_name_singular || 'Item',
        item_name_plural: data.item_name_plural || 'Items',
        name_field_label: data.name_field_label || 'Title',
        role_fields: normalizedRoles.length ? normalizedRoles : fallbackRoles,
        guest_role_map: data.guest_role_map || '',
        guest_start_date: data.guest_start_date || null,
        guest_end_date: data.guest_end_date || null,
        one_per_weekend: !!data.one_per_weekend,
        enable_courses: !!data.enable_courses,
        notify_on_submission: !!data.notify_on_submission,
        enable_sharing: !!data.enable_sharing,
        regenerate_token: !!data.regenerate_token,
        contact_email: data.contact_email || '',
        reminder_hours_before: Number(data.reminder_hours_before) || 24,
    };
    if (data.container_type === 'duty_roster' || data.container_type === 'roster') {
        payload.guest_role_map = '';
        payload.guest_start_date = null;
        payload.guest_end_date = null;
        payload.one_per_weekend = false;
        payload.enable_sharing = false;
        payload.enable_courses = false;
        payload.contact_email = '';
        payload.notify_on_submission = false;
        payload.regenerate_token = false;
    } else {
        payload.period_type = null;
    }

    return payload;
}
