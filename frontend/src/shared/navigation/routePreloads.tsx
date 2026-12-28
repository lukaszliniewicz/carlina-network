import React from 'react';
import { loadChunkSpeculatively, loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { stripRoutePrefix } from './prefixedRoutes';
import { ROUTE_PREFIX } from './routePrefix';
import { loadTranslationPart } from '@/shared/i18n/translationParts';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

type LazyLoader<T extends React.ComponentType> = () => Promise<{ default: T }>;
type PreloadableLazy<T extends React.ComponentType> = React.LazyExoticComponent<T> & {
    preload: () => Promise<void>;
};

const lazyWithPreload = <T extends React.ComponentType>(loader: LazyLoader<T>) => {
    let promise: Promise<{ default: T }> | null = null;
    const load = () => {
        if (!promise) promise = loadChunkWithRecovery(loader);
        return promise;
    };

    const Component = React.lazy(load) as PreloadableLazy<T>;
    Component.preload = async () => {
        if (promise) return;
        const module = await loadChunkSpeculatively(loader);
        if (module && !promise) promise = Promise.resolve(module);
    };
    return Component;
};

/**
 * Starts the feature's translations and its module together, and resolves with the module once both are in, so the
 * screen draws with them. No route module calls a translation function while it evaluates (checked by
 * scripts/i18n-partition.test.mjs), so nothing reads a catalogue before its part arrives.
 */
const inPart =
    <M,>(part: string, loader: () => Promise<M>) =>
    () =>
        Promise.all([loadTranslationPart(part), loader()]).then(([, loaded]) => loaded);

const moduleActivityFeed = inPart(
    'activity',
    () => import('@/features/activity/pages/ActivityFeed'),
);
const moduleSingleActivity = inPart(
    'activity',
    () => import('@/features/activity/pages/SingleActivity'),
);
const moduleFeedView = inPart('activity', () => import('@/features/activity/pages/FeedView'));
const moduleGroupView = inPart('groups', () => import('@/features/groups/pages/GroupView'));
const moduleGroupCreate = inPart('groups', () => import('@/features/groups/pages/GroupCreate'));
const moduleGroupsList = inPart('groups', () => import('@/features/groups/pages/GroupsList'));
const moduleGroupManage = inPart('groups', () => import('@/features/groups/pages/GroupManage'));
const moduleGroupEvents = inPart('groups', () => import('@/features/groups/pages/GroupEvents'));
const moduleGroupMeetings = inPart('groups', () => import('@/features/groups/pages/GroupMeetings'));
const moduleGroupRoster = inPart('groups', () => import('@/features/groups/pages/GroupRoster'));
const moduleGroupTasks = inPart('groups', () => import('@/features/groups/pages/GroupTasks'));
const moduleGroupWorkLogs = inPart('groups', () => import('@/features/groups/pages/GroupWorkLogs'));
const moduleGroupCustomPage = inPart(
    'groups',
    () => import('@/features/groups/pages/GroupCustomPage'),
);
const moduleGroupDocuments = inPart(
    'groups',
    () => import('@/features/groups/pages/GroupDocuments'),
);
const moduleGroupDiscussion = inPart(
    'groups',
    () => import('@/features/groups/pages/GroupDiscussion'),
);
const moduleGroupMembers = inPart('groups', () => import('@/features/groups/pages/GroupMembers'));
const moduleGroupEmailSettings = inPart(
    'groups',
    () => import('@/features/groups/pages/GroupEmailSettings'),
);
const moduleGroupLibrary = inPart('groups', () => import('@/features/groups/pages/GroupLibrary'));
const moduleMessages = inPart('messaging', () => import('@/features/messaging/pages/Messages'));
const moduleMembersList = inPart(
    'directory',
    () => import('@/features/directory/pages/MembersList'),
);
const moduleMemberView = inPart('directory', () => import('@/features/directory/pages/MemberView'));
const moduleMemberTasks = inPart(
    'directory',
    () => import('@/features/directory/pages/MemberTasks'),
);
const moduleMemberTours = inPart(
    'directory',
    () => import('@/features/directory/pages/MemberTours'),
);
const moduleAdminDocuments = inPart(
    'directory',
    () => import('@/features/directory/pages/AdminDocuments'),
);
const moduleSignUps = inPart('directory', () => import('@/features/directory/pages/SignUps'));
const moduleReports = inPart('directory', () => import('@/features/reports/ReportsPage'));
const moduleAdminUsers = inPart('directory', () => import('@/features/directory/pages/AdminUsers'));
const moduleAdminProfiles = inPart(
    'directory',
    () => import('@/features/directory/pages/AdminProfiles'),
);
const moduleAdminMemberTypes = inPart(
    'directory',
    () => import('@/features/directory/pages/AdminMemberTypes'),
);
const moduleAdminGroupTypes = inPart(
    'directory',
    () => import('@/features/directory/pages/AdminGroupTypes'),
);
const moduleAdminFeeds = inPart('directory', () => import('@/features/directory/pages/AdminFeeds'));
const moduleAdminZoom = inPart('directory', () => import('@/features/directory/pages/AdminZoom'));
const moduleAdminEmail = inPart('directory', () => import('@/features/directory/pages/AdminEmail'));
const moduleAdminContacts = inPart(
    'groups',
    () => import('@/features/groups/contacts/AdminContactsPage'),
);
const moduleAdminStats = inPart('directory', () => import('@/features/directory/pages/AdminStats'));
const moduleAdminRedirects = inPart(
    'directory',
    () => import('@/features/directory/pages/AdminRedirects'),
);
const moduleRegister = inPart('directory', () => import('@/features/directory/pages/Register'));
const moduleGoogleOnboarding = inPart(
    'directory',
    () => import('@/features/directory/pages/GoogleOnboarding'),
);
const moduleSubmitArticle = inPart(
    'directory',
    () => import('@/features/directory/pages/SubmitArticle'),
);
const moduleMemberMeetings = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberMeetings'),
);
const moduleMemberProfile = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberProfile'),
);
const moduleMemberActivity = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberActivity'),
);
const moduleMemberGroups = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberGroups'),
);
const moduleMemberFriends = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberFriends'),
);
const moduleMemberLibrary = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberLibrary'),
);
const moduleMemberNotifications = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberNotifications'),
);
const moduleMemberPrivacySettings = inPart(
    'directory',
    () => import('@/features/directory/components/member-tabs/MemberPrivacySettings'),
);
const moduleGroupPolls = inPart('groups', () => import('@/features/groups/pages/GroupPolls'));
const moduleGroupContacts = inPart('groups', () => import('@/features/groups/pages/GroupContacts'));
const modulePublicPollPage = inPart('polls', () => import('@/features/polls/pages/PublicPollPage'));
const moduleGuestRosterPage = inPart(
    'groups',
    () => import('@/features/groups/pages/GuestRosterPage'),
);
const moduleCourseList = inPart('lms', () => import('@/features/lms/pages/CourseCatalog/index'));
const moduleCourseCreationWorkspace = inPart(
    'lms',
    () => import('@/features/lms/pages/CourseManagementWorkspace/CourseCreationWorkspace'),
);
const moduleCourseView = inPart('lms', () => import('@/features/lms/pages/CourseView/index'));
const moduleCourseManagementWorkspace = inPart(
    'lms',
    () => import('@/features/lms/pages/CourseManagementWorkspace/index'),
);
const moduleCourseAssessmentAttempt = inPart(
    'lms',
    () => import('@/features/lms/pages/CourseAssessmentAttempt/index'),
);
const moduleCourseAssessmentPreview = inPart(
    'lms',
    () => import('@/features/lms/pages/CourseAssessmentPreview/index'),
);
const modulePersonalCalendar = inPart(
    'calendar',
    () => import('@/features/calendar/pages/PersonalCalendar'),
);
const moduleTranslations = inPart(
    'translations',
    () => import('@/features/translations/TranslationsPage'),
);

