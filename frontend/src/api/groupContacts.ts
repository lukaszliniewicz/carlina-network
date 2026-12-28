import client from './client';

/** A group's private directory of outside people and organisations. */

export type ContactKind = 'person' | 'organisation';
export type ContactEntryKind = 'meeting' | 'call' | 'email' | 'message' | 'event' | 'note';
export type ContactOrigin = 'app' | 'agent' | 'api';
/** How far agents and connected apps may act for their member in this group. */
export type ContactApiAccess = 'off' | 'read' | 'read_write' | 'full';
/** How long "everything the member may do" lasts once switched on. */
export type ContactFullFor = 'hour' | 'day' | 'always';
/** The change log's channel filter; `external` is agents and connected apps together. */
export type ContactChangeVia = ContactOrigin | 'system' | 'external';

/** A sensitivity level: a ranked label, as the group named it. Null where one is expected means General. */
export interface ContactLevel {
    id: number;
    name: string;
    rank: number;
}

/** Roles and named members admitted to something. */
export interface ContactAudience {
    roles: Array<'members' | 'moderators'>;
    users: number[];
}

export interface ContactPerson {
    id: number;
    name: string;
    /** False for someone who has left the group: shown as a former member. */
    member: boolean;
}

export type ContactPeople = Record<string, ContactPerson>;

export interface ContactRights {
    view: boolean;
    edit: boolean;
    manage: boolean;
    loosen: boolean;
    add_restrictions: boolean;
    settings: boolean;
    via: ContactOrigin;
    /** A steward of this official group or a site administrator, in the app. */
    steward?: boolean;
}

export interface ContactRef {
    id: number;
    display_name: string;
}

export interface ContactSummary {
    id: number;
    kind: ContactKind;
    display_name: string;
    sort_name: string;
    stage: string;
    affiliation: { organisation: ContactRef; role_title: string } | null;
    primary_email: string;
    labels: number[];
    lead_user_id: number | null;
    next_step_due: string | null;
    restricted: boolean;
    level: ContactLevel | null;
    updated_at: string;
    deleted_at: string | null;
    /** How the record relates to an official source; null when it never did. */
    official?: ContactOfficialStatus | null;
}

export interface ContactEmail {
    email: string;
    label: string;
    is_primary: boolean;
}

export interface ContactPhone {
    number: string;
    label: string;
}

export interface ContactWebProfile {
    url: string;
    label: string;
}

export interface ContactAffiliation {
    id: number;
    person: ContactRef;
    organisation: ContactRef;
    role_title: string;
    is_current: boolean;
    note: string;
    /** 'provider' when the official source owns it: shown, never edited in the group. */
    source?: '' | 'provider';
}

export interface ContactWhoCanSee {
    group: ContactAudience;
    labels: Array<{ id: number; label: string } & ContactAudience>;
    record: ContactAudience | null;
    managers: ContactAudience;
    always: string[];
    kept_from_external: boolean;
    include_inherited: boolean;
}

export interface ContactLink {
    id: number;
    owner_type: 'contact' | 'entry';
    owner_id: number;
    target_type: 'url' | 'meeting';
    label: string;
    url: string | null;
    title: string | null;
    available: boolean;
}

/** linked: kept in step; departed: left the official source, in the trash; remembered: restored as the group's own. */
export type ContactOfficialStatus = 'linked' | 'departed' | 'remembered';

/** How a record relates to an official source, when it does. */
export interface ContactOfficial {
    badge: string;
    status: ContactOfficialStatus;
    /** Labels of the scopes that brought it into the group. */
    scopes: string[];
    /** Field names the source owns while linked; read-only in the group. */
    owned: string[];
    /** A link to the record in the source, for people who may open it there; otherwise ''. */
    url: string;
    /** Whether only site administrators may share or change it; null while not yet known. */
    admin_only?: boolean | null;
    /** Owned fields the reader may change here, which are saved in the source too. */
    writable?: string[];
    /** Whether the reader may remove it from the group (keep it out). */
    can_remove?: boolean;
}

export interface ContactRecord extends Omit<
    ContactSummary,
    'affiliation' | 'primary_email' | 'official'
