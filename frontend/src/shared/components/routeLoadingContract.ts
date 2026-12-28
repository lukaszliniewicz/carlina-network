import { __ } from '@/shared/i18n/wordpress';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

export type RouteLoadingVariant = 'generic' | 'profile' | 'course' | 'catalog' | 'messages';

export type RouteLoadingSpec = {
    label: string;
    preserveCourseShell: boolean;
    usesMessageShell: boolean;
    variant: RouteLoadingVariant;
};

export const ROUTE_LOADING_PULSE_PERIOD_MS = 1500;

export type RouteLoadingStage = 'server' | 'suspense' | 'query';

export type RouteLoadingSeed = {
    routeId: string;
    startedAt?: number;
    variant: RouteLoadingVariant;
};

export type RouteLoadingPresentation = {
    animationDelay: string;
    animationPhaseMs: number;
    routeLoadingCount: 1;
    rootId: string;
    rootOpacity: 1;
    rootVisibility: 'visible';
    routeId: string;
    sessionId: number;
    stage: RouteLoadingStage;
    variant: RouteLoadingVariant;
};

export type ClientNavigationPresentation = {
    preservesRevealedContent: boolean;
    routeLoadingCount: 0;
    rootOpacity: 1;
    rootVisibility: 'visible';
};

type ActiveLoadingSession = {
    leases: number;
    routeId: string;
    seeded: boolean;
    startedAt: number;
    id: number;
    variant: RouteLoadingVariant;
};

type RouteLoadingRequest = {
    routeId: string;
    stage: RouteLoadingStage;
    variant: RouteLoadingVariant;
};

