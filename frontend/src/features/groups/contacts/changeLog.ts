import { __ } from '../../../shared/i18n/wordpress.ts';
import type { ContactChange, ContactPeople } from '../../../api/groupContacts.ts';

type Sentences = Partial<Record<string, () => string>>;

const CONTACT: Sentences = {
    create: () => __('Added a contact', 'iarf-network'),
    update: () => __('Edited a contact', 'iarf-network'),
    trash: () => __('Moved a contact to the trash', 'iarf-network'),
    restore: () => __('Restored a contact', 'iarf-network'),
    delete: () => __('Deleted a contact', 'iarf-network'),
    purge: () => __('Deleted a contact for good', 'iarf-network'),
    restrict: () => __('Limited who can see a contact', 'iarf-network'),
    loosen: () => __('Changed who can see a contact', 'iarf-network'),
    link_add: () => __('Added a link to a contact', 'iarf-network'),
    link_remove: () => __('Removed a link from a contact', 'iarf-network'),
    address_refused: () => __('Refused an address', 'iarf-network'),
    erase: () => __("Removed an erased person's details", 'iarf-network'),
    erased_by_provider: () =>
        __('Removed details that the official records erased', 'iarf-network'),
    written_through: () => __('Changed the official record too', 'iarf-network'),
    relink: () => __('Linked again to the official records', 'iarf-network'),
    linked: () => __('Linked to a record in the official records', 'iarf-network'),
    linked_by_match: () => __('Linked to an official record by a match', 'iarf-network'),
    proposed: () => __('Proposed to the official records', 'iarf-network'),
    match_ambiguous: () => __('Could not tell which official record this is', 'iarf-network'),
    parent_cycle: () => __('Refused an organisation parent that would make a loop', 'iarf-network'),
    official_undone: () => __('Undid a change from the official records', 'iarf-network'),
    official_ended: () => __('Left the group when official status ended', 'iarf-network'),
    left_scope: () => __('Left the group because its source no longer includes it', 'iarf-network'),
    left_scope_suppressed: () =>
        __('Left the group, and its address stays kept out', 'iarf-network'),
};

const ENTRY: Sentences = {
    create: () => __("Added to a contact's history", 'iarf-network'),
    update: () => __('Edited a history entry', 'iarf-network'),
    delete: () => __('Deleted a history entry', 'iarf-network'),
    restrict: () => __('Limited who can see a history entry', 'iarf-network'),
    loosen: () => __('Changed who can see a history entry', 'iarf-network'),
    link_add: () => __('Added a link to a history entry', 'iarf-network'),
    link_remove: () => __('Removed a link from a history entry', 'iarf-network'),
    restore: () => __('Restored a history entry', 'iarf-network'),
};

const LABEL: Sentences = {
    create: () => __('Added a label', 'iarf-network'),
    update: () => __('Changed a label', 'iarf-network'),
    delete: () => __('Deleted a label', 'iarf-network'),
    restrict: () => __('Limited who can see contacts with a label', 'iarf-network'),
    loosen: () => __('Changed who can see contacts with a label', 'iarf-network'),
};

const SETTINGS: Sentences = {
    update: () => __('Changed the contacts settings', 'iarf-network'),
    access_cleared: () => __('Removed people who left from the contacts settings', 'iarf-network'),
    member_cleared: () => __('Tidied up after a member left', 'iarf-network'),
    edit: () => __('Accepted the statement', 'iarf-network'),
    official_set: () => __('Made the group official', 'iarf-network'),
    official_changed: () => __('Changed the official records of the group', 'iarf-network'),
    official_ended: () => __('Ended official status', 'iarf-network'),
    sharing_include: () => __('Included a record in the group', 'iarf-network'),
    sharing_exclude: () => __('Kept a record out of the group', 'iarf-network'),
    sharing_request: () => __('Asked to include a record', 'iarf-network'),
    sharing_removed: () => __('Removed a record from the group', 'iarf-network'),
    sharing_kept: () => __('Kept a steward’s record in the group', 'iarf-network'),
    request_approved: () => __('Approved a request to include a record', 'iarf-network'),
    request_declined: () => __('Declined a request to include a record', 'iarf-network'),
    request_withdrawn: () => __('Withdrew a request to include a record', 'iarf-network'),
};

const BY_TYPE: Record<ContactChange['object_type'], Sentences> = {
    contact: CONTACT,
    entry: ENTRY,
    label: LABEL,
    settings: SETTINGS,
};

/** What happened, as a short sentence; anything the screen does not know reads as a plain change. */
export function changeSentence(
    change: Pick<ContactChange, 'object_type' | 'action'> &
        Partial<Pick<ContactChange, 'changed_fields'>>,
): string {
    if (change.object_type === 'settings' && change.changed_fields?.includes('statement_accepted'))
        return __('Accepted the statement', 'iarf-network');
    const sentence = BY_TYPE[change.object_type]?.[change.action];
    return sentence ? sentence() : __('Changed something', 'iarf-network');
}