> {
    group_id: number;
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
    next_step: string;
    affiliations: ContactAffiliation[];
    restrictions: { view: ContactAudience | null; edit: ContactAudience | null };
    who_can_see: ContactWhoCanSee;
    can: { edit: boolean; restrict: boolean; loosen: boolean };
    revision: number;
    created_by: number;
    created_at: string;
    updated_by: number;
    deleted_by: number | null;
    links: ContactLink[];
    people: ContactPeople;
    official: ContactOfficial | null;
}

export interface ContactStage {
    id: string;
    label: string;
}

export interface ContactListResponse {
    items: ContactSummary[];
    total: number;
    page: number;
    per_page: number;
    has_more: boolean;
    people: ContactPeople;
    rights: ContactRights;
    /** The group's own rules for contributors, in its own words. */
    guidance: string;
    stages: ContactStage[];
    entry_kinds: ContactEntryKind[];
    options: {
        restrict_by: 'editors' | 'managers';
        entry_editing: 'authors' | 'editors';
        include_inherited: boolean;
        /** Whether this site can remember erased addresses, which "never record again" needs. */
        suppression: boolean;
    };
    /** Managers only: changes made by agents and connected apps in the last seven days. */
    agent_changes_7d?: number;
    /** Set when the group is official: where its official records come from. */
    official?: ContactListOfficial | null;
}

export interface ContactListOfficial {
    provider_name: string;
    badge: string;
    /** Whether the source accepts changes and new records from the group. */
    writable: boolean;
}

export interface ContactListFilters {
    kind?: ContactKind;
    stage?: string;
    label?: number;
    lead?: number;
    language?: string;
    due?: boolean;
    trash?: boolean;
    sort?: 'name' | 'updated' | 'due';
    page?: number;
    per_page?: number;
}

export interface ContactAffiliationInput {
    id?: number;
    organisation_id?: number;
    person_id?: number;
    role_title?: string;
    is_current?: boolean;
    note?: string;
}

export interface ContactInput {
    kind?: ContactKind;
    display_name?: string;
    sort_name?: string;
    stage?: string;
    parent_id?: number | null;
    location?: string;
    country?: string;
    website?: string;
    emails?: ContactEmail[];
    phones?: ContactPhone[];
    web_profiles?: ContactWebProfile[];
    languages?: string[];
    contact_guidance?: string;
    notes?: string;
    sources?: string;
    verified_month?: string;
    known_by?: number[];
    lead_user_id?: number | null;
    next_step?: string;
    next_step_due?: string | null;
    labels?: number[];
    affiliations?: ContactAffiliationInput[];
    restrictions?: { view?: ContactAudience | null; edit?: ContactAudience | null };
}

export interface ContactEntryInput {
    occurred_on?: string;
    kind?: ContactEntryKind;
    summary?: string;
    participants?: number[];
    restricted?: ContactAudience | null;
    /** A ranked label id, or null for the record's own level. */
    level?: number | null;
}

export interface ContactCreateInput extends ContactInput {
    /** People only: creates the organisation too, on purpose, and the affiliation to it. */
    new_organisation?: { display_name: string };
    /** Quick add: the first history entry, saved with the record. */
    first_entry?: Pick<ContactEntryInput, 'occurred_on' | 'kind' | 'summary'>;
}

export interface ContactCreateResponse {
    id: number;
    revision: number;
    /** False when the group restricts new records and the creator is outside that audience. */
    visible: boolean;
    record: ContactRecord | null;
    notice: string | null;
    organisation_id?: number;
    replayed?: boolean;
}

export interface ContactMatches {
    matches: ContactSummary[];
    /** An address given cannot be added here. The server never says why. */
    unavailable: boolean;
}

export interface ContactEntry {
    id: number;
    contact_id: number;
    occurred_on: string;
    kind: ContactEntryKind;
    summary: string;
    participants: number[];
    restricted: ContactAudience | null;
    level: ContactLevel | null;
    links: ContactLink[];
    can: { edit: boolean };
    revision: number;
    created_by: number;
    created_at: string;
    updated_by: number;
    updated_at: string;
}

export interface ContactEntryList {
    items: ContactEntry[];
    total: number;
    page: number;
    per_page: number;
    has_more: boolean;
    people: ContactPeople;
}

