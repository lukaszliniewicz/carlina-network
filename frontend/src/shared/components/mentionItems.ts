import api from '@/api';
import { getDirectorySchema } from '@/api/directory';
import type { MentionTarget } from '@/shared/members/directoryModels';
import { countryName } from '@/shared/i18n/countryNames';
import { __ } from '@/shared/i18n/wordpress';
import type { Course, User } from '@/types';
import type { MentionItem } from './MentionList';

type AudienceMode = NonNullable<MentionItem['audienceMode']>;

/** What the @ menu can do besides naming somebody; each is offered only where it is given. */
export interface MentionActions {
    enableNotificationAudience?: boolean;
    onSubjectCommand?: (() => void) | null;
    onAudienceCommand?: ((mode: AudienceMode) => void) | null;
}

/** Of each kind of group, no more than this many at once. */
const MOST_PER_KIND = 5;

let targets: Promise<MentionTarget[]> | null = null;
const coursePermissions = new Map<string, Promise<boolean>>();

/** The groups of members an administrator may mention, as the directory is set up. */
function mentionTargets(): Promise<MentionTarget[]> {
    targets ??= getDirectorySchema()
        .then(({ mention_targets = [] }) =>
            mention_targets.map((target) =>
                target.kind === 'country'
                    ? { ...target, label: countryName(target.label) }
                    : target,
            ),
        )
        .catch(() => {
            targets = null;
            return [];
        });
    return targets;
}

function teachesCourse(courseId: string): Promise<boolean> {
    let answer = coursePermissions.get(courseId);
    if (!answer) {
        answer = api
            .get<Course>(`iarf-lms/v1/courses/${courseId}`)
            .then(({ data }) => Boolean(data?.is_instructor))
            .catch(() => false);
        coursePermissions.set(courseId, answer);
    }
    return answer;
}

function commands(typed: string, actions: MentionActions): MentionItem[] {
    const { enableNotificationAudience, onAudienceCommand, onSubjectCommand } = actions;
    const items: MentionItem[] = [];
    const audience = (mode: AudienceMode, name: string, type_icon: string, words: string) => {
        if (mode.startsWith(typed) || words.includes(typed) || name.toLowerCase().includes(typed))
            items.push({
                id: mode,
                name,
                mentionLabel: mode,
                avatar: null,
                type_icon,
                audienceMode: mode,
                onSelect: () => onAudienceCommand?.(mode),
            });
    };
    if (enableNotificationAudience) {
        audience(
            'only',
            __('Notify only selected members', 'iarf-network'),
            'user-check',
            'notify only selected members',
        );
        audience(
            'except',
            __('Notify everyone except selected members', 'iarf-network'),
            'user-minus',
            'notify everyone except selected members',
        );
    }
    if (
        onSubjectCommand &&
        ['subject', 'topic', 'custom notification subject', 'email'].some((word) =>
            word.includes(typed),
        )
    )
        items.push({
            id: 'subject',
            name: __('Custom notification subject', 'iarf-network'),
            type_icon: 'envelope',
            onSelect: onSubjectCommand,
        });
    return items;
}

/** Everybody the page itself is about: the group, the site, the course. */
async function pageAudiences(typed: string, administrator: boolean): Promise<MentionItem[]> {
    const items: MentionItem[] = [];
    const { pathname } = window.location;
    if (pathname.includes('/groups/') && 'group'.startsWith(typed))
        items.push({
            id: 'group',
            name: __('Notify Group (Comments Only)', 'iarf-network'),
            mentionLabel: 'group',
            avatar: null,
            type_icon: 'users',
        });
    if (administrator && 'everyone'.startsWith(typed))
        items.push({
            id: 'everyone',
            name: __('Everyone (All Members)', 'iarf-network'),
            avatar: null,
        });
    const courseId = /\/courses\/(\d+)/.exec(pathname)?.[1];
    if (
        courseId &&
        'course'.startsWith(typed) &&
        (administrator || (await teachesCourse(courseId)))
    )
        items.push({
            id: 'course:participants',
            name: __('Course Participants', 'iarf-network'),
            mentionLabel: 'Course Participants',
            avatar: null,
            type_icon: 'graduation-cap',
        });
    return items;
}

async function memberGroups(typed: string): Promise<MentionItem[]> {
    const found = new Map<MentionTarget['kind'], number>();
    return (await mentionTargets())
        .filter(({ kind, label }) => {
            if (!label.toLowerCase().includes(typed)) return false;
            const count = (found.get(kind) ?? 0) + 1;
            found.set(kind, count);
            return count <= MOST_PER_KIND;
        })
        .map(({ id, label, icon }) => ({
            id,
            name: label,
            mentionLabel: label,
            avatar: null,
            type_icon: icon,
        }));
}

async function people(query: string): Promise<MentionItem[]> {
    try {
        const { data } = await api.get<User[]>('buddypress/v1/members', {
            params: { search: query, type: 'alphabetical', per_page: 5 },
        });
        return data.map((user) => ({
            id: user.mention_name || user.slug || String(user.id),
            name: user.name,
            avatar: user.avatar_urls?.full || null,
        }));
    } catch (error) {
        console.error('Mention search error', error);
        return [];
    }
}

/** What the @ menu offers for the letters typed so far. */
export async function findMentionItems(
    query: string,
    actions: MentionActions,
): Promise<MentionItem[]> {
    const typed = query.toLowerCase();
    const administrator = Boolean(window.IARF_Settings?.is_site_admin);
    const actionItems = [
        ...commands(typed, actions),
        ...(await pageAudiences(typed, administrator)),
    ];
    // A bare @ shows what can be done, without fetching arbitrary members.
    if (!typed) return actionItems;
    const [groups, members] = await Promise.all([
        administrator ? memberGroups(typed) : [],
        people(query),
    ]);
    return [...actionItems, ...groups, ...members];
}
