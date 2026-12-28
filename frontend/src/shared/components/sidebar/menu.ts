import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { getLibraryWorkspaceUrl } from '@/shared/navigation/libraryWorkspace';
import { resolveSafeNavigationUrl } from '@/shared/navigation/safeNavigation';
import { networkName, siteLabel } from '@/shared/utils/networkIdentity';
import type { ShellIconName } from '../ShellIcon';

export type SidebarPanelName = 'groups' | 'notifications' | 'bookmarks' | 'tours';

export interface SidebarLink {
    key: string;
    icon: ShellIconName;
    label: string;
    href: string;
    /** Opens this panel beside the menu; `href` is where the same things are on a page. */
    panel?: SidebarPanelName;
    count?: number;
    /** Handled by the site's search dialog where there is one. */
    search?: boolean;
}

export interface SidebarSubmenu {
    key: string;
    icon: ShellIconName;
    label: string;
    items: SidebarLink[];
}

export type SidebarEntry = SidebarLink | SidebarSubmenu;

type Settings = Partial<NonNullable<Window['IARF_Settings']>>;

export const isSubmenu = (entry: SidebarEntry): entry is SidebarSubmenu => 'items' in entry;

export function sidebarPaths(settings: Settings = window.IARF_Settings || {}) {
    const root = String(settings.app_root || '/network');
    return { root, me: `${root}/members/${settings.user_slug || ''}` };
}

function adminMenu(root: string): SidebarSubmenu {
    const page = (key: string, icon: ShellIconName, label: string): SidebarLink => ({
        key: `admin-${key}`,
        icon,
        label,
        href: `${root}/admin/${key}`,
    });
    return {
        key: 'admin',
        icon: 'shield-alt',
        label: __('Admin', 'iarf-network'),
        items: [
            page('users', 'user-check', __('User Moderation', 'iarf-network')),
            page('documents', 'folder', __('Documents', 'iarf-network')),
            page('profiles', 'sliders', __('Profiles and Registration', 'iarf-network')),
            page('member-types', 'id-card', __('Member Types', 'iarf-network')),
            page('group-types', 'tags', __('Group Types', 'iarf-network')),
            page('feeds', 'rss', __('Feed Generator', 'iarf-network')),
            page('zoom', 'video', __('Zoom Settings', 'iarf-network')),
            page('email', 'envelope', __('Email Settings', 'iarf-network')),
            page('contacts', 'address-card', __('Contacts', 'iarf-network')),
            page('stats', 'chart-line', __('Analytics', 'iarf-network')),
            page('redirects', 'share', __('Redirects', 'iarf-network')),
        ],
    };
}

/**
 * The menu beside every page, for the app and for the rest of the site alike: sections, divided by
 * a line, of links, of links that open a panel, and of submenus.
 */
