import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useParams, Outlet, useLocation, Link, useNavigate } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import api, { getGroupMeeting, getSchedulerPoll, getSharedGroupTopicThread } from '@/api';
import LegacyContent from '@/shared/components/LegacyContent';
import type { Group } from '@/types';
import Icon from '../../../shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { decodeHtmlText } from '@/shared/utils/serverText';
import { RouteLoading } from '@/shared/components/RouteLoading';
import ResponsiveNavigationMenu, {
    type ResponsiveNavigationItem,
} from '@/shared/components/ResponsiveNavigationMenu';
import ProductState from '@/shared/components/ProductState';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorStatus } from '@/shared/utils/errors';
import { interpolate } from '@/shared/i18n/interpolate';
import { resolveSafeNavigationUrl } from '@/shared/navigation/safeNavigation';
import { shouldUseDocumentNavigation } from '@/shared/navigation/networkNavPolicy';
import {
    buildGroupNavigationTree,
    isUnavailableGroupNavigationRoute,
    shouldShowGroupWorkLogsOffState,
    type GroupNavigationTreeItem,
} from '../navigation/groupNavigation';
import JoinGroupButton from '../membership/JoinGroupButton';
import LeaveGroup from '../membership/LeaveGroup';
import GroupIdentityBar from '../components/GroupIdentityBar';
import '../components/group-header.css';
import { usePageTitle } from '@/shared/navigation/usePageTitle';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';
const GROUP_IDENTITY_BAR_HEIGHT = 48;

const getRenderedDescription = (description: Group['description']) =>
    typeof description === 'string' ? description : description?.rendered || '';

const groupStatusLabel = (value: string): string => {
    switch (value) {
        case 'public':
            return _x('public', 'group visibility', 'iarf-network');
        case 'private':
            return _x('private', 'group visibility', 'iarf-network');
        case 'hidden':
            return _x('hidden', 'group visibility', 'iarf-network');
        default:
            return value;
    }
};

type GroupAccessMode = 'full_group' | 'topic_guest' | 'meeting_guest' | 'poll_guest' | 'none';