export const normalizeRouteLoadingPathname = (pathname: string, basename = '/') => {
    const routeId = pathname.split(/[?#]/, 1)[0] || '/';
    const normalizedBase = basename === '/' ? '' : `/${basename.replace(/^\/+|\/+$/g, '')}`;

    if (!normalizedBase || routeId === normalizedBase)
        return routeId === normalizedBase ? '/' : routeId;
    return routeId.startsWith(`${normalizedBase}/`)
        ? routeId.slice(normalizedBase.length) || '/'
        : routeId;
};

const scheduleRouteLoadingCleanup = (callback: () => void) => {
    if (typeof queueMicrotask === 'function') {
        queueMicrotask(callback);
        return;
    }
    void Promise.resolve().then(callback);
};

const normalizePhase = (startedAt: number | undefined, now: number) => {
    if (!Number.isFinite(startedAt)) return 0;

    const elapsed = Math.max(0, now - Number(startedAt));
    return Math.floor(elapsed % ROUTE_LOADING_PULSE_PERIOD_MS);
};

/**
 * Keeps the visual lifecycle independent from a particular Suspense or query
 * component. Lazy-route and cold-query loaders can unmount/remount, but a
 * same-route handoff retains its geometry and skeleton pulse phase.
 */
export class RouteLoadingLifecycle {
    private readonly rootId: string;
    private activeSessions = new Map<string, ActiveLoadingSession>();
    private nextSessionId = 1;

    constructor(rootId = 'route-loading-root') {
        this.rootId = rootId;
    }

    seed(seed: RouteLoadingSeed | undefined, currentRouteId: string, now = Date.now()) {
        if (
            !seed ||
            normalizeRouteLoadingPathname(seed.routeId) !==
                normalizeRouteLoadingPathname(currentRouteId)
        )
            return false;

        const routeId = normalizeRouteLoadingPathname(currentRouteId);
        const key = this.getSessionKey(routeId, seed.variant);
        if (this.activeSessions.has(key)) return true;

        const phase = normalizePhase(seed.startedAt, now);
        this.activeSessions.set(key, {
            id: this.nextSessionId++,
            leases: 0,
            routeId,
            seeded: true,
            startedAt: now - phase,
            variant: seed.variant,
        });
        return true;
    }

    acquire(request: RouteLoadingRequest, now = Date.now()): RouteLoadingPresentation {
        const routeId = normalizeRouteLoadingPathname(request.routeId);
        const key = this.getSessionKey(routeId, request.variant);
        let session = this.activeSessions.get(key);

        if (session?.leases === 0 && !session.seeded) {
            this.activeSessions.delete(key);
            session = undefined;
        }
        this.pruneReleasedSessions(key);

        if (!session) {
            session = {
                id: this.nextSessionId++,
                leases: 0,
                routeId,
                seeded: false,
                startedAt: now,
                variant: request.variant,
            };
            this.activeSessions.set(key, session);
        }
        session.seeded = false;

        const animationPhaseMs = normalizePhase(session.startedAt, now);

        return {
            animationDelay: animationPhaseMs === 0 ? '0ms' : `-${animationPhaseMs}ms`,
            animationPhaseMs,
            routeLoadingCount: 1,
            rootId: this.rootId,
            rootOpacity: 1,
            rootVisibility: 'visible',
            routeId,
            sessionId: session.id,
            stage: request.stage,
            variant: request.variant,
        };
    }

    retain(presentation: RouteLoadingPresentation) {
        const session = this.activeSessions.get(
            this.getSessionKey(presentation.routeId, presentation.variant),
        );
        if (session?.id === presentation.sessionId) session.leases += 1;
    }

    release(presentation: RouteLoadingPresentation) {
        const key = this.getSessionKey(presentation.routeId, presentation.variant);
        const session = this.activeSessions.get(key);
        if (!session || session.id !== presentation.sessionId) return;

        session.leases = Math.max(0, session.leases - 1);
        if (session.leases === 0) {
            scheduleRouteLoadingCleanup(() => {
                const current = this.activeSessions.get(key);
                if (current === session && current.leases === 0) this.activeSessions.delete(key);
            });
        }
    }

    beginClientNavigation(_routeId: string): ClientNavigationPresentation {
        // BrowserRouter's explicit useTransitions setting retains revealed route
        // content while a lazy destination resolves. If it cannot retain it, the
        // immediate RouteLoading fallback above becomes the only visible owner.
        return {
            preservesRevealedContent: true,
            routeLoadingCount: 0,
            rootOpacity: 1,
            rootVisibility: 'visible',
        };
    }

    dispose() {
        this.activeSessions.clear();
    }

    discardUnclaimedSeeds() {
        for (const [key, session] of this.activeSessions) {
            if (session.seeded && session.leases === 0) this.activeSessions.delete(key);
        }
    }

    get activeSessionCount() {
        return this.activeSessions.size;
    }

    private getSessionKey(routeId: string, variant: RouteLoadingVariant) {
        return `${routeId}::${variant}`;
    }

    private pruneReleasedSessions(exceptKey?: string) {
        for (const [key, session] of this.activeSessions) {
            if (key !== exceptKey && session.leases === 0) this.activeSessions.delete(key);
        }
    }
}

const isPublicCourseDetailPath = (pathname: string, root = ROOT) => {
    const coursePrefix = `${root}/courses/`;
    if (!pathname.startsWith(coursePrefix)) return false;

    const segments = pathname.slice(coursePrefix.length).split('/').filter(Boolean);
    if (segments.length === 0 || segments[0] === 'create') return false;

    const tab = segments[1] || '';
    if (tab === 'edit' || tab === 'manage') return false;
    // The Work tab is a course page; an assessment attempt under it (work/{placement}) is not.
    // Mirrors iarf_network_route_loading_variant() in iarf-network.php.
    return !(tab === 'work' && segments.length > 2);
};

/** Which course page a course skeleton stands for (lessons plan 8.2): one per page type. */
export type CourseSkeletonPage = 'about' | 'tab' | 'unit' | 'reading';

/**
 * `about`, another `tab`, a `unit` (the Course Content tab opens one) or a text's `reading`
 * page. Mirrors iarf_network_course_loading_page() in iarf-network.php.
 */
export const courseSkeletonPage = (pathname: string, root = ROOT): CourseSkeletonPage => {
    const prefix = `${root}/courses/`;
    if (!pathname.startsWith(prefix)) return 'about';
    const segments = pathname.slice(prefix.length).split('/').filter(Boolean);
    const tab = segments[1] ?? '';
    if (tab === 'content') return segments[3] === 'text' ? 'reading' : 'unit';
    return tab === '' ? 'about' : 'tab';
};

/**
 * Whether an address shows a member (Profile and Activity, under the cover) or one of their
 * sections, which open below a single row. Mirrors iarf_network_is_member_section() in
 * iarf-network.php.
 */
export const isMemberSection = (pathname: string, root = ROOT): boolean => {
    const prefix = `${root}/members/`;
    if (!pathname.startsWith(prefix)) return false;
    const section = pathname.slice(prefix.length).split('/').filter(Boolean)[1] ?? '';
    return section !== '' && section !== 'activity';
};

export const getRouteLoadingSpec = (pathname: string, root = ROOT): RouteLoadingSpec => {
    if (pathname.startsWith(`${root}/messages`)) {
        return {
            label: __('Loading messages...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: true,
            variant: 'messages',
        };
    }
    if (pathname.startsWith(`${root}/members`) && pathname !== `${root}/members`) {
        return {
            label: __('Loading profile...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'profile',
        };
    }
    if (isPublicCourseDetailPath(pathname, root)) {
        return {
            label: __('Loading course...', 'iarf-network'),
            preserveCourseShell: true,
            usesMessageShell: false,
            variant: 'course',
        };
    }
    if (pathname.startsWith(`${root}/courses`)) {
        return {
            label: __('Loading courses...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'catalog',
        };
    }
    if (pathname.startsWith(`${root}/members`)) {
        return {
            label: __('Loading members...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'generic',
        };
    }
    if (pathname.startsWith(`${root}/groups`) && pathname !== `${root}/groups`) {
        return {
            label: __('Loading group...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'generic',
        };
    }
    if (pathname.startsWith(`${root}/groups`)) {
        return {
            label: __('Loading groups...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'generic',
        };
    }
    if (pathname.startsWith(`${root}/admin/stats`)) {
        return {
            label: __('Loading analytics...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'generic',
        };
    }
    if (pathname.startsWith(`${root}/activity`)) {
        return {
            label: __('Loading activity...', 'iarf-network'),
            preserveCourseShell: false,
            usesMessageShell: false,
            variant: 'generic',
        };
    }
    return {
        label: __('Loading...', 'iarf-network'),
        preserveCourseShell: false,
        usesMessageShell: false,
        variant: 'generic',
    };
};
