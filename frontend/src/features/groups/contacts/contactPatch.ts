import type {
    ContactAffiliationInput,
    ContactCreateInput,
    ContactEmail,
    ContactInput,
    ContactKind,
    ContactPhone,
    ContactRecord,
    ContactRef,
    ContactWebProfile,
} from '../../../api/groupContacts.ts';

/** One row of the affiliations editor: the other side is an organisation for a person, and a person for an organisation. */
export interface AffiliationDraft {
    id?: number;
    other: ContactRef | null;
    // A name typed in the picker and not yet picked. The form refuses to save while it is set.
    pending?: string;
    role_title: string;
    is_current: boolean;
    note: string;
}

export interface ContactFormValues {
    kind: ContactKind;
    display_name: string;
    sort_name: string;
    stage: string;
    parent: ContactRef | null;
    location: string;
    country: string;
    website: string;
    emails: ContactEmail[];
    phones: ContactPhone[];
    web_profiles: ContactWebProfile[];
    languages: string[];
    contact_guidance: string;
    notes: string;
    sources: string;
    verified_month: string;
    known_by: number[];
    lead_user_id: number | null;
    next_step: string;
    next_step_due: string;
    /** Ordinary labels only: the sensitivity level is held apart and joins them on the way out. */
    labels: number[];
    /** The ranked label that sets the record's level; null is General. */
    level: number | null;
    affiliations: AffiliationDraft[];
}

export function emptyContactForm(kind: ContactKind = 'person'): ContactFormValues {
    return {
        kind,
        display_name: '',
        sort_name: '',
        stage: '',
        parent: null,
        location: '',
        country: '',
        website: '',
        emails: [],
        phones: [],
        web_profiles: [],
        languages: [],
        contact_guidance: '',
        notes: '',
        sources: '',
        verified_month: '',
        known_by: [],
        lead_user_id: null,
        next_step: '',
        next_step_due: '',
        labels: [],
        level: null,
        affiliations: [],
    };
}

export function recordToForm(record: ContactRecord): ContactFormValues {
    return {
        kind: record.kind,
        display_name: record.display_name,
        sort_name: record.sort_name === record.display_name ? '' : record.sort_name,
        stage: record.stage,
        parent: record.parent,
        location: record.location,
        country: record.country,
        website: record.website,
        emails: record.emails.map((email) => ({ ...email })),
        phones: record.phones.map((phone) => ({ ...phone })),
        web_profiles: record.web_profiles.map((profile) => ({ ...profile })),
        languages: [...record.languages],
        contact_guidance: record.contact_guidance,
        notes: record.notes,
        sources: record.sources,
        verified_month: record.verified_month,
        known_by: [...record.known_by],
        lead_user_id: record.lead_user_id,
        next_step: record.next_step,
        next_step_due: record.next_step_due ?? '',
        labels: record.labels.filter((id) => id !== record.level?.id),
        level: record.level?.id ?? null,
        // The official source's own affiliation is shown, never edited, so it is not in the form.
        affiliations: record.affiliations
            .filter((affiliation) => affiliation.source !== 'provider')
            .map((affiliation) => ({
                id: affiliation.id,
                other: record.kind === 'person' ? affiliation.organisation : affiliation.person,
                role_title: affiliation.role_title,
                is_current: affiliation.is_current,
                note: affiliation.note,
            })),
    };
}

const cleanEmails = (rows: ContactEmail[]): ContactEmail[] => {
    const kept = rows
        .map((row) => ({ ...row, email: row.email.trim(), label: row.label.trim() }))
        .filter((row) => row.email !== '');
    if (kept.length > 0 && !kept.some((row) => row.is_primary))
        kept[0] = { ...kept[0], is_primary: true };
    let primarySeen = false;
    return kept.map((row) => {
        const is_primary = row.is_primary && !primarySeen;
        if (is_primary) primarySeen = true;
        return { ...row, is_primary };
    });
};

