import { __, _n, _x, sprintf } from '../../../shared/i18n/wordpress.ts';
import type {
    ContactAccess,
    ContactAccessMember,
    ContactApiAccess,
    ContactsSiteGroup,
} from '../../../api/groupContacts.ts';
import { formatList } from '../../../shared/i18n/locale.ts';
import { formatCalendarDate, formatLocalDateTime, isPast } from './contactDates.ts';

/** The agent setting's own name, as the settings screen lists it. */
export function agentAccessName(access: ContactApiAccess): string {
    switch (access) {
        case 'off':
            return __('Off', 'iarf-network');
        case 'read':
            return __('Read only', 'iarf-network');
        case 'read_write':
            return __('Add and edit', 'iarf-network');
        case 'full':
            return __('Everything the member may do', 'iarf-network');
        default:
            return String(access);
    }
}

export type FullAccessState = 'none' | 'until' | 'always' | 'ended';

/**
 * Where "everything the member may do" stands: not on, on until a moment, on for good, or run out.
 * The server's own `api_access_effective` decides when it is given; otherwise the clock does.
 */
export function fullAccessState(
    access: ContactApiAccess,
    until: string | null,
    now: Date = new Date(),
    effective?: ContactApiAccess,
): FullAccessState {
    if (access !== 'full') return 'none';
    if (effective && effective !== 'full') return 'ended';
    if (!until) return 'always';
    return !effective && isPast(until, now) ? 'ended' : 'until';
}

/** One line on the agent setting, for the settings screen and Admin > Contacts. */
export function fullAccessLine(
    access: ContactApiAccess,
    until: string | null,
    now: Date = new Date(),
    effective?: ContactApiAccess,
): string {
    switch (fullAccessState(access, until, now, effective)) {
        case 'until':
            return sprintf(
                /* translators: %s: a date and time in the reader's timezone. */
                __('Until %s', 'iarf-network'),
                formatLocalDateTime(until),
            );
        case 'always':
            return __('Until switched off', 'iarf-network');
        case 'ended':
            return sprintf(
                /* translators: %s: a date and time in the reader's timezone. */
                __('Ended %s. Agents now work as with “Add and edit”.', 'iarf-network'),
                formatLocalDateTime(until),
            );
        default:
            return '';
    }
}

/** The agent setting in one phrase for Admin > Contacts, with its end where it has one. */
export function adminAgentText(
    access: ContactApiAccess,
    until: string | null,
    now: Date = new Date(),
): string {
    switch (fullAccessState(access, until, now)) {
        case 'until':
            return sprintf(
                /* translators: %s: a date and time in the reader's timezone. */
                __('Agents: Everything the member may do, until %s', 'iarf-network'),
                formatLocalDateTime(until),
            );
        case 'always':
            return __('Agents: Everything the member may do, until switched off', 'iarf-network');
        case 'ended':
            return sprintf(
                /* translators: %s: a date and time in the reader's timezone. */
                __('Agents: Add and edit (everything ended %s)', 'iarf-network'),
                formatLocalDateTime(until),
            );
        default:
            return sprintf(
                /* translators: %s: the agent setting, e.g. "Read only". */
                __('Agents: %s', 'iarf-network'),
                agentAccessName(access),
            );
    }
}

/** The name of the highest level a rank reaches: General, a level, or no access at all. */
export function rankName(rank: number | null, levels: ContactAccess['levels']): string {
    if (rank === null) return __('No access', 'iarf-network');
    const reached = levels
        .filter((level) => level.rank > 0 && level.rank <= rank)
        .sort((a, b) => a.rank - b.rank)
        .at(-1);
    return reached?.name || _x('General', 'sensitivity level', 'iarf-network');
}

/** The "Can edit" column: someone who can see but not edit is told that, not "No access". */
export function editRankName(
    member: Pick<ContactAccessMember, 'view_rank' | 'edit_rank'>,
    levels: ContactAccess['levels'],
): string {
    if (member.edit_rank === null && member.view_rank !== null)
        return __('Cannot edit', 'iarf-network');
    return rankName(member.edit_rank, levels);
}