export interface ContactLinkInput {
    target_type: 'url' | 'meeting';
    target_ref: string;
    label?: string;
    entry_id?: number;
}

export interface ContactLabel {
    id: number;
    label: string;
    /** 1 to 4 for a sensitivity level, 0 for an ordinary label. */
    rank: number;
    view: ContactAudience | null;
    edit: ContactAudience | null;
    kept_from_external: boolean;
    default_person: boolean;
    default_organisation: boolean;
    restricting: boolean;
    count: number;
    revision: number;
}

export interface ContactLabelList {
    items: ContactLabel[];
    people: ContactPeople;
}

export interface ContactLabelRules {
    label?: string;
    rank?: number;
    view?: ContactAudience | null;
    edit?: ContactAudience | null;
    kept_from_external?: boolean;
    default_person?: boolean;
    default_organisation?: boolean;
}

/** A new label: the name alone for editors; any rule takes a manager. */
export interface ContactLabelCreateInput extends ContactLabelRules {
    label: string;
}

export interface ContactChange {
    id: number;
    object_type: 'contact' | 'entry' | 'label' | 'settings';
    object_id: number | null;
    object_name: string | null;
    action: string;
    changed_fields: string[];
    via: ContactOrigin | 'system';
    user_id: number;
    created_at: string;
}

export interface ContactChangeList {
    items: ContactChange[];
    total: number;
    page: number;
    per_page: number;
    has_more: boolean;
    people: ContactPeople;
}

export interface ContactSettingsMember {
    id: number;
    name: string;
    role: 'admin' | 'mod' | 'member';
    inherited: boolean;
}

export interface ContactSettings {
    /** 0 for a group that has never saved its settings. */
    revision: number;
    configured: boolean;
    restrict_by: 'editors' | 'managers';
    entry_editing: 'authors' | 'editors';
    include_inherited: boolean;
    api_access: ContactApiAccess;
    /** ISO 8601 UTC; null with `full` means until switched off. */
    api_full_until: string | null;
    /** `read_write` once a limited `full` has run out. */
    api_access_effective: ContactApiAccess;
    calendar: 'off' | 'neutral';
    guidance: string;
    /** Plain text members may be asked to accept before they see contacts. */
    statement: string;
    statement_required: boolean;
    /** 0 while it has never been required. */
    statement_version: number;
    audiences: { view: ContactAudience; edit: ContactAudience; manage: ContactAudience };
    members: ContactSettingsMember[];
    suppression: { enabled: boolean; available: boolean };
    warnings: Array<{ code: string; message: string }>;
    people: ContactPeople;
    /** Set when a site administrator has made the group official. */
    official?: {
        provider_name: string;
        badge: string;
        scopes: string[];
        stewards: Array<{ id: number; name: string }>;
    } | null;
}

export type ContactSettingsInput = Partial<
    Pick<
        ContactSettings,
        | 'restrict_by'
        | 'entry_editing'
        | 'include_inherited'
        | 'api_access'
        | 'calendar'
        | 'guidance'
        | 'statement'
        | 'statement_required'
    >
> & {
    audiences?: Partial<ContactSettings['audiences']>;
    /** Required whenever the body sets `api_access` to `full`. */
    api_full_for?: ContactFullFor;
    statement_ask_again?: boolean;
};

/** One current member in the access table. A rank of null means they cannot open contacts. */
export interface ContactAccessMember {
    user_id: number;
    name: string;
    role: 'admin' | 'mod' | 'member';
    manager: boolean;
    /** 0 = General only; n = every level up to rank n. */
    view_rank: number | null;
    edit_rank: number | null;
    statement_accepted_at: string | null;
    statement_current: boolean;
}

export interface ContactAccess {
    levels: Array<{ id: number; rank: number; name: string }>;
    statement_required: boolean;
    statement_version: number;
    members: ContactAccessMember[];
    /** At most 500 members are listed. */
    truncated: boolean;
}

export interface ContactAcknowledgement {
    accepted_version: number;
    accepted_at: string;
}

const base = (groupId: number) => `iarf/v1/groups/${groupId}`;

