import { __, _n, sprintf } from '../../../shared/i18n/wordpress.ts';
import { formatList } from '../../../shared/i18n/locale.ts';
import type {
    ContactAudience,
    ContactLabel,
    ContactPeople,
    ContactWhoCanSee,
} from '../../../api/groupContacts.ts';

export const EMPTY_AUDIENCE: ContactAudience = { roles: [], users: [] };

export function personName(people: ContactPeople, id: number, currentUserId = 0): string {
    if (currentUserId > 0 && id === currentUserId) return __('you', 'iarf-network');
    const person = people[String(id)];
    if (!person) return __('a former member', 'iarf-network');
    return person.name;
}

export function isEmptyAudience(audience: ContactAudience | null | undefined): boolean {
    return !audience || (audience.roles.length === 0 && audience.users.length === 0);
}

/** The roles and names an audience admits, as a list a sentence can carry. */
export function audienceParts(
    audience: ContactAudience,
    people: ContactPeople,
    currentUserId = 0,
): string[] {
    const parts: string[] = [];
    if (audience.roles.includes('members'))
        parts.push(__('all members who can see contacts', 'iarf-network'));
    if (audience.roles.includes('moderators'))
        parts.push(__('the moderators and admins', 'iarf-network'));
    for (const id of audience.users) parts.push(personName(people, id, currentUserId));
    return parts;
}

export function describeAudience(
    audience: ContactAudience | null | undefined,
    people: ContactPeople,
): string {
    // The frames that receive this already say "only" where it matters.
    if (isEmptyAudience(audience)) return __('the managers', 'iarf-network');
    return formatList(audienceParts(audience as ContactAudience, people));
}

/**
 * The plain sentences under "Who can see this", in the order the server applies them: the group,
 * the record's level, each restricting label, the record's own limit, then who always sees
 * everything. A group open to all its members is not mentioned when a label or the record's own
 * limit narrows it: first in the list, "everyone" would read as the answer.
 */
export function whoCanSeeSentences(
    who: ContactWhoCanSee,
    people: ContactPeople,
    levelLines: string[] = [],
): string[] {
    const sentences: string[] = [];
    const narrowed = who.labels.length > 0 || !!who.record;
    if (who.group.roles.includes('members')) {
        if (!narrowed)
            sentences.push(__('Everyone in this group who can see contacts.', 'iarf-network'));
    } else {
        sentences.push(
            sprintf(
                /* translators: %s: a list of roles and member names, e.g. "the moderators and admins, Amir and Jo". */
                __('In this group, contacts are open to %s.', 'iarf-network'),
                describeAudience(who.group, people),
            ),
        );
    }
    sentences.push(...levelLines);
    if (who.labels.length > 1) {
        // One sentence, so that each label reads as a condition on the same people.
        sentences.push(
            sprintf(
                /* translators: %s: a list of labels, each with the people allowed for it, e.g. "'Confidential' (Amir and Jo) and 'Restricted' (the moderators and admins)". */
                __('Only people allowed for each of these labels: %s.', 'iarf-network'),
                formatList(
                    who.labels.map((label) =>
                        sprintf(
                            /* translators: 1: a label name, 2: a list of roles and member names. */
                            __("'%1$s' (%2$s)", 'iarf-network'),
                            label.label,
                            describeAudience(label, people),
                        ),
                    ),
                ),
            ),
        );
    } else {
        for (const label of who.labels) {
            sentences.push(
                sprintf(
                    /* translators: 1: a label name, 2: a list of roles and member names. */
                    __("Only people allowed for the label '%1$s': %2$s.", 'iarf-network'),
                    label.label,
                    describeAudience(label, people),
                ),
            );
        }
    }
    if (who.record) {
        sentences.push(
            sprintf(
                /* translators: %s: a list of roles and member names. */
                __('And only: %s.', 'iarf-network'),
                describeAudience(who.record, people),
            ),
        );
    }
    sentences.push(
        __(
            'Group admins and contacts managers always see everything, and so can site administrators.',
            'iarf-network',
        ),
    );
    if (who.kept_from_external)
        sentences.push(__('Kept from agents and connected apps.', 'iarf-network'));
    if (who.include_inherited)
        sentences.push(
            __('Members who belong through a parent group count as members here.', 'iarf-network'),
        );
    return sentences;
}