export function roleText(member: Pick<ContactAccessMember, 'role' | 'manager'>): string {
    const role =
        member.role === 'admin'
            ? __('Admin', 'iarf-network')
            : member.role === 'mod'
              ? __('Moderator', 'iarf-network')
              : __('Member', 'iarf-network');
    // Admins always manage; saying so again adds nothing.
    return member.manager && member.role !== 'admin'
        ? sprintf(
              /* translators: %s: a group role, e.g. "Moderator". */
              __('%s, manager', 'iarf-network'),
              role,
          )
        : role;
}

/** The statement column: empty while no statement is required. */
export function statementCell(
    member: Pick<ContactAccessMember, 'statement_accepted_at' | 'statement_current'>,
    required: boolean,
): string {
    if (!required) return '';
    if (member.statement_current && member.statement_accepted_at)
        return sprintf(
            /* translators: %s: the date a member accepted the group's statement. */
            __('Accepted %s', 'iarf-network'),
            formatCalendarDate(member.statement_accepted_at, 'medium'),
        );
    return __('Not yet', 'iarf-network');
}

/** "12 members can open contacts. 3 can see Confidential records." */
export function accessSummary(access: Pick<ContactAccess, 'levels' | 'members'>): string {
    const open = access.members.filter((member) => member.view_rank !== null).length;
    const first = sprintf(
        /* translators: %d: number of group members. */
        _n('%d member can open contacts.', '%d members can open contacts.', open, 'iarf-network'),
        open,
    );
    const top = [...access.levels].sort((a, b) => a.rank - b.rank).at(-1);
    if (!top) return first;
    const seeing = access.members.filter(
        (member) => member.view_rank !== null && member.view_rank >= top.rank,
    ).length;
    return `${first} ${sprintf(
        /* translators: 1: number of members, 2: the highest sensitivity level, e.g. "Confidential". */
        _n('%1$d can see %2$s records.', '%1$d can see %2$s records.', seeing, 'iarf-network'),
        seeing,
        top.name,
    )}`;
}

export function acceptedCount(access: Pick<ContactAccess, 'members'>): string {
    const accepted = access.members.filter((member) => member.statement_current).length;
    return sprintf(
        /* translators: 1: members who accepted the statement, 2: all current members. */
        _n(
            '%1$d of %2$d member has accepted it.',
            '%1$d of %2$d members have accepted it.',
            access.members.length,
            'iarf-network',
        ),
        accepted,
        access.members.length,
    );
}

/**
 * Admin > Contacts: the facts under a group's name, each a short phrase. The figures the server
 * leaves out while the contacts tables are not up to date are simply not said.
 */
export function adminGroupFacts(group: ContactsSiteGroup, now: Date = new Date()): string[] {
    const facts: string[] = [];
    if (group.viewers !== undefined)
        facts.push(
            sprintf(
                /* translators: %s: number of members. */
                _n(
                    '%s member can open contacts',
                    '%s members can open contacts',
                    group.viewers,
                    'iarf-network',
                ),
                group.viewers.toLocaleString(),
            ),
        );
    if (group.levels && group.levels.length > 0) {
        const count = (records: number, name: string) =>
            sprintf(
                /* translators: 1: number of records, 2: a sensitivity level, e.g. "12 Confidential". */
                __('%1$s %2$s', 'iarf-network'),
                records.toLocaleString(),
                name,
            );
        facts.push(
            [
                count(
                    group.general_records ?? 0,
                    _x('General', 'sensitivity level', 'iarf-network'),
                ),
                ...[...group.levels]
                    .sort((a, b) => a.rank - b.rank)
                    .map((level) => count(level.records, level.name)),
            ].join(', '),
        );
    }
    if (group.api_access)
        facts.push(adminAgentText(group.api_access, group.api_full_until ?? null, now));
    if (group.statement_required) facts.push(__('Statement required', 'iarf-network'));
    if (group.admins.length > 0)
        facts.push(
            sprintf(
                /* translators: %s: names of the group's admins. */
                __('Admins: %s', 'iarf-network'),
                formatList(group.admins.map((admin) => admin.name)),
            ),
        );
    return facts;
}