export function sidebarMenu({
    settings = window.IARF_Settings || {},
    hasGroups,
    messages = 0,
    notifications = 0,
    reports = 0,
}: {
    settings?: Settings;
    hasGroups: boolean;
    messages?: number;
    notifications?: number;
    reports?: number;
}): SidebarEntry[][] {
    const { root, me } = sidebarPaths(settings);
    const search: SidebarLink = {
        key: 'search',
        icon: 'search',
        label: __('Search', 'iarf-network'),
        href: String(settings.search_fallback_url || '/?s='),
        search: true,
    };

    if (String(settings.approval_status || 'approved') !== 'approved') {
        return [
            [
                search,
                {
                    key: 'status',
                    icon: 'lock',
                    label: __('Account Status', 'iarf-network'),
                    href: root,
                },
            ],
        ];
    }

    const workbench = resolveSafeNavigationUrl(
        settings.translations?.workbench_url,
        window.location.origin,
    )?.href;
    const library = settings.has_free_library ? getLibraryWorkspaceUrl() : '';
    const when = (condition: unknown, link: SidebarLink) => (condition ? [link] : []);
    const { review_sign_ups: signUps, handle_reports: handleReports } =
        settings.capabilities?.actions ?? {};
    const duties: SidebarEntry[] = [
        ...(settings.is_site_admin
            ? [adminMenu(root)]
            : when(signUps?.allowed, {
                  key: 'sign-ups',
                  icon: 'user-check',
                  label: __('Sign-ups', 'iarf-network'),
                  href: `${root}/sign-ups`,
              })),
        // Reports are rare, so somebody who only looks after a group sees this while one is open.
        ...when(handleReports?.allowed && (settings.is_site_admin || reports > 0), {
            key: 'reports',
            icon: 'flag',
            label: __('Reports', 'iarf-network'),
            href: `${root}/reports`,
            count: reports,
        }),
    ];

    return [
        [
            search,
            {
                key: 'messages',
                icon: 'envelope',
                label: __('Messages', 'iarf-network'),
                href: `${root}/messages`,
                count: messages,
            },
            {
                key: 'notifications',
                icon: 'bell',
                label: __('Notifications', 'iarf-network'),
                href: `${me}/notifications`,
                panel: 'notifications',
                count: notifications,
            },
        ],
        [
            {
                key: 'activity',
                icon: 'stream',
                label: __('All Activity', 'iarf-network'),
                href: `${root}/activity`,
            },
            {
                key: 'groups',
                icon: 'users',
                label: __('Groups', 'iarf-network'),
                items: [
                    ...when(hasGroups, {
                        key: 'my-groups',
                        icon: 'user-circle',
                        label: __('My Groups', 'iarf-network'),
                        href: `${me}/groups`,
                        panel: 'groups',
                    }),
                    {
                        key: 'shared-topics',
                        icon: 'share-nodes',
                        label: __('Shared Topics', 'iarf-network'),
                        href: `${me}/groups/shared-topics`,
                    },
                    {
                        key: 'all-groups',
                        icon: 'users',
                        label: __('All Groups', 'iarf-network'),
                        href: `${root}/groups`,
                    },
                    {
                        key: 'create-group',
                        icon: 'plus-circle',
                        label: __('Create Group', 'iarf-network'),
                        href: `${root}/groups/create`,
                    },
                ],
            },
            {
                key: 'post',
                icon: 'pencil-alt',
                label: __('Post', 'iarf-network'),
                items: [
                    {
                        key: 'post-network',
                        icon: 'users',
                        label: sprintf(
                            /* translators: Where a new post goes, under "Post" in the menu. %s: name of the network. */
                            _x('In %s', 'where to post', 'iarf-network'),
                            networkName(),
                        ),
                        href: `${root}/activity?focus_post=1`,
                    },
                    {
                        key: 'post-article',
                        icon: 'newspaper',
                        label: sprintf(
                            /* translators: %s: the public website, such as "example.org". */
                            __('Article for %s', 'iarf-network'),
                            siteLabel(),
                        ),
                        href: `${root}/submit-content`,
                    },
                ],
            },
            {
                key: 'members',
                icon: 'address-book',
                label: __('Members', 'iarf-network'),
                href: `${root}/members`,
            },
            {
                key: 'courses',
                icon: 'graduation-cap',
                label: __('E-Learning', 'iarf-network'),
                href: `${root}/courses`,
            },
            // Only for someone who may review here; the site's own workbench where one is declared.
            ...when(settings.translations?.reviewer === true, {
                key: 'translations',
                icon: 'language',
                label: _x('Translations', 'translation review', 'iarf-network'),
                href: workbench || `${root}/translations`,
            }),
            {
                key: 'my-items',
                icon: 'briefcase',
                label: __('My Items', 'iarf-network'),
                items: [
                    {
                        key: 'calendar',
                        icon: 'calendar-alt',
                        label: __('Calendar', 'iarf-network'),
                        href: `${me}/calendar`,
                    },
                    {
                        key: 'meetings',
                        icon: 'calendar-check',
                        label: __('Meetings', 'iarf-network'),
                        href: `${me}/meetings`,
                    },
                    ...when(settings.has_pandatask, {
                        key: 'tasks',
                        icon: 'check-square',
                        label: __('My Tasks', 'iarf-network'),
                        href: `${me}/tasks`,
                    }),
                    ...when(settings.has_community_tours, {
                        key: 'tours',
                        icon: 'map-location-dot',
                        label: __('Tours', 'iarf-network'),
                        href: `${me}/tours`,
                        panel: 'tours',
                    }),
                    ...when(library, {
                        key: 'library',
                        icon: 'book',
                        label: __('Library', 'iarf-network'),
                        href: library,
                    }),
                ],
            },
        ],
        [
            {
                key: 'bookmarks',
                icon: 'bookmark',
                label: __('Bookmarks', 'iarf-network'),
                href: `${me}/bookmarks`,
                panel: 'bookmarks',
            },
            {
                key: 'account',
                icon: 'user-cog',
                label: __('My Account', 'iarf-network'),
                items: [
                    {
                        key: 'profile',
                        icon: 'user',
                        label: __('View Profile', 'iarf-network'),
                        href: me,
                    },
                    {
                        key: 'edit-profile',
                        icon: 'edit',
                        label: __('Edit Profile', 'iarf-network'),
                        href: `${me}?edit=1`,
                    },
                    {
                        key: 'notification-settings',
                        icon: 'bell',
                        label: __('Notification Settings', 'iarf-network'),
                        href: `${me}/settings/notifications`,
                    },
                    {
                        key: 'settings',
                        icon: 'cog',
                        label: __('Settings', 'iarf-network'),
                        href: `${me}/settings`,
                    },
                ],
            },
        ],
        ...(duties.length > 0 ? [duties] : []),
    ];
}

const tidy = (pathname: string) => pathname.replace(/\/+$/, '') || '/';

/** The one entry that stands for the page: the closest address above it, so never two at once. */
export function currentEntry(menu: SidebarEntry[][], pathname: string): string | undefined {
    const here = tidy(pathname);
    let best: { key: string; length: number } | undefined;
    for (const link of menu.flat().flatMap((entry) => (isSubmenu(entry) ? entry.items : entry))) {
        const url = new URL(link.href, window.location.origin);
        // An address with a question ("post here", "edit") is something to do, not a place.
        if (link.search || url.search || url.origin !== window.location.origin) continue;
        const there = tidy(url.pathname);
        if (here !== there && !here.startsWith(`${there}/`)) continue;
        if (!best || there.length > best.length) best = { key: link.key, length: there.length };
    }
    return best?.key;
}