export const ActivityFeed = lazyWithPreload(moduleActivityFeed);
export const SingleActivity = lazyWithPreload(moduleSingleActivity);
export const FeedView = lazyWithPreload(moduleFeedView);
export const GroupView = lazyWithPreload(moduleGroupView);
export const GroupCreate = lazyWithPreload(moduleGroupCreate);
export const GroupsList = lazyWithPreload(moduleGroupsList);
export const GroupManage = lazyWithPreload(moduleGroupManage);
export const GroupEvents = lazyWithPreload(moduleGroupEvents);
export const GroupMeetings = lazyWithPreload(moduleGroupMeetings);
export const GroupRoster = lazyWithPreload(moduleGroupRoster);
export const GroupTasks = lazyWithPreload(moduleGroupTasks);
export const GroupWorkLogs = lazyWithPreload(moduleGroupWorkLogs);
export const GroupCustomPage = lazyWithPreload(moduleGroupCustomPage);
export const GroupDocuments = lazyWithPreload(moduleGroupDocuments);
export const GroupDiscussion = lazyWithPreload(moduleGroupDiscussion);
export const GroupMembers = lazyWithPreload(moduleGroupMembers);
export const GroupEmailSettings = lazyWithPreload(moduleGroupEmailSettings);
export const GroupLibrary = lazyWithPreload(moduleGroupLibrary);
export const Messages = lazyWithPreload(moduleMessages);
export const MembersList = lazyWithPreload(moduleMembersList);
export const MemberView = lazyWithPreload(moduleMemberView);
export const MemberTasks = lazyWithPreload(moduleMemberTasks);
export const MemberTours = lazyWithPreload(moduleMemberTours);
export const AdminDocuments = lazyWithPreload(moduleAdminDocuments);
export const SignUps = lazyWithPreload(moduleSignUps);
export const ReportsPage = lazyWithPreload(moduleReports);
export const AdminUsers = lazyWithPreload(moduleAdminUsers);
export const AdminProfiles = lazyWithPreload(moduleAdminProfiles);
export const AdminMemberTypes = lazyWithPreload(moduleAdminMemberTypes);
export const AdminGroupTypes = lazyWithPreload(moduleAdminGroupTypes);
export const AdminFeeds = lazyWithPreload(moduleAdminFeeds);
export const AdminZoom = lazyWithPreload(moduleAdminZoom);
export const AdminEmail = lazyWithPreload(moduleAdminEmail);
export const AdminContacts = lazyWithPreload(moduleAdminContacts);
export const AdminStats = lazyWithPreload(moduleAdminStats);
export const AdminRedirects = lazyWithPreload(moduleAdminRedirects);
export const Register = lazyWithPreload(moduleRegister);
export const GoogleOnboarding = lazyWithPreload(moduleGoogleOnboarding);
export const SubmitArticle = lazyWithPreload(moduleSubmitArticle);
export const MemberMeetings = lazyWithPreload(() =>
    moduleMemberMeetings().then((module) => ({ default: module.MemberMeetings })),
);
export const MemberProfile = lazyWithPreload(() =>
    moduleMemberProfile().then((module) => ({ default: module.MemberProfile })),
);
export const MemberActivity = lazyWithPreload(() =>
    moduleMemberActivity().then((module) => ({ default: module.MemberActivity })),
);
export const MemberGroups = lazyWithPreload(() =>
    moduleMemberGroups().then((module) => ({ default: module.MemberGroups })),
);
export const MemberFriends = lazyWithPreload(() =>
    moduleMemberFriends().then((module) => ({ default: module.MemberFriends })),
);
export const MemberBookmarks = lazyWithPreload(() =>
    moduleMemberLibrary().then((module) => ({ default: module.MemberBookmarks })),
);
export const MemberLibrary = lazyWithPreload(() =>
    moduleMemberLibrary().then((module) => ({ default: module.MemberLibrary })),
);
export const MemberNotifications = lazyWithPreload(() =>
    moduleMemberNotifications().then((module) => ({ default: module.MemberNotifications })),
);
export const MemberSettings = lazyWithPreload(() =>
    moduleMemberPrivacySettings().then((module) => ({ default: module.MemberSettings })),
);
export const PrivacySelfService = lazyWithPreload(() =>
    moduleMemberPrivacySettings().then((module) => ({ default: module.PrivacySelfService })),
);
export const GroupPolls = lazyWithPreload(moduleGroupPolls);
export const GroupContacts = lazyWithPreload(moduleGroupContacts);
export const PublicPollPage = lazyWithPreload(modulePublicPollPage);
export const GuestRosterPage = lazyWithPreload(moduleGuestRosterPage);
export const CourseList = lazyWithPreload(moduleCourseList);
export const CourseCreationWorkspace = lazyWithPreload(moduleCourseCreationWorkspace);
export const CourseView = lazyWithPreload(moduleCourseView);
export const CourseManagementWorkspace = lazyWithPreload(moduleCourseManagementWorkspace);
export const CourseAssessmentAttempt = lazyWithPreload(moduleCourseAssessmentAttempt);
export const CourseAssessmentPreview = lazyWithPreload(moduleCourseAssessmentPreview);
export const PersonalCalendar = lazyWithPreload(modulePersonalCalendar);
export const TranslationsPage = lazyWithPreload(moduleTranslations);

