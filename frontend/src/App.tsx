import React, { Suspense, use, useEffect } from 'react';
import {
    BrowserRouter,
    Routes,
    Route,
    Navigate,
    MemoryRouter,
    Link,
    useNavigate,
    useLocation,
    useParams,
} from 'react-router';
import type { NavigateOptions } from 'react-router';
import { QueryClientProvider } from '@tanstack/react-query';

// Shared / Common
import Layout from '@/shared/components/Layout';
import { SocketProvider } from '@/shared/context/SocketContext';
import { UndoProvider } from '@/shared/context/UndoContext';
import { useAnalytics } from '@/shared/hooks/useAnalytics';
import Icon from './shared/components/Icon';
import { RouteSuspenseFallback } from '@/shared/components/RouteLoading';
import { RouteLoadingSessionProvider } from '@/shared/components/RouteLoadingSessionProvider';
import type { RouteLoadingSeed } from '@/shared/components/routeLoadingContract';
import { RouteLoadingLifecycleContext } from '@/shared/components/routeLoadingContext';
import { createNetworkQueryClient } from '@/shared/query/createNetworkQueryClient';
import RealtimeBridge from '@/shared/realtime/RealtimeBridge';
import { syncBrowserUserBoundary } from '@/shared/utils/browserPrivacy';
import { resumeBrowserAlertsOnBoot } from '@/shared/push/resumeBrowserAlertsOnBoot';
import { syncDeviceTimezone } from '@/shared/utils/deviceTimezoneSync';
import ProductState from '@/shared/components/ProductState';
import AddressWaiting from '@/features/directory/registration/AddressWaiting';
import NotFoundPage, {
    GroupNotFoundPage,
    MemberNotFoundPage,
} from '@/shared/components/NotFoundPage';
import { __, sprintf } from './shared/i18n/wordpress';
import { networkName } from './shared/utils/networkIdentity';
import { getSafeNavigationHref } from '@/shared/navigation/safeNavigation';
import { getGuideUrl } from '@/shared/navigation/guideUrl';
import { MEMBER_SUBPAGE_REDIRECTS } from '@/features/directory/memberSubpageRedirects';
import PrefixedRouteGuard from '@/shared/navigation/PrefixedRouteGuard';
import { PREFIXED_CATALOGUE, ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import { ErrorBoundary } from '@/shared/components/ErrorBoundaries';
import { followLinkOutOfEmbed } from '@/shared/navigation/embedLinks';
import {
    ActivityFeed,
    SingleActivity,
    FeedView,
    GroupView,
    GroupCreate,
    GroupsList,
    GroupManage,
    GroupEvents,
    GroupMeetings,
    GroupRoster,
    GroupTasks,
    GroupWorkLogs,
    GroupCustomPage,
    GroupDocuments,
    GroupDiscussion,
    GroupMembers,
    GroupEmailSettings,
    GroupLibrary,
    Messages,
    MembersList,
    MemberView,
    MemberTasks,
    MemberTours,
    AdminDocuments,
    AdminUsers,
    SignUps,
    ReportsPage,
    AdminProfiles,
    AdminMemberTypes,
    AdminGroupTypes,
    AdminFeeds,
    AdminZoom,
    AdminEmail,
    AdminContacts,
    AdminStats,
    AdminRedirects,
    Register,
    GoogleOnboarding,
    SubmitArticle,
    MemberMeetings,
    MemberProfile,
    MemberActivity,
    MemberGroups,
    MemberFriends,
    MemberBookmarks,
    MemberLibrary,
    MemberNotifications,
    MemberSettings,
    PrivacySelfService,
    GroupPolls,
    GroupContacts,
    PublicPollPage,
    GuestRosterPage,
    CourseList,
    CourseCreationWorkspace,
    CourseView,
    CourseManagementWorkspace,
    CourseAssessmentAttempt,
    CourseAssessmentPreview,
    PersonalCalendar,
    TranslationsPage,
    installRouteIntentPreloader,
} from '@/shared/navigation/routePreloads';

const NavigationListener = (): React.ReactElement | null => {
    const navigate = useNavigate();
    const loadingLifecycle = use(RouteLoadingLifecycleContext);
    if (!loadingLifecycle)
        throw new Error('NavigationListener must be rendered inside RouteLoadingSessionProvider.');

    useEffect(() => {
        const handleCustomNav = (event: Event) => {
            const { path, options } =
                (event as CustomEvent<{ path?: string; options?: NavigateOptions }>).detail || {};
            if (path) {
                // BrowserRouter is explicitly transition-enabled below. Do not let a
                // document-level imperative event force a synchronous teardown of the
                // currently revealed route before its destination can commit.
                loadingLifecycle.beginClientNavigation(path);
                React.startTransition(() => navigate(path, { ...options, flushSync: false }));
            }
        };

        window.addEventListener('iarf-app-navigate', handleCustomNav);

        return () => window.removeEventListener('iarf-app-navigate', handleCustomNav);
    }, [loadingLifecycle, navigate]);

    return null;
};

const queryClient = createNetworkQueryClient();
const settings = window.IARF_Settings || {
    base_path: '/',
    app_root: '/network',
    approval_status: 'approved',
};
const ROOT = settings.app_root || '/network';
const approvalStatus = String(settings.approval_status || 'approved').toLowerCase();
const capabilityActions = settings.capabilities?.actions || {};
const LOGIN_URL = getSafeNavigationHref(
    settings.login_url,
    '/wp-login.php',
    window.location.origin,
);
const REGISTER_URL = getSafeNavigationHref(
    settings.register_url,
    '/register',
    window.location.origin,
);

/**
 * A language-prefixed LMS page routes under its prefix: the basename keeps
 * the router's paths bare, so route definitions, `<Link to>` and navigate()
 * are unchanged, while hrefs and the address keep `/<language>`. Only moves
 * within one course's learner pages route in the app; the guard sends any
 * other location change to the document that owns it.
 */
const RouterBoundary = ({ children }: { children: React.ReactNode }) =>
    ROUTE_PREFIX ? (
        <BrowserRouter basename={`/${ROUTE_PREFIX}`} useTransitions>
            <PrefixedRouteGuard
                language={ROUTE_PREFIX}
                appRoot={ROOT}
                prefixedCatalogue={PREFIXED_CATALOGUE}
            />
            {children}
        </BrowserRouter>
    ) : (
        <BrowserRouter basename={settings.base_path} useTransitions>
            {children}
        </BrowserRouter>
    );

interface RouteGuardProps {
    children: React.ReactNode;
}

interface CapabilityRouteProps extends RouteGuardProps {
    capability: string;
}

const AccountAccessNotice = () => {
    const isPending = approvalStatus === 'pending';
    const waiting = window.IARF_Settings?.address_confirmation;
    if (isPending && waiting?.state === 'unconfirmed') return <AddressWaiting waiting={waiting} />;
    const support = window.IARF_Settings?.support_contact;
    const guideUrl = isPending ? getGuideUrl() : '';
    return (
        <ProductState
            kind={isPending ? 'pending' : 'suspended'}
            title={
                isPending
                    ? __('Account Pending Approval', 'iarf-network')
                    : __('Account Access Restricted', 'iarf-network')
            }
            message={
                isPending
                    ? __(
                          'Thanks for registering. Your account is being reviewed. Member features will become available after approval.',
                          'iarf-network',
                      )
                    : __(
                          'This account cannot currently use member features. Please contact the site administrator if you believe this is a mistake.',
                          'iarf-network',
                      )
            }
            actions={
                <>
                    {guideUrl && (
                        <a href={guideUrl} className="text-primary font-bold hover:underline">
                            {sprintf(
                                /* translators: %s: name of the network. */
                                __('See how the %s works', 'iarf-network'),
                                networkName(),
                            )}
                        </a>
                    )}
                    <Link to={`${ROOT}/courses`} className="text-primary font-bold hover:underline">
                        {__('Browse public learning', 'iarf-network')}
                    </Link>
                    <Link to={`${ROOT}/privacy`} className="text-primary font-bold hover:underline">
                        {__('Manage personal data', 'iarf-network')}
                    </Link>
                    {support && (
                        <a
                            href={`mailto:${support.email}`}
                            className="text-primary font-bold hover:underline"
                        >
                            {support.label}
                        </a>
                    )}
                </>
            }
        />
    );
};

const NotFound = () => (
    <NotFoundPage to={`${ROOT}/activity`} label={__('Return to Network', 'iarf-network')} />
);

// Stage 1 containment: the server remains authoritative; this guard makes the
// corresponding pending/suspended browser state explicit and non-interactive.
const ProtectedRoute = ({ children }: RouteGuardProps) => {
    const location = useLocation();
    if (approvalStatus !== 'approved') return <AccountAccessNotice />;
    if (
        settings.profile_completion_required === true &&
        !location.pathname.startsWith(`${ROOT}/admin/`)
    )
        return <Navigate to={`${ROOT}/google-onboarding`} replace />;
    if (location.pathname.startsWith(`${ROOT}/admin/`)) {
        return <CapabilityRoute capability="manage_site">{children}</CapabilityRoute>;
    }
    return children;
};

const AuthenticatedRoute = ({ children }: RouteGuardProps) => {
    if (Number(settings.user_id) > 0) return children;

    return (
        <div className="max-w-xl mx-auto py-20 px-4 text-center">
            <div className="bg-white border border-gray-200 rounded-xl p-8 shadow-sm">
                <Icon name="user-lock" className="text-4xl text-primary mb-4" />
                <h2 className="text-2xl font-bold text-gray-800 mb-2">
                    {__('Sign in required', 'iarf-network')}
                </h2>
                <p className="text-gray-600 mb-6">
                    {sprintf(
                        /* translators: %s: name of the network. */
                        __(
                            'You need an account on the %s to manage learning content.',
                            'iarf-network',
                        ),
                        networkName(),
                    )}
                </p>
                <div className="flex flex-wrap justify-center gap-3">
                    <a
                        href={LOGIN_URL}
                        className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white no-underline"
                    >
                        {__('Sign in', 'iarf-network')}
                    </a>
                    {settings.sign_up_offered !== false && (
                        <a
                            href={REGISTER_URL}
                            className="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-bold text-primary no-underline"
                        >
                            {__('Create an account', 'iarf-network')}
                        </a>
                    )}
                </div>
            </div>
        </div>
    );
};

const CapabilityRoute = ({ capability, children }: CapabilityRouteProps) => {
    const decision = capabilityActions?.[capability];
    if (decision?.allowed) return children;

    return (
        <ProductState
            kind="permission"
            title={__('This feature is not available', 'iarf-network')}
            message={__(
                'Your current account role does not allow this action. If you believe this is unexpected, contact an administrator.',
                'iarf-network',
            )}
            actions={
                <Link to={`${ROOT}/activity`} className="font-bold text-primary hover:underline">
                    {__('Return to Network', 'iarf-network')}
                </Link>
            }
        />
    );
};

const OwnProfileCalendarRoute = () => {
    const { slug = '' } = useParams();
    const location = useLocation();
    const ownSlug = String(settings.user_slug || '');
    if (!ownSlug || slug.toLocaleLowerCase() !== ownSlug.toLocaleLowerCase()) {
        return (
            <Navigate
                to={`${ROOT}/members/${encodeURIComponent(ownSlug)}/calendar${location.search}${location.hash}`}
                replace
            />
        );
    }
    return (
        <AuthenticatedRoute>
            <PersonalCalendar />
        </AuthenticatedRoute>
    );
};

/** Preserve old bookmarks while retiring the standalone course editor. */
const LegacyCourseEditorRedirect = () => {
    const { id = '' } = useParams();
    const location = useLocation();
    if (!id) return <Navigate to={`${ROOT}/courses`} replace />;
    const params = new URLSearchParams(location.search);
    const module = params.get('workspace') === 'translations' ? 'translations' : 'content';
    params.delete('workspace');
    const remaining = params.toString();
    const target = `${ROOT}/courses/${encodeURIComponent(id)}/manage/${module}${remaining ? `?${remaining}` : ''}${location.hash || ''}`;
    return <Navigate to={target} replace />;
};

/** An error stays on its page: going to another page clears it. */
function RouteErrorBoundary({ children }: { children: React.ReactNode }) {
    const { pathname } = useLocation();
    return <ErrorBoundary resetKey={pathname}>{children}</ErrorBoundary>;
}

function AppContents({
    initialMode,
    initialTag,
    initialSlug,
    initialTheme,
}: {
    initialMode?: string;
    initialTag?: string;
    initialSlug?: string;
    initialTheme?: string;
} = {}) {
    useEffect(() => {
        syncBrowserUserBoundary(settings.user_id);
        resumeBrowserAlertsOnBoot();
        void syncDeviceTimezone(settings);
    }, []);

    useEffect(() => {
        if (initialMode) return undefined;

        const cleanupIntentPreload = installRouteIntentPreloader();

        return () => {
            cleanupIntentPreload();
        };
    }, [initialMode]);

    if (initialMode === 'feed') {
        return (
            <QueryClientProvider client={queryClient}>
                <UndoProvider>
                    <BrowserRouter basename={settings.base_path} useTransitions>
                        <div
                            className="contents"
                            onClickCapture={(event) =>
                                followLinkOutOfEmbed(
                                    event,
                                    (pathname) => pathname === window.location.pathname,
                                )
                            }
                        >
                            <ErrorBoundary>
                                <Suspense fallback={<RouteSuspenseFallback />}>
                                    <FeedView tag={initialTag} />
                                </Suspense>
                            </ErrorBoundary>
                        </div>
                    </BrowserRouter>
                </UndoProvider>
            </QueryClientProvider>
        );
    }

    if (initialMode === 'theme_embed') {
        return (
            <QueryClientProvider client={queryClient}>
                <UndoProvider>
                    <MemoryRouter initialEntries={[`${ROOT}/activity?theme=${initialTheme}`]}>
                        <div
                            className="contents"
                            onClickCapture={(event) =>
                                followLinkOutOfEmbed(
                                    event,
                                    (pathname) => pathname === `${ROOT}/activity`,
                                )
                            }
                        >
                            <ErrorBoundary>
                                <Suspense fallback={<RouteSuspenseFallback />}>
                                    <Routes>
                                        <Route
                                            path={`${ROOT}/activity`}
                                            element={<ActivityFeed isEmbedded={true} />}
                                        />
                                    </Routes>
                                </Suspense>
                            </ErrorBoundary>
                        </div>
                    </MemoryRouter>
                </UndoProvider>
            </QueryClientProvider>
        );
    }

    if (initialMode === 'group_embed') {
        return (
            <QueryClientProvider client={queryClient}>
                <UndoProvider>
                    <MemoryRouter initialEntries={[`${ROOT}/groups/${initialSlug}`]}>
                        <div
                            className="contents"
                            onClickCapture={(event) =>
                                followLinkOutOfEmbed(
                                    event,
                                    (pathname) =>
                                        pathname === `${ROOT}/groups/${initialSlug}` ||
                                        pathname.startsWith(`${ROOT}/groups/${initialSlug}/`),
                                )
                            }
                        >
                            <ErrorBoundary>
                                <Suspense fallback={<RouteSuspenseFallback />}>
                                    <Routes>
                                        <Route
                                            path={`${ROOT}/groups/:slug/*`}
                                            element={<GroupView />}
                                        >
                                            <Route index element={<GroupDiscussion />} />
                                            <Route path="home" element={<GroupDiscussion />} />
                                            <Route path="members" element={<GroupMembers />} />
                                            <Route path="manage" element={<GroupManage />} />
                                            <Route path="email" element={<GroupEmailSettings />} />
                                            <Route path="events" element={<GroupEvents />} />
                                            <Route path="meetings/*" element={<GroupMeetings />} />
                                            <Route path="polls" element={<GroupPolls />} />
                                            <Route
                                                path="address-book/*"
                                                element={<GroupContacts />}
                                            />
                                            <Route path="roster" element={<GroupRoster />} />
                                            <Route path="tasks" element={<GroupTasks />} />
                                            <Route path="work-logs" element={<GroupWorkLogs />} />
                                            <Route path="library" element={<GroupLibrary />} />
                                            <Route
                                                path="documents/*"
                                                element={<GroupDocuments />}
                                            />
                                            <Route path=":tab" element={<GroupCustomPage />} />
                                            <Route
                                                path="*"
                                                element={<GroupNotFoundPage root={ROOT} />}
                                            />
                                        </Route>
                                    </Routes>
                                </Suspense>
                            </ErrorBoundary>
                        </div>
                    </MemoryRouter>
                </UndoProvider>
            </QueryClientProvider>
        );
    }

    return (
        <QueryClientProvider client={queryClient}>
            <UndoProvider>
                <RouterBoundary>
                    <SocketProvider>
                        <RealtimeBridge surface="app" />
                        <NavigationListener />
                        <Layout>
                            <RouteErrorBoundary>
                                <Suspense fallback={<RouteSuspenseFallback />}>
                                    <Routes>
                                        <Route
                                            path={ROOT}
                                            element={
                                                <ProtectedRoute>
                                                    <Navigate to={`${ROOT}/activity`} replace />
                                                </ProtectedRoute>
                                            }
                                        />

                                        <Route
                                            path={`${ROOT}/groups`}
                                            element={
                                                <ProtectedRoute>
                                                    <GroupsList />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/groups/create`}
                                            element={
                                                <ProtectedRoute>
                                                    <CapabilityRoute capability="create_group">
                                                        <GroupCreate />
                                                    </CapabilityRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/digest`}
                                            element={
                                                <ProtectedRoute>
                                                    <Navigate
                                                        to={`${ROOT}/activity?digest=signup`}
                                                        replace
                                                    />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/activity`}
                                            element={
                                                <ProtectedRoute>
                                                    <ActivityFeed />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/activity/:activityId`}
                                            element={
                                                <ProtectedRoute>
                                                    <SingleActivity />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/calendar`}
                                            element={
                                                <ProtectedRoute>
                                                    <AuthenticatedRoute>
                                                        <OwnProfileCalendarRoute />
                                                    </AuthenticatedRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/poll/:slug/:token`}
                                            element={<PublicPollPage />}
                                        />
                                        <Route
                                            path={`${ROOT}/roster/share/:token`}
                                            element={<GuestRosterPage />}
                                        />
                                        <Route
                                            path={`${ROOT}/privacy`}
                                            element={
                                                <AuthenticatedRoute>
                                                    <PrivacySelfService />
                                                </AuthenticatedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/translations`}
                                            // The page says who may review and how to sign in itself.
                                            element={<TranslationsPage />}
                                        />
                                        <Route
                                            path={`${ROOT}/submit-content`}
                                            element={
                                                <ProtectedRoute>
                                                    <CapabilityRoute capability="submit_content">
                                                        <SubmitArticle />
                                                    </CapabilityRoute>
                                                </ProtectedRoute>
                                            }
                                        />

                                        {/* LMS Routes */}
                                        <Route path={`${ROOT}/courses`} element={<CourseList />} />
                                        <Route
                                            path={`${ROOT}/courses/create`}
                                            element={
                                                <ProtectedRoute>
                                                    <AuthenticatedRoute>
                                                        <CapabilityRoute capability="manage_learning">
                                                            <CourseCreationWorkspace />
                                                        </CapabilityRoute>
                                                    </AuthenticatedRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id/edit`}
                                            element={
                                                <ProtectedRoute>
                                                    <AuthenticatedRoute>
                                                        <LegacyCourseEditorRedirect />
                                                    </AuthenticatedRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id/manage/assessments/:assessmentId/preview`}
                                            element={
                                                <ProtectedRoute>
                                                    <AuthenticatedRoute>
                                                        <CourseAssessmentPreview />
                                                    </AuthenticatedRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id/manage/*`}
                                            element={
                                                <ProtectedRoute>
                                                    <AuthenticatedRoute>
                                                        <CourseManagementWorkspace />
                                                    </AuthenticatedRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id/work/:placementId`}
                                            element={
                                                <ProtectedRoute>
                                                    <AuthenticatedRoute>
                                                        <CourseAssessmentAttempt />
                                                    </AuthenticatedRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        {/* Forwards to the next meeting (CourseJoinRedirect). */}
                                        <Route
                                            path={`${ROOT}/courses/:id/join`}
                                            element={<CourseView join />}
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id`}
                                            element={<CourseView />}
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id/content/:session`}
                                            element={<CourseView />}
                                        />
                                        {/* A course text's own page (lessons plan 6.3). */}
                                        <Route
                                            path={`${ROOT}/courses/:id/content/:session/text/:text`}
                                            element={<CourseView />}
                                        />
                                        <Route
                                            path={`${ROOT}/courses/:id/:tab`}
                                            element={<CourseView />}
                                        />

                                        <Route
                                            path={`${ROOT}/admin/documents`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminDocuments />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/sign-ups`}
                                            element={
                                                <ProtectedRoute>
                                                    <CapabilityRoute capability="review_sign_ups">
                                                        <SignUps />
                                                    </CapabilityRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/reports`}
                                            element={
                                                <ProtectedRoute>
                                                    <CapabilityRoute capability="handle_reports">
                                                        <ReportsPage />
                                                    </CapabilityRoute>
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/users`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminUsers />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/profiles`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminProfiles />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/member-types`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminMemberTypes />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/group-types`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminGroupTypes />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/feeds`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminFeeds />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/zoom`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminZoom />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/email`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminEmail />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/contacts`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminContacts />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/contacts/groups/:groupId`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminContacts />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/stats`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminStats />
                                                </ProtectedRoute>
                                            }
                                        />
                                        <Route
                                            path={`${ROOT}/admin/redirects`}
                                            element={
                                                <ProtectedRoute>
                                                    <AdminRedirects />
                                                </ProtectedRoute>
                                            }
                                        />

                                        <Route path="/register" element={<Register />} />
                                        <Route
                                            path={`${ROOT}/google-onboarding`}
                                            element={<GoogleOnboarding />}
                                        />

                                        {/* Standard App Route */}
                                        <Route
                                            path={`${ROOT}/groups/:slug/*`}
                                            element={
                                                <ProtectedRoute>
                                                    <GroupView />
                                                </ProtectedRoute>
                                            }
                                        >
                                            <Route index element={<GroupDiscussion />} />
                                            <Route path="home" element={<GroupDiscussion />} />
                                            <Route path="members" element={<GroupMembers />} />
                                            <Route path="manage" element={<GroupManage />} />
                                            <Route path="email" element={<GroupEmailSettings />} />
                                            <Route path="events" element={<GroupEvents />} />
                                            <Route path="meetings/*" element={<GroupMeetings />} />
                                            <Route path="polls" element={<GroupPolls />} />
                                            <Route
                                                path="address-book/*"
                                                element={<GroupContacts />}
                                            />
                                            <Route path="roster" element={<GroupRoster />} />
                                            <Route path="tasks" element={<GroupTasks />} />
                                            <Route path="work-logs" element={<GroupWorkLogs />} />
                                            <Route path="library" element={<GroupLibrary />} />
                                            <Route
                                                path="documents/*"
                                                element={<GroupDocuments />}
                                            />
                                            <Route path=":tab" element={<GroupCustomPage />} />
                                            <Route
                                                path="*"
                                                element={<GroupNotFoundPage root={ROOT} />}
                                            />
                                        </Route>

                                        {/* Legacy Route Matcher catches standard BuddyPress URLs such as
                                            /groups/slug/calendar and renders GroupView + LegacyContent. */}
                                        <Route
                                            path="/groups/:slug/*"
                                            element={
                                                <ProtectedRoute>
                                                    <GroupView />
                                                </ProtectedRoute>
                                            }
                                        >
                                            <Route index element={<GroupDiscussion />} />
                                            <Route path="home" element={<GroupDiscussion />} />
                                            <Route path="members" element={<GroupMembers />} />
                                            <Route path="manage" element={<GroupManage />} />
                                            <Route path="meetings/*" element={<GroupMeetings />} />
                                            <Route path="library" element={<GroupLibrary />} />
                                            <Route path="work-logs" element={<GroupWorkLogs />} />
                                            <Route
                                                path="address-book/*"
                                                element={<GroupContacts />}
                                            />
                                            <Route path=":tab" element={<GroupCustomPage />} />
                                            <Route
                                                path="*"
                                                element={<GroupNotFoundPage root={ROOT} />}
                                            />
                                        </Route>

                                        <Route
                                            path={`${ROOT}/messages`}
                                            element={
                                                <ProtectedRoute>
                                                    <Messages />
                                                </ProtectedRoute>
                                            }
                                        />

                                        <Route
                                            path={`${ROOT}/members`}
                                            element={
                                                <ProtectedRoute>
                                                    <MembersList />
                                                </ProtectedRoute>
                                            }
                                        />

                                        <Route
                                            path={`${ROOT}/members/:slug`}
                                            element={
                                                <ProtectedRoute>
                                                    <MemberView />
                                                </ProtectedRoute>
                                            }
                                        >
                                            <Route index element={<MemberProfile />} />
                                            <Route path="activity" element={<MemberActivity />} />
                                            <Route path="friends" element={<MemberFriends />} />
                                            {Object.entries(MEMBER_SUBPAGE_REDIRECTS).map(
                                                ([path, to]) => (
                                                    <Route
                                                        key={path}
                                                        path={path}
                                                        element={<Navigate to={to} replace />}
                                                    />
                                                ),
                                            )}
                                            <Route path="groups" element={<MemberGroups />} />
                                            {/* Groups shows invitations and shared topics itself. */}
                                            <Route
                                                path="groups/invites"
                                                element={<Navigate to="../groups" replace />}
                                            />
                                            <Route
                                                path="groups/shared-meetings"
                                                element={<Navigate to="../meetings" replace />}
                                            />
                                            <Route path="meetings" element={<MemberMeetings />} />
                                            <Route
                                                path="groups/shared-topics"
                                                element={
                                                    <Navigate
                                                        to="../groups#shared-topics"
                                                        replace
                                                    />
                                                }
                                            />
                                            <Route path="bookmarks" element={<MemberBookmarks />} />
                                            <Route
                                                path="calendar"
                                                element={<OwnProfileCalendarRoute />}
                                            />
                                            <Route
                                                path="tours"
                                                element={
                                                    <AuthenticatedRoute>
                                                        <MemberTours />
                                                    </AuthenticatedRoute>
                                                }
                                            />
                                            <Route path="library" element={<MemberLibrary />} />
                                            <Route path="tasks" element={<MemberTasks />} />
                                            <Route
                                                path="notifications"
                                                element={<MemberNotifications />}
                                            />
                                            <Route path="settings/*" element={<MemberSettings />} />
                                            <Route
                                                path="*"
                                                element={<MemberNotFoundPage root={ROOT} />}
                                            />
                                        </Route>

                                        <Route path="*" element={<NotFound />} />
                                    </Routes>
                                </Suspense>
                            </RouteErrorBoundary>
                        </Layout>
                    </SocketProvider>
                </RouterBoundary>
            </UndoProvider>
        </QueryClientProvider>
    );
}

function Analytics() {
    useAnalytics(queryClient);
    return null;
}

function App({
    initialMode,
    initialTag,
    initialSlug,
    initialTheme,
    initialLoadingSeed,
}: {
    initialMode?: string;
    initialTag?: string;
    initialSlug?: string;
    initialTheme?: string;
    initialLoadingSeed?: RouteLoadingSeed;
} = {}) {
    // The lifecycle provider is deliberately above every router and every
    // App mode. RouteLoading itself remains fail-fast if another root renders
    // it without this owner, while the app's query and suspense loaders cannot
    // escape through an embed or default-router branch.
    return (
        <RouteLoadingSessionProvider
            initialSeed={initialLoadingSeed}
            initialRouteId={initialLoadingSeed?.routeId}
        >
            <Analytics />
            <AppContents
                initialMode={initialMode}
                initialTag={initialTag}
                initialSlug={initialSlug}
                initialTheme={initialTheme}
            />
        </RouteLoadingSessionProvider>
    );
}

export default App;