/** The live line under an audience picker: what the current choice means, in one sentence. */
export function describeAudienceChoice(
    audience: ContactAudience,
    people: ContactPeople,
    currentUserId: number,
    action: 'see' | 'edit' = 'see',
): string {
    if (audience.roles.includes('members')) {
        return action === 'see'
            ? __('Everyone who can see contacts will see this.', 'iarf-network')
            : __('Everyone who can add and edit contacts can edit this.', 'iarf-network');
    }
    const names: string[] = [];
    if (audience.roles.includes('moderators')) names.push(__('the moderators', 'iarf-network'));
    const users = [...audience.users].sort((a, b) =>
        a === currentUserId ? -1 : b === currentUserId ? 1 : 0,
    );
    for (const id of users) names.push(personName(people, id, currentUserId));
    if (names.length === 0) {
        return action === 'see'
            ? __("Only the group's admins and managers will see this.", 'iarf-network')
            : __("Only the group's admins and managers can edit this.", 'iarf-network');
    }
    const list = formatList([...names, __("the group's admins and managers", 'iarf-network')]);
    return action === 'see'
        ? sprintf(
              /* translators: %s: a list of people ending with the group's admins and managers. */
              __('Only %s will see this.', 'iarf-network'),
              list,
          )
        : sprintf(
              /* translators: %s: a list of people ending with the group's admins and managers. */
              __('Only %s can edit this.', 'iarf-network'),
              list,
          );
}

/** Whether a new limit lets in anyone the old one kept out (lifting a limit always does). */
export function widensAudience(
    previous: ContactAudience | null | undefined,
    next: ContactAudience | null | undefined,
): boolean {
    if (!previous) return false;
    if (!next) return true;
    if (previous.roles.includes('members')) return false;
    if (next.roles.some((role) => !previous.roles.includes(role))) return true;
    return next.users.some((id) => !previous.users.includes(id));
}

export const widenWarning = () =>
    __('People who gain access will also see this contact’s history.', 'iarf-network');

/** The starting point for a new limit: someone who is not a manager must stay inside it. */
export const startingAudience = (currentUserId: number): ContactAudience => ({
    roles: [],
    users: currentUserId > 0 ? [currentUserId] : [],
});

/**
 * What a restricting label's lock says. A label can limit who sees, who edits,
 * or only keep its contacts from agents; the lock names the first that holds.
 */
export function labelLockText(label: Pick<ContactLabel, 'view' | 'edit'>): string {
    if (label.view) return __('This label limits who can see', 'iarf-network');
    if (label.edit) return __('This label limits who can edit', 'iarf-network');
    return __('Kept from agents and connected apps', 'iarf-network');
}

/**
 * What deleting a label does to the contacts that carry it: the number of
 * contacts, then each release the label holds (sight, editing, agents).
 */
export function labelDeletionText(
    label: Pick<ContactLabel, 'view' | 'edit' | 'kept_from_external' | 'rank' | 'count'>,
): string {
    const sentences = [
        label.count > 0
            ? sprintf(
                  /* translators: %d: the number of contacts that have the label. */
                  _n(
                      '%d contact has this label.',
                      '%d contacts have this label.',
                      label.count,
                      'iarf-network',
                  ),
                  label.count,
              )
            : __('No contact has this label.', 'iarf-network'),
    ];
    if (label.view || label.rank > 0)
        sentences.push(
            __(
                'Contacts with this label will be visible to everyone who can see contacts.',
                'iarf-network',
            ),
        );
    if (label.edit)
        sentences.push(
            __(
                'Contacts with this label will be editable by everyone who can see them and may edit contacts.',
                'iarf-network',
            ),
        );
    if (label.kept_from_external)
        sentences.push(
            __(
                'Agents and connected apps will be able to read the contacts with this label and their history entries.',
                'iarf-network',
            ),
        );
    if (sentences.length === 1)
        sentences.push(__('The label is removed from every contact that has it.', 'iarf-network'));
    return sentences.join(' ');
}