const cleanPhones = (rows: ContactPhone[]): ContactPhone[] =>
    rows
        .map((row) => ({ number: row.number.trim(), label: row.label.trim() }))
        .filter((row) => row.number !== '');

const cleanProfiles = (rows: ContactWebProfile[]): ContactWebProfile[] =>
    rows
        .map((row) => ({ url: row.url.trim(), label: row.label.trim() }))
        .filter((row) => row.url !== '');

const affiliationInputs = (
    kind: ContactKind,
    rows: AffiliationDraft[],
): ContactAffiliationInput[] =>
    rows
        .filter((row) => row.other !== null)
        .map((row) => {
            const other = (row.other as ContactRef).id;
            return {
                ...(row.id ? { id: row.id } : {}),
                ...(kind === 'person' ? { organisation_id: other } : { person_id: other }),
                role_title: row.role_title.trim(),
                is_current: row.is_current,
                note: row.note.trim(),
            };
        });

/** The form as the server's input shape, every field present and tidied. */
export function formToInput(
    values: ContactFormValues,
): Required<Omit<ContactInput, 'restrictions' | 'kind'>> & { kind: ContactKind } {
    const name = values.display_name.trim();
    return {
        kind: values.kind,
        display_name: name,
        sort_name: values.sort_name.trim() || name,
        stage: values.stage,
        parent_id: values.kind === 'organisation' ? (values.parent?.id ?? null) : null,
        location: values.location.trim(),
        country: values.country.trim(),
        website: values.website.trim(),
        emails: cleanEmails(values.emails),
        phones: cleanPhones(values.phones),
        web_profiles: cleanProfiles(values.web_profiles),
        languages: values.languages.map((code) => code.trim()).filter(Boolean),
        contact_guidance: values.contact_guidance.trim(),
        notes: values.notes.trim(),
        sources: values.sources.trim(),
        verified_month: values.verified_month,
        known_by: [...values.known_by],
        lead_user_id: values.lead_user_id,
        next_step: values.next_step.trim(),
        next_step_due: values.next_step_due || null,
        labels: [
            ...values.labels.filter((id) => id !== values.level),
            ...(values.level ? [values.level] : []),
        ],
        affiliations: affiliationInputs(values.kind, values.affiliations),
    };
}

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

/**
 * Only what the member changed, so two people editing different fields of one contact do not
 * overwrite each other. The kind is fixed after creation and never sent.
 */
export function buildContactPatch(
    original: ContactFormValues,
    draft: ContactFormValues,
    owned: readonly string[] = [],
): ContactInput {
    const before = formToInput(original);
    const after = formToInput(draft);
    const patch: Record<string, unknown> = {};
    for (const key of Object.keys(after) as Array<keyof typeof after>) {
        if (key === 'kind') continue;
        // Fields an official source owns are never sent; its affiliation is not in the form at all.
        if (key !== 'affiliations' && owned.includes(key)) continue;
        if (!same(before[key], after[key])) patch[key] = after[key];
    }
    return patch as ContactInput;
}

/**
 * A new contact: only the fields the member filled in. The level the group starts new records at
 * is left to the server, which applies it even where the creator may not, so it is never sent.
 */
export function buildContactCreate(
    values: ContactFormValues,
    defaultLevelId: number | null = null,
): ContactCreateInput {
    const full = formToInput({
        ...values,
        level: values.level === defaultLevelId ? null : values.level,
    });
    const input: Record<string, unknown> = { kind: full.kind, display_name: full.display_name };
    const empty = formToInput({
        ...emptyContactForm(values.kind),
        display_name: values.display_name,
    });
    for (const key of Object.keys(full) as Array<keyof typeof full>) {
        if (key === 'kind' || key === 'display_name') continue;
        if (!same(full[key], empty[key])) input[key] = full[key];
    }
    return input as ContactCreateInput;
}