interface PreloadableRoute {
    preload: () => Promise<unknown>;
}

const preload = (...loaders: PreloadableRoute[]) => {
    loaders.forEach((loader) => {
        void loader.preload();
    });
};

const toPathname = (href: string) => {
    try {
        return new URL(href, window.location.origin).pathname;
    } catch {
        return href.split(/[?#]/)[0] || '';
    }
};

const stripRoot = (pathname: string) => {
    // A language-prefixed page's links carry its prefix; its routes do not.
    const normalized = stripRoutePrefix(pathname, ROUTE_PREFIX).replace(/\/+$/, '') || '/';
    if (normalized === ROOT) return '/';
    if (normalized.startsWith(`${ROOT}/`)) return normalized.slice(ROOT.length);
    return normalized;
};

export const preloadNetworkRoute = (href: string) => {
    const pathname = toPathname(href);
    const path = stripRoot(pathname);

    if (path === '/' || path === '/activity') return preload(ActivityFeed);
    if (path.startsWith('/activity/')) return preload(SingleActivity);
    if (path === '/groups') return preload(GroupsList);
    if (path === '/groups/create') return preload(GroupCreate);
    if (path.startsWith('/groups/')) {
        preload(GroupView);
        if (path.includes('/meetings')) return preload(GroupMeetings);
        if (path.includes('/members')) return preload(GroupMembers);
        if (path.includes('/manage')) return preload(GroupManage);
        if (path.includes('/email')) return preload(GroupEmailSettings);
        if (path.includes('/events')) return preload(GroupEvents);
        if (path.includes('/polls')) return preload(GroupPolls);
        if (path.includes('/address-book')) return preload(GroupContacts);
        if (path.includes('/roster')) return preload(GroupRoster);
        if (path.includes('/tasks')) return preload(GroupTasks);
        if (path.includes('/work-logs')) return preload(GroupWorkLogs);
        if (path.includes('/library')) return preload(GroupLibrary);
        if (path.includes('/documents')) return preload(GroupDocuments);
        return preload(GroupDiscussion);
    }
    if (path === '/messages') return preload(Messages);
    if (path === '/calendar') return preload(PersonalCalendar);
    if (path === '/translations') return preload(TranslationsPage);
    if (path === '/members') return preload(MembersList);
    if (path === '/privacy') return preload(PrivacySelfService);
    if (path.startsWith('/members/')) {
        preload(MemberView);
        if (path.includes('/calendar')) return preload(PersonalCalendar);
        if (path.includes('/tours')) return preload(MemberTours);
        if (path.includes('/activity')) return preload(MemberActivity);
        if (path.includes('/friends')) return preload(MemberFriends);
        if (path.includes('/groups/shared-meetings') || path.includes('/meetings'))
            return preload(MemberMeetings);
        if (path.includes('/groups')) return preload(MemberGroups);
        if (path.includes('/bookmarks')) return preload(MemberBookmarks);
        if (path.includes('/library')) return preload(MemberLibrary);
        if (path.includes('/tasks')) return preload(MemberTasks);
        if (path.includes('/settings')) return preload(MemberSettings);
        if (path.includes('/notifications')) return preload(MemberNotifications);
        return preload(MemberProfile);
    }
    if (path === '/submit-content') return preload(SubmitArticle);
    if (path.startsWith('/poll/')) return preload(PublicPollPage);
    if (path.startsWith('/roster/share/')) return preload(GuestRosterPage);
    if (path === '/courses') return preload(CourseList);
    if (path === '/courses/create') return preload(CourseCreationWorkspace);
    if (/^\/courses\/[^/]+\/manage\/assessments\/\d+\/preview$/.test(path))
        return preload(CourseAssessmentPreview);
    if (/^\/courses\/[^/]+\/manage(?:\/|$)/.test(path)) return preload(CourseManagementWorkspace);
    if (/^\/courses\/[^/]+\/work\/[^/]+/.test(path)) return preload(CourseAssessmentAttempt);
    if (/^\/courses\/[^/]+\/edit/.test(path)) return preload(CourseManagementWorkspace);
    if (path.startsWith('/courses/')) return preload(CourseView);
    if (path === '/sign-ups') return preload(SignUps);
    if (path === '/reports') return preload(ReportsPage);
    if (path === '/admin/documents') return preload(AdminDocuments);
    if (path === '/admin/users') return preload(AdminUsers);
    if (path === '/admin/profiles') return preload(AdminProfiles);
    if (path === '/admin/member-types') return preload(AdminMemberTypes);
    if (path === '/admin/group-types') return preload(AdminGroupTypes);
    if (path === '/admin/feeds') return preload(AdminFeeds);
    if (path === '/admin/zoom') return preload(AdminZoom);
    if (path === '/admin/email') return preload(AdminEmail);
    if (path === '/admin/contacts' || path.startsWith('/admin/contacts/'))
        return preload(AdminContacts);
    if (path === '/admin/stats') return preload(AdminStats);
    if (path === '/admin/redirects') return preload(AdminRedirects);
    if (path === '/register' || pathname === '/register') return preload(Register);
    if (path === '/google-onboarding') return preload(GoogleOnboarding);
};

export const installRouteIntentPreloader = () => {
    // Intent preloading covers hover, focus and touch. Whole routes are not idle-warmed:
    // Activity and admin chunks include editor and chart code, and warming them grew
    // logged-in memory on pages that never opened those routes.
    const seen = new Set<string>();
    const preloadFromEvent = (event: Event) => {
        const target = event.target instanceof Element ? event.target : null;
        const anchor = target?.closest('a[href]') as HTMLAnchorElement | null;
        if (!anchor) return;

        const url = new URL(anchor.href, window.location.origin);
        if (url.origin !== window.location.origin) return;
        if (seen.has(url.href)) return;

        seen.add(url.href);
        preloadNetworkRoute(`${url.pathname}${url.search}${url.hash}`);
    };

    document.addEventListener('pointerover', preloadFromEvent, { passive: true });
    document.addEventListener('focusin', preloadFromEvent);
    document.addEventListener('touchstart', preloadFromEvent, { passive: true });

    return () => {
        document.removeEventListener('pointerover', preloadFromEvent);
        document.removeEventListener('focusin', preloadFromEvent);
        document.removeEventListener('touchstart', preloadFromEvent);
    };
};