export const getContacts = (
    groupId: number,
    filters: ContactListFilters = {},
): Promise<ContactListResponse> =>
    client
        .get<ContactListResponse>(`${base(groupId)}/contacts`, { params: filters })
        .then((res) => res.data);

/** Free text travels in the body, so names stay out of address bars and request logs. */
export const searchContacts = (
    groupId: number,
    search: string,
    filters: ContactListFilters = {},
): Promise<ContactListResponse> =>
    client
        .post<ContactListResponse>(`${base(groupId)}/contacts/search`, { ...filters, search })
        .then((res) => res.data);

export const findContactMatches = (
    groupId: number,
    input: { name?: string; emails?: string[] },
): Promise<ContactMatches> =>
    client.post<ContactMatches>(`${base(groupId)}/contacts/matches`, input).then((res) => res.data);

export const getContact = (groupId: number, contactId: number): Promise<ContactRecord> =>
    client.get<ContactRecord>(`${base(groupId)}/contacts/${contactId}`).then((res) => res.data);

/** The key must stay the same across retries of one submission, so the caller owns it. */
export const createContact = (
    groupId: number,
    input: ContactCreateInput,
    idempotencyKey: string,
): Promise<ContactCreateResponse> =>
    client
        .post<ContactCreateResponse>(`${base(groupId)}/contacts`, input, {
            headers: { 'Idempotency-Key': idempotencyKey },
        })
        .then((res) => res.data);

