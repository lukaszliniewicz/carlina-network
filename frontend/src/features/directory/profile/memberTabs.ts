import type { ReactNode } from 'react';
import type { ResponsiveNavigationItem } from '@/shared/components/ResponsiveNavigationMenu';
import { __ } from '@/shared/i18n/wordpress';
import { getLibraryWorkspaceUrl } from '@/shared/navigation/libraryWorkspace';

const settings = window.IARF_Settings || {};

type MemberTab = ResponsiveNavigationItem & { href: string };

interface MemberTabsOptions {
    memberRoot: string;
    isOwnProfile: boolean;
    /** Shown beside Groups, such as a count of invitations. */
    groupsBadge?: ReactNode;
    /** Shown beside Friends, such as a count of requests. */
    friendsBadge?: ReactNode;
}

/** The sections of a member's page: three that everybody sees, the rest on your own. */
export function memberTabs({
    memberRoot,
    isOwnProfile,
    groupsBadge,
    friendsBadge,
}: MemberTabsOptions): MemberTab[] {
    const tabs: MemberTab[] = [
        { id: 'profile', label: __('Profile', 'iarf-network'), href: memberRoot },
        {
            id: 'activity',
            label: __('Activity', 'iarf-network'),
            href: `${memberRoot}/activity`,
        },
        {
            id: 'groups',
            label: __('Groups', 'iarf-network'),
            href: `${memberRoot}/groups`,
            badge: groupsBadge,
        },
    ];
    if (!isOwnProfile) return tabs;

    tabs.push({
        id: 'meetings',
        label: __('Meetings', 'iarf-network'),
        href: `${memberRoot}/meetings`,
    });
    if (settings.has_pandatask)
        tabs.push({
            id: 'tasks',
            label: __('Tasks', 'iarf-network'),
            href: `${memberRoot}/tasks`,
        });
    tabs.push(
        {
            id: 'friends',
            label: __('Friends', 'iarf-network'),
            href: `${memberRoot}/friends`,
            badge: friendsBadge,
        },
        {
            id: 'bookmarks',
            label: __('Bookmarks', 'iarf-network'),
            href: `${memberRoot}/bookmarks`,
        },
        {
            id: 'calendar',
            label: __('Calendar', 'iarf-network'),
            href: `${memberRoot}/calendar`,
        },
    );
    if (settings.has_community_tours)
        tabs.push({
            id: 'tours',
            label: __('Tours', 'iarf-network'),
            href: `${memberRoot}/tours`,
        });
    const libraryUrl = settings.has_free_library ? getLibraryWorkspaceUrl() : '';
    if (libraryUrl)
        tabs.push({ id: 'library', label: __('My Library', 'iarf-network'), href: libraryUrl });
    tabs.push(
        {
            id: 'notifications',
            label: __('Notifications', 'iarf-network'),
            href: `${memberRoot}/notifications`,
        },
        {
            id: 'settings',
            label: __('Settings', 'iarf-network'),
            href: `${memberRoot}/settings`,
        },
    );
    return tabs;
}

/** The section a path belongs to: the longest matching address, so a sub-page keeps its tab. */
export function activeMemberTab(tabs: MemberTab[], pathname: string): string {
    const path = pathname.replace(/\/+$/, '');
    const match = tabs
        .filter((tab) => path === tab.href || path.startsWith(`${tab.href}/`))
        .sort((left, right) => right.href.length - left.href.length)[0];
    return match?.id ?? 'profile';
}