export function changeAuthor(
    change: Pick<ContactChange, 'via' | 'user_id'>,
    people: ContactPeople,
) {
    if (change.via === 'system' || change.user_id <= 0) return __('The system', 'iarf-network');
    return people[String(change.user_id)]?.name || __('Someone who has left', 'iarf-network');
}

export function changeChannel(via: ContactChange['via']): string {
    switch (via) {
        case 'app':
            return __('In the app', 'iarf-network');
        case 'agent':
            return __('By an agent', 'iarf-network');
        case 'api':
            return __('Through a connected app', 'iarf-network');
        case 'system':
            return __('Automatically', 'iarf-network');
        default:
            return String(via);
    }
}

const FIELDS: Partial<Record<string, () => string>> = {
    kind: () => __('Person or organisation', 'iarf-network'),
    new_organisation: () => __('New organisation', 'iarf-network'),
    view_audience: () => __('Who can see', 'iarf-network'),
    edit_audience: () => __('Who can edit', 'iarf-network'),
    manage_audience: () => __('Who manages', 'iarf-network'),
    view_restricted: () => __('Whether it limits who can see', 'iarf-network'),
    edit_restricted: () => __('Whether it limits who can edit', 'iarf-network'),
    provider: () => __('Source of official records', 'iarf-network'),
    scopes: () => __('Categories', 'iarf-network'),
    stewards: () => __('Stewards', 'iarf-network'),
    stewards_share_admin_only: () =>
        __('Whether stewards may share members’ and individuals’ records', 'iarf-network'),
    display_name: () => __('Name', 'iarf-network'),
    sort_name: () => __('Sort as', 'iarf-network'),
    stage: () => __('Stage', 'iarf-network'),
    parent_id: () => __('Part of', 'iarf-network'),
    location: () => __('Location', 'iarf-network'),
    country: () => __('Country', 'iarf-network'),
    website: () => __('Website', 'iarf-network'),
    emails: () => __('Email addresses', 'iarf-network'),
    phones: () => __('Phone numbers', 'iarf-network'),
    web_profiles: () => __('Web profiles', 'iarf-network'),
    languages: () => __('Languages', 'iarf-network'),
    contact_guidance: () => __('How to contact them', 'iarf-network'),
    notes: () => __('Notes', 'iarf-network'),
    sources: () => __('Sources', 'iarf-network'),
    verified_month: () => __('Details last checked', 'iarf-network'),
    known_by: () => __('Known by', 'iarf-network'),
    lead_user_id: () => __('Lead', 'iarf-network'),
    next_step: () => __('Next step', 'iarf-network'),
    next_step_due: () => __('Follow-up date', 'iarf-network'),
    labels: () => __('Labels', 'iarf-network'),
    affiliations: () => __('Organisations and people', 'iarf-network'),
    restrictions: () => __('Who can see or edit', 'iarf-network'),
    view: () => __('Who can see', 'iarf-network'),
    edit: () => __('Who can edit', 'iarf-network'),
    occurred_on: () => __('Date', 'iarf-network'),
    summary: () => __('Summary', 'iarf-network'),
    participants: () => __('With', 'iarf-network'),
    restricted: () => __('Who can see', 'iarf-network'),
    label: () => __('Name', 'iarf-network'),
    kept_from_external: () => __('Kept from agents and connected apps', 'iarf-network'),
    default_person: () => __('Applied to new people', 'iarf-network'),
    default_organisation: () => __('Applied to new organisations', 'iarf-network'),
    links: () => __('Links', 'iarf-network'),
    deleted_at: () => __('Removed', 'iarf-network'),
    objected: () => __('Never record again', 'iarf-network'),
    audiences: () => __('Who can see, add and manage', 'iarf-network'),
    restrict_by: () => __('Who may limit a contact', 'iarf-network'),
    entry_editing: () => __('Who may edit a history entry', 'iarf-network'),
    include_inherited: () => __('Members through a parent group', 'iarf-network'),
    api_access: () => __('Agents and connected apps', 'iarf-network'),
    calendar: () => __('Calendar', 'iarf-network'),
    guidance: () => __('Guidance for contributors', 'iarf-network'),
    rank: () => __('Sensitivity level', 'iarf-network'),
    level: () => __('Sensitivity', 'iarf-network'),
    label_id: () => __('Sensitivity', 'iarf-network'),
    api_full_until: () => __('How long agents may do everything', 'iarf-network'),
    statement: () => __('Statement', 'iarf-network'),
    statement_required: () => __('Statement required', 'iarf-network'),
    statement_version: () => __('Statement version', 'iarf-network'),
    statement_accepted: () => __('Statement accepted', 'iarf-network'),
};

/** A human name for a stored field; unknown names are shown as they are. */
export function fieldLabel(field: string): string {
    const label = FIELDS[field];
    return label ? label() : field;
}