export const updateContact = (
    groupId: number,
    contactId: number,
    expectedRevision: number,
    changes: ContactInput,
): Promise<ContactRecord> =>
    client
        .patch<ContactRecord>(`${base(groupId)}/contacts/${contactId}`, {
            ...changes,
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

export const deleteContact = (
    groupId: number,
    contactId: number,
    expectedRevision: number,
    neverRecordAgain = false,
    permanent = false,
): Promise<{ id: number; deleted: true; revision?: number; purged?: boolean }> =>
    client
        .delete(`${base(groupId)}/contacts/${contactId}`, {
            data: {
                expected_revision: expectedRevision,
                never_record_again: neverRecordAgain,
                permanent,
            },
        })
        .then((res) => res.data);

/** A record that left an official source comes back as the group's own, with a `notice` saying so. */
export const restoreContact = (
    groupId: number,
    contactId: number,
): Promise<ContactRecord & { notice?: string }> =>
    client
        .post<ContactRecord & { notice?: string }>(`${base(groupId)}/contacts/${contactId}/restore`)
        .then((res) => res.data);

export const getContactEntries = (
    groupId: number,
    contactId: number,
    page = 1,
): Promise<ContactEntryList> =>
    client
        .get<ContactEntryList>(`${base(groupId)}/contacts/${contactId}/entries`, {
            params: { page },
        })
        .then((res) => res.data);

export const createContactEntry = (
    groupId: number,
    contactId: number,
    input: ContactEntryInput,
    idempotencyKey: string,
): Promise<ContactEntry> =>
    client
        .post<ContactEntry>(`${base(groupId)}/contacts/${contactId}/entries`, input, {
            headers: { 'Idempotency-Key': idempotencyKey },
        })
        .then((res) => res.data);

export const updateContactEntry = (
    groupId: number,
    entryId: number,
    expectedRevision: number,
    changes: ContactEntryInput,
): Promise<ContactEntry> =>
    client
        .patch<ContactEntry>(`${base(groupId)}/contact-entries/${entryId}`, {
            ...changes,
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

export const deleteContactEntry = (
    groupId: number,
    entryId: number,
    expectedRevision: number,
): Promise<{ id: number; deleted: true; revision: number }> =>
    client
        .delete(`${base(groupId)}/contact-entries/${entryId}`, {
            data: { expected_revision: expectedRevision },
        })
        .then((res) => res.data);

/** Brings back an entry deleted above, with the revision the delete reply gave. */
export const restoreContactEntry = (
    groupId: number,
    entryId: number,
    expectedRevision: number,
): Promise<ContactEntry> =>
    client
        .post<ContactEntry>(`${base(groupId)}/contact-entries/${entryId}/restore`, {
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

export const createContactLink = (
    groupId: number,
    contactId: number,
    input: ContactLinkInput,
): Promise<ContactLink> =>
    client
        .post<ContactLink>(`${base(groupId)}/contacts/${contactId}/links`, input)
        .then((res) => res.data);

export const deleteContactLink = (
    groupId: number,
    linkId: number,
): Promise<{ id: number; deleted: true }> =>
    client.delete(`${base(groupId)}/contact-links/${linkId}`).then((res) => res.data);

export const getContactLabels = (groupId: number): Promise<ContactLabelList> =>
    client.get<ContactLabelList>(`${base(groupId)}/contact-labels`).then((res) => res.data);

export const createContactLabel = (
    groupId: number,
    input: ContactLabelCreateInput,
): Promise<ContactLabel> =>
    client.post<ContactLabel>(`${base(groupId)}/contact-labels`, input).then((res) => res.data);

export const updateContactLabel = (
    groupId: number,
    labelId: number,
    expectedRevision: number,
    rules: ContactLabelRules,
): Promise<ContactLabel> =>
    client
        .patch<ContactLabel>(`${base(groupId)}/contact-labels/${labelId}`, {
            ...rules,
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

export const deleteContactLabel = (
    groupId: number,
    labelId: number,
    expectedRevision: number,
): Promise<{ id: number; deleted: true }> =>
    client
        .delete(`${base(groupId)}/contact-labels/${labelId}`, {
            data: { expected_revision: expectedRevision },
        })
        .then((res) => res.data);

export const getContactChanges = (
    groupId: number,
    page = 1,
    via?: ContactChangeVia,
): Promise<ContactChangeList> =>
    client
        .get<ContactChangeList>(`${base(groupId)}/contact-changes`, {
            params: via ? { page, via } : { page },
        })
        .then((res) => res.data);

export const getContactSettings = (groupId: number): Promise<ContactSettings> =>
    client.get<ContactSettings>(`${base(groupId)}/contacts/settings`).then((res) => res.data);

export const updateContactSettings = (
    groupId: number,
    expectedRevision: number,
    changes: ContactSettingsInput,
): Promise<ContactSettings> =>
    client
        .patch<ContactSettings>(`${base(groupId)}/contacts/settings`, {
            ...changes,
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

/** Group admins: who can open contacts, to which level, and who has accepted the statement. */
export const getContactAccess = (groupId: number): Promise<ContactAccess> =>
    client.get<ContactAccess>(`${base(groupId)}/contacts/access`).then((res) => res.data);

/** The member accepts the statement version they were shown; a newer one answers 409. */
export const acceptContactStatement = (
    groupId: number,
    version: number,
): Promise<ContactAcknowledgement> =>
    client
        .post<ContactAcknowledgement>(`${base(groupId)}/contacts/acknowledgement`, { version })
        .then((res) => res.data);

/** Where the suppression key comes from: the dedicated constant, the site's salts, or nowhere. */
export type ContactsKeySource = 'dedicated' | 'derived' | 'missing';

export interface ContactsSiteGroup {
    id: number;
    name: string;
    slug: string;
    enabled: boolean;
    records: number;
    trashed: number;
    admins: Array<{ id: number; name: string }>;
    // The figures below are left out while the contacts tables are not up to date.
    /** Members who may open contacts. */
    viewers?: number;
    /** Records per sensitivity level, rank ascending; records without one are `general_records`. */
    levels?: Array<{ rank: number; name: string; records: number }>;
    general_records?: number;
    api_access?: ContactApiAccess;
    api_full_until?: string | null;
    statement_required?: boolean;
    official?: { provider: string; status: string; due: boolean; requests?: number } | null;
}

/** Admin > Contacts: the site's switches and usage, for site administrators. */
export interface ContactsSiteSettings {
    revision: number;
    available: boolean;
    /** False while the contacts tables lack what this version needs; groups' contacts are off. */
    schema_current: boolean;
    /** What the tables lack, by name, while `schema_current` is false. */
    schema_missing: string[];
    suppression: {
        enabled: boolean;
        available: boolean;
        key: ContactsKeySource;
        dedicated_key_rejected: boolean;
        kept_out: { site: number; groups: number };
    };
    groups: ContactsSiteGroup[];
    totals: { groups_enabled: number; records: number; trashed: number };
    updated_by: { id: number; name: string } | null;
    updated_at: string | null;
    /** Whether administrators' agents may also change what official groups hold. */
    agents_site_routes?: boolean;
    /** Sources of official records registered on the site. */
    providers?: Array<{ key: string; name: string }>;
}

export interface ContactsSiteSettingsInput {
    available?: boolean;
    suppression?: boolean;
    agents_site_routes?: boolean;
}

export const getContactsSiteSettings = (): Promise<ContactsSiteSettings> =>
    client.get<ContactsSiteSettings>('iarf/v1/admin/contacts/settings').then((res) => res.data);

export const updateContactsSiteSettings = (
    expectedRevision: number,
    changes: ContactsSiteSettingsInput,
): Promise<ContactsSiteSettings> =>
    client
        .patch<ContactsSiteSettings>('iarf/v1/admin/contacts/settings', {
            ...changes,
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

// --- Official groups (Admin > Contacts, site administrators) ------------------

export interface ContactProviderScope {
    id: string;
    label: string;
    description: string;
}

export interface ContactProvider {
    key: string;
    name: string;
    badge: string;
    scopes: ContactProviderScope[];
    /** An error code when the source could not be read; '' otherwise. */
    error: string;
}

/** include and exclude change what the group holds; request and declined are stewards' requests. */
export type ContactSharingMode = 'include' | 'exclude' | 'request' | 'declined';

/** A provider record a group includes, keeps out, or a steward asked about. */
export interface ContactSharingRow {
    id: number;
    mode: ContactSharingMode;
    type: string;
    external_id: string;
    display_name: string;
    linked: boolean;
    admin_only?: boolean | null;
    created_by?: { id: number; name: string } | null;
    created_at?: string | null;
    decided_by?: { id: number; name: string } | null;
    decided_at?: string | null;
    /** The group's record of it, when the reader may open it. */
    contact_id?: number | null;
    /** A steward included a members' or individuals' record without asking. */
    steward_shared?: boolean;
    reviewed_by?: { id: number; name: string } | null;
    reviewed_at?: string | null;
    /** In the steward view: whether this reader may remove the row. */
    can_remove?: boolean;
}

export interface ContactProviderHit {
    type: string;
    id: string;
    kind: ContactKind;
    display_name: string;
    organisation_name: string;
    country: string;
    admin_only: boolean;
    emails: string[];
    /** Present when the search named a group. */
    group?: {
        held: boolean;
        sharing: '' | ContactSharingMode;
        sharing_id: number | null;
        contact_id?: number | null;
    };
}

export interface ContactOfficialCondition {
    code: string;
    blocking: boolean;
}

export interface ContactOfficialView {
    group: { id: number; name: string; status: string };
    official: {
        provider: string;
        provider_name: string;
        scopes: Array<{ id: string; label: string; known: boolean }>;
        revision: number;
        /** Stewards may include and keep out members' and individuals' records themselves. */
        stewards_share_admin_only?: boolean;
        official_by: { id: number; name: string } | null;
        official_at: string;
        reconcile: {
            status: string;
            due: boolean;
            reconciled_at: string | null;
            unknown_scopes: string[];
            suppressed: number;
            counts: Partial<
                Record<
                    'held' | 'linked' | 'added' | 'matched' | 'refreshed' | 'returned' | 'departed',
                    number
                >
            >;
        };
    } | null;
    stewards: Array<{ id: number; name: string }>;
    sharing: ContactSharingRow[];
    mirrors: { linked: number; departed: number; remembered: number };
    conditions: ContactOfficialCondition[];
    members: Array<{ id: number; name: string; role: 'admin' | 'mod' | 'member' }>;
}

export interface ContactReconcileResult {
    result: { status: string; remaining: boolean; counts: Record<string, number> };
    view: ContactOfficialView;
}

const officialBase = (groupId: number) => `iarf/v1/admin/contacts/groups/${groupId}`;

export const getContactProviders = (): Promise<ContactProvider[]> =>
    client.get<ContactProvider[]>('iarf/v1/admin/contacts/providers').then((res) => res.data);

export const searchContactProvider = (
    provider: string,
    query: { text: string; kind?: '' | ContactKind; limit?: number; group_id?: number },
): Promise<ContactProviderHit[]> =>
    client
        .post<ContactProviderHit[]>(
            `iarf/v1/admin/contacts/providers/${encodeURIComponent(provider)}/search`,
            query,
        )
        .then((res) => res.data);

export const getOfficialGroup = (groupId: number): Promise<ContactOfficialView> =>
    client.get<ContactOfficialView>(`${officialBase(groupId)}/official`).then((res) => res.data);

/** Make the group official, or change its scopes and stewards. 0 before it is official. */
export const designateOfficialGroup = (
    groupId: number,
    expectedRevision: number,
    designation: {
        provider: string;
        scopes: string[];
        stewards: number[];
        stewards_share_admin_only?: boolean;
    },
): Promise<ContactOfficialView> =>
    client
        .put<ContactOfficialView>(`${officialBase(groupId)}/official`, {
            ...designation,
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

export const endOfficialGroup = (
    groupId: number,
    expectedRevision: number,
): Promise<ContactOfficialView> =>
    client
        .delete<ContactOfficialView>(`${officialBase(groupId)}/official`, {
            data: { expected_revision: expectedRevision },
        })
        .then((res) => res.data);

export const addOfficialSharing = (
    groupId: number,
    ref: { type: string; external_id: string; mode: 'include' | 'exclude' },
): Promise<ContactOfficialView> =>
    client
        .post<ContactOfficialView>(`${officialBase(groupId)}/sharing`, ref)
        .then((res) => res.data);

export const removeOfficialSharing = (
    groupId: number,
    sharingId: number,
): Promise<ContactOfficialView> =>
    client
        .delete<ContactOfficialView>(`${officialBase(groupId)}/sharing/${sharingId}`)
        .then((res) => res.data);

/** Runs one bounded pass now; the rest follows in the background. */
export const runOfficialReconcile = (groupId: number): Promise<ContactReconcileResult> =>
    client
        .post<ContactReconcileResult>(`${officialBase(groupId)}/reconcile`)
        .then((res) => res.data);

/** A steward's answer from a site administrator. */
export const decideOfficialRequest = (
    groupId: number,
    sharingId: number,
    decision: 'approve' | 'decline',
): Promise<ContactOfficialView> =>
    client
        .post<ContactOfficialView>(`${officialBase(groupId)}/sharing/${sharingId}/decision`, {
            decision,
        })
        .then((res) => res.data);

/** Stewards' open requests across every official group, oldest first. */
export interface ContactOfficialRequest {
    id: number;
    group: { id: number; name: string };
    type: string;
    external_id: string;
    display_name: string;
    requested_by: { id: number; name: string } | null;
    requested_at: string | null;
}

export const getOfficialRequests = (): Promise<ContactOfficialRequest[]> =>
    client.get<ContactOfficialRequest[]>('iarf/v1/admin/contacts/requests').then((res) => res.data);

/** A members' or individuals' record a steward included without asking, waiting for a review. */
export interface ContactStewardShared {
    id: number;
    group: { id: number; name: string };
    type: string;
    external_id: string;
    display_name: string;
    shared_by: { id: number; name: string } | null;
    shared_at: string | null;
    contact_id: number | null;
}

export const getStewardShared = (): Promise<ContactStewardShared[]> =>
    client
        .get<{ items: ContactStewardShared[] }>('iarf/v1/admin/contacts/shared')
        .then((res) => res.data.items);

/** A site administrator keeps a record a steward included; removing it is removeOfficialSharing. */
export const keepStewardShared = (
    groupId: number,
    sharingId: number,
): Promise<ContactOfficialView> =>
    client
        .post<ContactOfficialView>(`${officialBase(groupId)}/sharing/${sharingId}/keep`)
        .then((res) => res.data);

/** The fields a source owns, in the order the source lists them. */
export type ContactOfficialField =
    | 'display_name'
    | 'emails'
    | 'phones'
    | 'website'
    | 'web_profiles'
    | 'country'
    | 'languages'
    | 'verified_month';

/** One write to the source through the Network, kept for 90 days. */
export interface ContactOfficialChange {
    id: number;
    /** Null when a site administrator changed the record outside any group. */
    group: { id: number; name: string } | null;
    contact_id: number | null;
    provider: string;
    type: string;
    external_id: string;
    display_name: string;
    fields: ContactOfficialField[];
    before: Partial<Record<ContactOfficialField, unknown>>;
    after: Partial<Record<ContactOfficialField, unknown>>;
    by: { id: number; name: string } | null;
    role: 'site_admin' | 'steward';
    via: ContactOrigin;
    at: string;
    undo_of: number | null;
    undone: { by: { id: number; name: string } | null; at: string } | null;
    can_undo: boolean;
}

export const getOfficialHistory = (query: {
    limit?: number;
    before_id?: number;
    group_id?: number;
}): Promise<{ items: ContactOfficialChange[]; next_before_id: number | null }> =>
    client
        .get<{ items: ContactOfficialChange[]; next_before_id: number | null }>(
            'iarf/v1/admin/contacts/history',
            { params: query },
        )
        .then((res) => res.data);

/**
 * Puts back what a change replaced, unless the record has changed since. `undo` is null when the
 * source already held those values, so there was no change to record.
 */
export const undoOfficialChange = (
    historyId: number,
): Promise<{ undone: ContactOfficialChange; undo: ContactOfficialChange | null }> =>
    client
        .post<{ undone: ContactOfficialChange; undo: ContactOfficialChange | null }>(
            `iarf/v1/admin/contacts/history/${historyId}/undo`,
        )
        .then((res) => res.data);

// --- Stewards, in the group --------------------------------------------------

/** What a steward (or a site administrator in the group) sees of the group's official records. */
export interface ContactStewardView {
    role: 'steward' | 'site_admin';
    provider_name: string;
    badge: string;
    writable: boolean;
    scopes: Array<{ id: string; label: string }>;
    reconcile: { status: string; due: boolean; reconciled_at: string | null };
    counts: { linked: number };
    sharing: ContactSharingRow[];
    /** True for a site administrator, and for a steward of a group that lets stewards share members' and individuals' records. */
    may_share_admin_only?: boolean;
}

const stewardBase = (groupId: number) => `iarf/v1/groups/${groupId}/contacts/official`;

export const getStewardView = (groupId: number): Promise<ContactStewardView> =>
    client.get<ContactStewardView>(stewardBase(groupId)).then((res) => res.data);

export const searchStewardRecords = (
    groupId: number,
    query: { text: string; kind?: '' | ContactKind },
): Promise<ContactProviderHit[]> =>
    client
        .post<ContactProviderHit[]>(`${stewardBase(groupId)}/search`, query)
        .then((res) => res.data);

/** Include, keep out or ask about a record by its reference, or keep out a linked record by its id here. */
export const addStewardSharing = (
    groupId: number,
    body:
        | { type: string; external_id: string; mode: 'include' | 'exclude' | 'request' }
        | { contact_id: number; mode: 'exclude' },
): Promise<ContactStewardView> =>
    client
        .post<ContactStewardView>(`${stewardBase(groupId)}/sharing`, body)
        .then((res) => res.data);

export const removeStewardSharing = (
    groupId: number,
    sharingId: number,
): Promise<ContactStewardView> =>
    client
        .delete<ContactStewardView>(`${stewardBase(groupId)}/sharing/${sharingId}`)
        .then((res) => res.data);

/** Join a group's own record to a record in the source; the source's details win. */
export const linkOfficialRecord = (
    groupId: number,
    contactId: number,
    ref: { type: string; external_id: string },
): Promise<ContactRecord> =>
    client
        .post<ContactRecord>(`iarf/v1/groups/${groupId}/contacts/${contactId}/official/link`, ref)
        .then((res) => res.data);

/** Add a group's own record to the source, in one of the group's categories, and link it. */
export const proposeOfficialRecord = (
    groupId: number,
    contactId: number,
    body: { scope_id: string; confirm_new?: boolean },
): Promise<ContactRecord> =>
    client
        .post<ContactRecord>(
            `iarf/v1/groups/${groupId}/contacts/${contactId}/official/propose`,
            body,
        )
        .then((res) => res.data);
