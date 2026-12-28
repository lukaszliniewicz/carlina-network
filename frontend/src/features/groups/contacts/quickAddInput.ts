import type { ContactCreateInput, ContactRef } from '../../../api/groupContacts.ts';

/** An organisation chosen in quick add: an existing record, or a new one the member asked for by name. */
export type QuickAddOrganisation = { existing: ContactRef } | { create: string } | null;

export interface QuickAddValues {
    name: string;
    organisation: QuickAddOrganisation;
    where: string;
    date: string;
    note: string;
    /** The ranked label chosen for the person; null is General. */
    level: number | null;
}

/** "Where you met" and the note, each on its own line, in the member's own words and nothing else. */
export function buildQuickAddSummary(where: string, note: string): string {
    return [where.trim(), note.trim()].filter(Boolean).join('\n');
}

/** The group's default level for new people is the server's to apply, so only a higher choice is sent. */
export function buildQuickAddInput(
    values: QuickAddValues,
    defaultLevelId: number | null = null,
): ContactCreateInput {
    const input: ContactCreateInput = { kind: 'person', display_name: values.name.trim() };
    const organisation = values.organisation;
    if (organisation && 'existing' in organisation) {
        input.affiliations = [{ organisation_id: organisation.existing.id, is_current: true }];
    } else if (organisation && organisation.create.trim()) {
        input.new_organisation = { display_name: organisation.create.trim() };
    }
    if (values.level && values.level !== defaultLevelId) input.labels = [values.level];
    const summary = buildQuickAddSummary(values.where, values.note);
    if (summary) input.first_entry = { occurred_on: values.date, kind: 'event', summary };
    return input;
}