export default function GroupView() {
    const { slug } = useParams();
    const location = useLocation();
    const navigate = useNavigate();
    const [subgroupsOpen, setSubgroupsOpen] = useState(false);
    const [groupDetailsOpen, setGroupDetailsOpen] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [reservedHeaderHeight, setReservedHeaderHeight] = useState(0);
    const sentinelRef = useRef<HTMLDivElement>(null);
    const fullHeaderRef = useRef<HTMLDivElement>(null);

    const activeTopic = useMemo(() => {
        const params = new URLSearchParams(location.search);
        return params.get('topic') || '';
    }, [location.search]);

    const requestedRootId = useMemo(() => {
        const params = new URLSearchParams(location.search);
        const root = parseInt(params.get('root') || '', 10);
        return Number.isNaN(root) ? 0 : root;
    }, [location.search]);

    // Fetch Group Details
    // Fetch specific group by slug to ensure we get it even if it's not in the main list
    const {
        data: group,
        isLoading,
        isError,
        error: groupError,
        refetch: refetchGroup,
    } = useQuery<Group | null, Error>({
        queryKey: ['group', slug],
        queryFn: () =>
            api
                .get<Group[]>('buddypress/v1/groups', {
                    params: {
                        slug: slug, // Some BP versions expect a string
                        'slug[]': slug, // Others expect an array (passed as slug[] parameter)
                        per_page: 1, // Only fetch one
                        populate_extras: true,
                    },
                })
                .then((res) => {
                    // The API returns an array. Get the first item.
                    const foundGroup = res.data && res.data.length > 0 ? res.data[0] : null;

                    // CASE INSENSITIVE CHECK: BuddyPress slugs are lowercase, but URL params might be capitalized
                    if (foundGroup && foundGroup.slug.toLowerCase() !== slug?.toLowerCase()) {
                        return null;
                    }

                    if (!foundGroup) return null;
                    return { ...foundGroup, name: decodeHtmlText(foundGroup.name) };
                }),
        enabled: !!slug,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    const userStatus: Partial<NonNullable<Group['user_status']>> = group?.user_status || {};
    const isMember = !!(userStatus.is_member || userStatus.is_admin || userStatus.is_mod);
    const isPrivate = !!(group && (group.status === 'private' || group.status === 'hidden'));
    const groupId = group?.id || 0;
    const meetingRouteMatch = location.pathname.match(/\/meetings\/(\d+)(?:\/|$)/);
    const requestedMeetingId = Number(meetingRouteMatch?.[1] || 0);
    const requestedPollId = useMemo(() => {
        if (!/\/polls\/?$/.test(location.pathname)) return 0;
        const pollId = Number(new URLSearchParams(location.search).get('poll_id') || 0);
        return Number.isInteger(pollId) && pollId > 0 ? pollId : 0;
    }, [location.pathname, location.search]);

    const meetingAccessQuery = useQuery({
        queryKey: ['shared-meeting-access', groupId, requestedMeetingId],
        queryFn: () => {
            if (!groupId || !requestedMeetingId) throw new Error('The meeting is not loaded.');
            return getGroupMeeting(groupId, requestedMeetingId);
        },
        enabled: !!groupId && isPrivate && !isMember && requestedMeetingId > 0,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const pollAccessQuery = useQuery({
        queryKey: ['shared-poll-access', groupId, requestedPollId],
        queryFn: () => {
            if (!requestedPollId) throw new Error('The poll is not loaded.');
            return getSchedulerPoll(requestedPollId);
        },
        enabled: !!groupId && isPrivate && !isMember && requestedPollId > 0,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const topicAccessQuery = useQuery({
        queryKey: ['shared-topic-access', groupId, activeTopic, requestedRootId],
        queryFn: () => {
            if (!groupId) throw new Error('The group is not loaded.');
            return getSharedGroupTopicThread(groupId, activeTopic, requestedRootId || undefined);
        },
        enabled: !!groupId && isPrivate && !isMember && !!activeTopic,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const accessMode = useMemo<GroupAccessMode>(() => {
        if (!group) return 'none';
        if (!isPrivate || isMember) return 'full_group';
        if (meetingAccessQuery.data) return 'meeting_guest';
        if (
            pollAccessQuery.data &&
            Number(pollAccessQuery.data.bp_group_id || 0) === groupId &&
            Number(pollAccessQuery.data.meeting_id || 0) > 0
        )
            return 'poll_guest';
        if (topicAccessQuery.data?.access_mode === 'topic_guest') return 'topic_guest';
        return 'none';
    }, [
        group,
        groupId,
        isPrivate,
        isMember,
        meetingAccessQuery.data,
        pollAccessQuery.data,
        topicAccessQuery.data,
    ]);

    // --- LOGIC: Route Detection ---
    const currentTab = useMemo(() => {
        // Parse URL: /network/groups/slug/currentTab
        const parts = location.pathname.split('/');
        const groupIndex = parts.indexOf(slug || '');
        // If nothing follows slug, we are at home
        return groupIndex !== -1 && parts[groupIndex + 1] ? parts[groupIndex + 1] : 'home';
    }, [location.pathname, slug]);

    // Determine if this is a Native Route (React) or Legacy Route (PHP/LegacyContent)
    // We check the nav items returned by the API.
    const isLegacyRoute = useMemo(() => {
        if (
            accessMode === 'topic_guest' ||
            accessMode === 'meeting_guest' ||
            accessMode === 'poll_guest'
        )
            return false;
        if (!group || !group.nav_items) return false;
        const navItem = group.nav_items.find((item) => item.slug === currentTab);
        // If it's a known nav item, check is_native flag.
        // If nav item doesn't exist (invalid URL or sub-route like /manage/pages),
        // we default to Native so React Router can handle it (e.g. 404 or sub-component)
        return navItem ? !navItem.is_native : false;
    }, [group, currentTab, accessMode]);

    const groupNavigationItems = useMemo<ResponsiveNavigationItem[]>(() => {
        if (!group?.nav_items?.length || !slug) return [];
        const groupRoot = `${ROOT}/groups/${slug}`;

        const mapItem = (item: GroupNavigationTreeItem): ResponsiveNavigationItem => {
            const heading = item.page_type === 'heading';
            const href = heading
                ? undefined
                : item.is_native
                  ? item.slug === 'home'
                      ? groupRoot
                      : `${groupRoot}/${item.slug}`
                  : resolveSafeNavigationUrl(item.link, window.location.origin)?.href;

            return {
                id: item.slug,
                label: item.name,
                href,
                kind: heading ? 'heading' : undefined,
                children: item.children.map(mapItem),
            };
        };

        return buildGroupNavigationTree(group.nav_items).map(mapItem);
    }, [group?.nav_items, slug]);

    const isTasksTab = currentTab === 'tasks';
    // The full header introduces the group on its first page. Everywhere else the page comes first.
    const isGroupHome = currentTab === 'home' && !activeTopic;
    const showIdentityBar = !isGroupHome || collapsed;

    // A new group or tab starts with the header that belongs to it.
    const headerRouteKey = `${slug || ''}:${currentTab}`;
    usePageTitle(
        group &&
            (activeTopic ||
                (currentTab !== 'home' &&
                    group.nav_items?.find((item) => item.slug === currentTab)?.name)),
        group?.name,
    );
    const [trackedHeaderRouteKey, setTrackedHeaderRouteKey] = useState(headerRouteKey);
    if (trackedHeaderRouteKey !== headerRouteKey) {
        setTrackedHeaderRouteKey(headerRouteKey);
        setCollapsed(false);
        setGroupDetailsOpen(false);
    }

    // Collapse to the identity bar once the sentinel below the full header
    // and tab strip scrolls past the 72px shell header. The sentinel keeps
    // the same document position in both states (the reserved spacer below
    // replaces the full header height), so the content never jumps.
    useEffect(() => {
        const sentinel = sentinelRef.current;
        if (!sentinel || !isGroupHome || typeof IntersectionObserver === 'undefined')
            return undefined;
        const observer = new IntersectionObserver(
            ([entry]) => {
                setCollapsed(!entry.isIntersecting);
            },
            // Everything below the screen counts as ahead: a tall header may push it down there.
            { rootMargin: '-72px 0px 100000px 0px', threshold: 0 },
        );
        observer.observe(sentinel);
        return () => observer.disconnect();
    }, [group?.id, isGroupHome, slug]);

    // Measure the full header so the spacer can reserve its height (minus
    // the bar that replaces it) while collapsed.
    useLayoutEffect(() => {
        const element = fullHeaderRef.current;
        if (!element || showIdentityBar) return undefined;
        const update = () => {
            const height = element.offsetHeight;
            setReservedHeaderHeight((previous) => (previous === height ? previous : height));
        };
        update();
        if (typeof ResizeObserver === 'undefined') return undefined;
        const observer = new ResizeObserver(update);
        observer.observe(element);
        return () => observer.disconnect();
    }, [showIdentityBar, group?.id, currentTab, slug]);

    if (isLoading) return <RouteLoading label={__('Loading group...', 'iarf-network')} />;
    // A reload that fails keeps the group on screen, unless the server says it is not there for this member.
    const refused = isError && [403, 404].includes(Number(getApiErrorStatus(groupError)));
    if (!group && isError && !refused)
        return (
            <ProductState
                kind="error"
                title={__('The group could not be loaded.', 'iarf-network')}
                message={__('Check the connection, then try again.', 'iarf-network')}
                actions={
                    <button
                        type="button"
                        onClick={() => void refetchGroup()}
                        className="min-h-10 mt-4 rounded-lg border border-primary bg-white px-4 py-2 text-sm font-bold text-primary hover:bg-primary/5"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                }
            />
        );
    if (!group || refused)
        return (
            <div className="p-10 text-center text-red-500">
                {__('Group not found.', 'iarf-network')}
            </div>
        );

    const isTopicGuest = accessMode === 'topic_guest';
    const isMeetingGuest = accessMode === 'meeting_guest';
    const isPollGuest = accessMode === 'poll_guest';
    const isScopedGuest = isTopicGuest || isMeetingGuest || isPollGuest;
    // A member on the work-logs tab sees Pandatask's own explanation of the
    // off state (rendered by the work-logs route below through the Outlet)
    // rather than the generic unavailable state.
    const routeUnavailable =
        isUnavailableGroupNavigationRoute(group.nav_items || [], currentTab) &&
        !shouldShowGroupWorkLogsOffState(group.nav_items || [], currentTab, isMember);
    const parentGroupSource = group.parent_groups?.length
        ? group.parent_groups
        : group.parent_group
          ? [group.parent_group]
          : [];
    const parentGroups = parentGroupSource.map((parent) => ({
        ...parent,
        name: decodeHtmlText(parent.name),
    }));

    if (
        isPrivate &&
        !isMember &&
        ((!!activeTopic && topicAccessQuery.isLoading) ||
            (requestedMeetingId > 0 && meetingAccessQuery.isLoading) ||
            (requestedPollId > 0 && pollAccessQuery.isLoading))
    ) {
        const label =
            requestedMeetingId > 0
                ? __('Checking meeting access...', 'iarf-network')
                : requestedPollId > 0
                  ? __('Checking poll access...', 'iarf-network')
                  : __('Checking discussion access...', 'iarf-network');
        return <RouteLoading label={label} />;
    }

    if (isPrivate && !isMember && !isScopedGuest) {
        return (
            <div className="max-w-[1100px] mx-auto pb-8">
                {/* RESTRICTED HEADER CARD */}
                <div className="bg-white rounded-xl shadow-sm border border-border mb-6 relative z-10">
                    <div className="p-4 sm:p-6 md:p-8 flex flex-col md:flex-row items-center md:items-start gap-4 md:gap-6 border-b border-border text-center md:text-left">
                        {group.avatar_urls?.full && (
                            <img
                                src={group.avatar_urls.full}
                                alt={group.name}
                                className="w-20 h-20 md:w-32 md:h-32 rounded-xl object-cover border border-border shadow-sm flex-shrink-0 bg-gray-50"
                            />
                        )}
                        <div className="flex-1 min-w-0">
                            <h1 className="iarf-identity-header-title text-2xl md:text-3xl font-heading font-bold text-gray-900 mb-2">
                                {group.name}
                            </h1>
                            <SafeHtml
                                as="div"
                                className="text-sm text-gray-500 font-medium mb-4 line-clamp-2"
                                html={getRenderedDescription(group.description)}
                            />

                            <div className="flex flex-wrap gap-4 justify-center md:justify-start text-xs font-bold uppercase tracking-wider text-gray-500">
                                <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-red-50 text-red-600 border border-red-100">
                                    <Icon name="lock" /> {__('Private Group', 'iarf-network')}
                                </span>
                                <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-50 text-slate-600 border border-slate-200">
                                    <Icon name="users" />
                                    {sprintf(
                                        _n(
                                            '%d Member',
                                            '%d Members',
                                            group.total_member_count || 0,
                                            'iarf-network',
                                        ),
                                        group.total_member_count || 0,
                                    )}
                                </span>
                                {parentGroups.map((parent) => (
                                    <Link
                                        key={parent.id}
                                        to={`${ROOT}/groups/${parent.slug}`}
                                        title={sprintf(
                                            /* translators: %s: parent group name. */
                                            __('Parent group: %s', 'iarf-network'),
                                            parent.name,
                                        )}
                                        className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-50 text-blue-600 border border-blue-100 hover:bg-blue-100"
                                    >
                                        <Icon name="sitemap" />{' '}
                                        {interpolate(
                                            sprintf(
                                                /* translators: %s: parent group name. */
                                                __('Parent <name>/ %s</name>', 'iarf-network'),
                                                parent.name,
                                            ),
                                            {
                                                name: (
                                                    <span className="normal-case tracking-normal font-medium" />
                                                ),
                                            },
                                        )}
                                    </Link>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>

                {/* RESTRICTED BODY */}
                <div className="bg-white rounded-xl border border-gray-200 p-12 text-center">
                    <Icon name="lock" className="text-5xl text-gray-300 mb-6" />
                    <h2 className="text-2xl font-bold text-gray-800 mb-2">
                        {__('Restricted Access', 'iarf-network')}
                    </h2>
                    <p className="text-gray-600 mb-8 max-w-lg mx-auto">
                        {activeTopic
                            ? __(
                                  'This group is private and you do not have access to that discussion.',
                                  'iarf-network',
                              )
                            : __(
                                  'This group is private. You must be a member to view its content and discussions.',
                                  'iarf-network',
                              )}
                    </p>

                    <JoinGroupButton group={group} />
                </div>
            </div>
        );
    }

    const groupDetailsContent = (
        <>
            <SafeHtml
                as="div"
                className="text-sm text-gray-500 font-medium mb-4 line-clamp-2"
                html={getRenderedDescription(group.description)}
            />

            <div className="flex flex-wrap gap-2 md:gap-4 justify-center md:justify-start text-xs font-bold uppercase tracking-wider text-gray-500">
                <span
                    className={`inline-flex items-center gap-1.5 px-3 py-1 rounded-full ${
                        group.status === 'private' || group.status === 'hidden'
                            ? 'bg-red-50 text-red-600 border border-red-100'
                            : 'bg-emerald-50 text-emerald-600 border border-emerald-100'
                    }`}
                >
                    <Icon
                        name={
                            group.status === 'private' || group.status === 'hidden'
                                ? 'lock'
                                : 'globe'
                        }
                    />
                    {groupStatusLabel(group.status)}
                </span>
                {group.is_archived && (
                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-50 text-slate-600 border border-slate-200">
                        {__('Archived', 'iarf-network')}
                    </span>
                )}
                {group.group_types_display
                    ?.filter((t) => t.toLowerCase() !== 'subgroup')
                    .map((t) => (
                        <span
                            key={t}
                            className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-50 text-blue-600 border border-blue-100"
                        >
                            <Icon name="tag" /> {t}
                        </span>
                    ))}
                {!isScopedGuest &&
                    parentGroups.map((parent) => (
                        <Link
                            key={parent.id}
                            to={`${ROOT}/groups/${parent.slug}`}
                            title={sprintf(
                                /* translators: %s: parent group name. */
                                __('Parent group: %s', 'iarf-network'),
                                parent.name,
                            )}
                            className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-50 text-blue-600 border border-blue-100 hover:bg-blue-100"
                        >
                            <Icon name="sitemap" />{' '}
                            {interpolate(
                                sprintf(
                                    /* translators: %s: parent group name. */
                                    __('Parent <name>/ %s</name>', 'iarf-network'),
                                    parent.name,
                                ),
                                {
                                    name: (
                                        <span className="normal-case tracking-normal font-medium" />
                                    ),
                                },
                            )}
                        </Link>
                    ))}
                <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-50 text-slate-600 border border-slate-200">
                    <Icon name="users" />
                    {sprintf(
                        _n(
                            '%d Member',
                            '%d Members',
                            group.total_member_count || 0,
                            'iarf-network',
                        ),
                        group.total_member_count || 0,
                    )}
                </span>
                {!isScopedGuest && !!group.subgroups?.length && (
                    <button
                        type="button"
                        onClick={() => setSubgroupsOpen((open) => !open)}
                        aria-expanded={subgroupsOpen}
                        aria-controls="group-subgroups-panel"
                        className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[var(--iarf-appearance-sunken)] text-[var(--iarf-appearance-text)] border border-[var(--iarf-appearance-border)] hover:bg-[var(--iarf-appearance-selection)] transition-colors shadow-none"
                    >
                        <Icon name="sitemap" />
                        {sprintf(
                            /* translators: %d: number of subgroups. */
                            __('Subgroups %d', 'iarf-network'),
                            group.subgroups.length,
                        )}
                        <Icon
                            name="chevron-down"
                            className={`text-[9px] transition-transform ${subgroupsOpen ? 'rotate-180' : ''}`}
                        />
                    </button>
                )}
            </div>

            <div className="mt-3 flex justify-center md:justify-start">
                <LeaveGroup group={group} />
            </div>

            {!isScopedGuest && !!group.subgroups?.length && subgroupsOpen && (
                <div
                    id="group-subgroups-panel"
                    className="mt-4 p-3 sm:p-4 rounded-xl bg-violet-50/60 border border-violet-100 text-left"
                >
                    <div className="flex items-center justify-between gap-3 mb-3">
                        <div>
                            <h2 className="text-sm font-bold text-violet-900">
                                {__('Subgroups', 'iarf-network')}
                            </h2>
                            <p className="text-xs text-violet-700/80 font-medium normal-case tracking-normal">
                                {sprintf(
                                    /* translators: %s: group name. */
                                    __('Groups within %s', 'iarf-network'),
                                    group.name,
                                )}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={() => setSubgroupsOpen(false)}
                            className="w-7 h-7 rounded-full bg-white/80 text-violet-500 hover:text-violet-800 border border-violet-100 shadow-none"
                            aria-label={__('Close subgroups', 'iarf-network')}
                        >
                            <Icon name="xmark" />
                        </button>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        {group.subgroups.map((subgroup) => (
                            <Link
                                key={subgroup.id}
                                to={`${ROOT}/groups/${subgroup.slug}`}
                                onClick={() => setSubgroupsOpen(false)}
                                className="flex items-center gap-3 min-w-0 p-3 rounded-lg bg-white border border-violet-100 hover:border-violet-200 hover:shadow-sm transition-all"
                            >
                                {subgroup.avatar ? (
                                    <img
                                        src={subgroup.avatar}
                                        alt=""
                                        className="w-10 h-10 rounded-lg object-cover bg-gray-50 border border-gray-100 flex-shrink-0"
                                    />
                                ) : (
                                    <span className="w-10 h-10 rounded-lg bg-violet-100 text-violet-600 flex items-center justify-center flex-shrink-0">
                                        <Icon name="users" />
                                    </span>
                                )}
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-bold text-gray-900 truncate normal-case tracking-normal">
                                        {decodeHtmlText(subgroup.name)}
                                    </span>
                                    <span className="block text-xs text-gray-500 font-medium normal-case tracking-normal">
                                        {sprintf(
                                            _n(
                                                '%d member',
                                                '%d members',
                                                subgroup.total_member_count || 0,
                                                'iarf-network',
                                            ),
                                            subgroup.total_member_count || 0,
                                        )}
                                    </span>
                                </span>
                                <Icon
                                    name="chevron-right"
                                    className="text-[10px] text-violet-300"
                                />
                            </Link>
                        ))}
                    </div>
                </div>
            )}
        </>
    );

    const groupHeader = (
        <div className="p-4 sm:p-6 md:p-8 flex flex-col md:flex-row items-center md:items-start gap-4 md:gap-6 text-center md:text-left">
            {group.avatar_urls?.full && (
                <img
                    src={group.avatar_urls.full}
                    alt={group.name}
                    className="w-20 h-20 md:w-32 md:h-32 rounded-xl object-cover flex-shrink-0 bg-gray-50"
                />
            )}
            <div className="flex-1 min-w-0">
                <div className="flex flex-col sm:flex-row sm:items-start gap-3 sm:gap-4 mb-2">
                    <SafeHtml
                        as="h1"
                        className="iarf-identity-header-title text-2xl md:text-3xl font-heading font-bold text-gray-900 flex-1 min-w-0"
                        html={group.name}
                        policy="inline"
                    />
                    {!isScopedGuest && <JoinGroupButton group={group} />}
                    {!isScopedGuest && (
                        <button
                            type="button"
                            data-iarf-search-trigger
                            data-iarf-search-scope="group"
                            data-iarf-search-group-id={group.id}
                            data-iarf-search-group-name={group.name}
                            data-iarf-search-group-slug={group.slug}
                            className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-3.5 py-2 rounded-lg border border-blue-200 bg-blue-50 text-primary text-sm font-bold hover:bg-blue-100 hover:border-blue-300 transition-colors shadow-none flex-shrink-0"
                        >
                            <Icon name="search" />
                            {__('Search this group', 'iarf-network')}
                        </button>
                    )}
                </div>
                {groupDetailsContent}
            </div>
        </div>
    );

    const renderGroupNavigation = (insideStickyHeader: boolean) => (
        <>
            <div
                className={
                    insideStickyHeader
                        ? 'bg-white px-4 md:hidden'
                        : 'sticky top-[72px] z-30 border-b border-gray-100 bg-white px-4 md:hidden'
                }
            >
                <ResponsiveNavigationMenu
                    items={groupNavigationItems}
                    activeId={currentTab}
                    ariaLabel={__('Group sections', 'iarf-network')}
                    moreLabel={__('More', 'iarf-network')}
                    routeKey={location.pathname}
                    onNavigate={(event, item) => {
                        const source = group.nav_items?.find(
                            (candidate) => candidate.slug === item.id,
                        );
                        if (
                            !item.href ||
                            !source?.is_native ||
                            shouldUseDocumentNavigation(item.href, location.pathname)
                        )
                            return;
                        event.preventDefault();
                        navigate(item.href);
                    }}
                />
            </div>

            <div className="relative z-20 hidden border-b border-gray-100 bg-white px-8 md:block">
                <ResponsiveNavigationMenu
                    items={groupNavigationItems}
                    activeId={currentTab}
                    ariaLabel={__('Group sections', 'iarf-network')}
                    routeKey={location.pathname}
                    onNavigate={(event, item) => {
                        const source = group.nav_items?.find(
                            (candidate) => candidate.slug === item.id,
                        );
                        if (
                            !item.href ||
                            !source?.is_native ||
                            shouldUseDocumentNavigation(item.href, location.pathname)
                        )
                            return;
                        event.preventDefault();
                        navigate(item.href);
                    }}
                />
            </div>
        </>
    );

    return (
        <div
            className={
                isTasksTab
                    ? 'iarf-group-view iarf-group-view--tasks pb-8'
                    : 'iarf-group-view max-w-[1100px] mx-auto pb-8'
            }
        >
            {showIdentityBar ? (
                <>
                    {/* IDENTITY BAR AND NAVIGATION */}
                    <div className="iarf-group-sticky-header sticky top-[72px] z-40 bg-white">
                        <GroupIdentityBar
                            group={group}
                            statusLabel={groupStatusLabel(group.status)}
                            isPrivateStatus={
                                group.status === 'private' || group.status === 'hidden'
                            }
                            showSearch={!isScopedGuest}
                            detailsOpen={groupDetailsOpen}
                            onToggleDetails={() => setGroupDetailsOpen((open) => !open)}
                        />
                        {!isScopedGuest &&
                            groupNavigationItems.length > 0 &&
                            renderGroupNavigation(true)}
                    </div>
                    {isGroupHome && (
                        <div
                            aria-hidden="true"
                            style={{
                                height: Math.max(
                                    0,
                                    reservedHeaderHeight - GROUP_IDENTITY_BAR_HEIGHT,
                                ),
                            }}
                        />
                    )}
                </>
            ) : (
                <>
                    {/* FULL HEADER */}
                    <div ref={fullHeaderRef} className="iarf-group-full-header relative z-40">
                        {groupHeader}
                    </div>
                    {!isScopedGuest &&
                        groupNavigationItems.length > 0 &&
                        renderGroupNavigation(false)}
                </>
            )}
            <div
                ref={sentinelRef}
                data-testid="group-header-sentinel"
                aria-hidden="true"
                className="h-px"
            />
            {showIdentityBar && groupDetailsOpen && (
                <div
                    id="group-details-panel"
                    className="px-4 pb-4 text-center sm:px-6 md:px-8 md:text-left"
                >
                    {groupDetailsContent}
                </div>
            )}

            {/* 3. CONTENT SWITCHER */}
            <div className="group-body animate-fade-in">
                {!isMeetingGuest && !isPollGuest && routeUnavailable ? (
                    <ProductState
                        kind="permission"
                        title={__('Section unavailable', 'iarf-network')}
                        message={__(
                            'This section is not enabled for this group, or your account does not have access to it.',
                            'iarf-network',
                        )}
                        actions={
                            <Link
                                to={`${ROOT}/groups/${slug || ''}`}
                                className="font-bold text-primary"
                            >
                                {__('Return to group home', 'iarf-network')}
                            </Link>
                        }
                    />
                ) : isLegacyRoute ? (
                    <LegacyContent />
                ) : (
                    <Outlet
                        context={{
                            group,
                            accessMode,
                            sharedTopicContext: topicAccessQuery.data || null,
                            sharedPollContext: pollAccessQuery.data || null,
                        }}
                    />
                )}
            </div>
        </div>
    );
}
