import { useEffect, useMemo, use, type CSSProperties, type ReactNode } from 'react';
import { useLocation } from 'react-router';
import {
    courseSkeletonPage,
    isMemberSection,
    getRouteLoadingSpec,
    type CourseSkeletonPage,
    type RouteLoadingStage,
    type RouteLoadingVariant,
} from './routeLoadingContract';
import { RouteLoadingLifecycleContext } from './routeLoadingContext';
import { __ } from '@/shared/i18n/wordpress';

type RouteLoadingProps = {
    label?: string;
    compact?: boolean;
    className?: string;
    suppressRecent?: boolean;
    stage?: RouteLoadingStage;
    variant?: RouteLoadingVariant;
};

type ResolvedRouteLoadingProps = {
    label: string;
    compact: boolean;
    className: string;
    stage: RouteLoadingStage;
    variant: RouteLoadingVariant;
};

function SkeletonBlock({ className = '' }: { className?: string }) {
    return <i aria-hidden="true" className={`iarf-app-loading__block ${className}`} />;
}

function GenericSkeleton({ compact }: { compact: boolean }) {
    return (
        <div
            className={`iarf-app-loading__shell iarf-app-loading__shell--generic ${compact ? 'iarf-app-loading__shell--compact' : ''}`}
        >
            <aside className="iarf-app-loading__sidebar">
                <SkeletonBlock className="iarf-app-loading__block--short" />
                {Array.from({ length: 5 }, (_, index) => (
                    <SkeletonBlock key={index} />
                ))}
            </aside>
            <div className="iarf-app-loading__content">
                <SkeletonBlock className="iarf-app-loading__title" />
                <SkeletonBlock className="iarf-app-loading__subtitle" />
                <div className="iarf-app-loading__cards">
                    {Array.from({ length: compact ? 2 : 4 }, (_, index) => (
                        <SkeletonBlock key={index} className="iarf-app-loading__card" />
                    ))}
                </div>
            </div>
        </div>
    );
}

/** The member page's boxes: the cover, the photo on its edge, the name, the tabs, the text. */
function ProfileSkeleton({ isSection }: { isSection: boolean }) {
    return (
        <div
            className={`iarf-app-loading__shell iarf-app-loading__shell--profile ${isSection ? 'iarf-app-loading__shell--member-section' : ''}`}
        >
            <SkeletonBlock className="iarf-app-loading__profile-cover" />
            <div className="iarf-app-loading__profile-column iarf-app-loading__profile-header">
                <SkeletonBlock className="iarf-app-loading__avatar" />
                <div className="iarf-app-loading__profile-summary">
                    <SkeletonBlock className="iarf-app-loading__title" />
                    <SkeletonBlock className="iarf-app-loading__subtitle" />
                </div>
            </div>
            <div className="iarf-app-loading__profile-column iarf-app-loading__profile-bio">
                <SkeletonBlock className="iarf-app-loading__section-title" />
                <SkeletonBlock className="iarf-app-loading__line" />
                <SkeletonBlock className="iarf-app-loading__line iarf-app-loading__line--short" />
                <SkeletonBlock className="iarf-app-loading__line iarf-app-loading__line--shorter" />
            </div>
        </div>
    );
}

/**
 * The course page's boxes (lessons plan 8.2): the toolbar, the banner (tall on About), the
 * tabs, then the columns the page type has. The same markup as the server's first paint
 * (iarf_network_route_loading_markup in iarf-network.php), whose critical CSS styles both.
 */
function CourseSkeleton({ page }: { page: CourseSkeletonPage }) {
    return (
        <div
            className={`iarf-app-loading__shell iarf-app-loading__shell--course iarf-app-loading__shell--course-${page}`}
        >
            <div className="iarf-app-loading__course-toolbar">
                <div className="iarf-app-loading__course-inner">
                    <SkeletonBlock className="iarf-app-loading__course-back" />
                    <SkeletonBlock className="iarf-app-loading__course-utilities" />
                </div>
            </div>
            {page !== 'reading' && (
                <>
                    <div className="iarf-app-loading__course-banner">
                        <div className="iarf-app-loading__course-inner">
                            <SkeletonBlock className="iarf-app-loading__course-banner-title" />
                            <SkeletonBlock className="iarf-app-loading__course-banner-line" />
                        </div>
                    </div>
                    <div className="iarf-app-loading__course-tabs">
                        <div className="iarf-app-loading__course-inner">
                            <SkeletonBlock className="iarf-app-loading__course-tabs-line" />
                        </div>
                    </div>
                </>
            )}
            <div className="iarf-app-loading__course-body">
                {page === 'unit' && (
                    <aside className="iarf-app-loading__course-nav">
                        <SkeletonBlock className="iarf-app-loading__section-title" />
                        {Array.from({ length: 6 }, (_, index) => (
                            <SkeletonBlock
                                key={index}
                                className="iarf-app-loading__course-nav-item"
                            />
                        ))}
                    </aside>
                )}
                <div className="iarf-app-loading__course-content">
                    <SkeletonBlock className="iarf-app-loading__section-title" />
                    <SkeletonBlock className="iarf-app-loading__line" />
                    <SkeletonBlock className="iarf-app-loading__line iarf-app-loading__line--short" />
                    <SkeletonBlock className="iarf-app-loading__line iarf-app-loading__line--shorter" />
                    <SkeletonBlock className="iarf-app-loading__course-panel" />
                </div>
                {page === 'about' && (
                    <aside className="iarf-app-loading__course-side">
                        <SkeletonBlock className="iarf-app-loading__section-title" />
                        <SkeletonBlock className="iarf-app-loading__course-person" />
                        <SkeletonBlock className="iarf-app-loading__course-person" />
                    </aside>
                )}
            </div>
        </div>
    );
}

/**
 * The catalogue's boxes (lessons plan 8.2, P9): the full-width banner, then the page's centred
 * column with "Coming up", the tabs with the Filters button, the filters and the cards. The same markup
 * as the server's first paint.
 */
function CatalogSkeleton() {
    return (
        <div className="iarf-app-loading__shell iarf-app-loading__shell--catalog">
            <div className="iarf-app-loading__catalog-banner">
                <div className="iarf-app-loading__course-inner">
                    <SkeletonBlock className="iarf-app-loading__catalog-banner-title" />
                    <SkeletonBlock className="iarf-app-loading__catalog-banner-line" />
                </div>
            </div>
            <div className="iarf-app-loading__catalog-page">
                <div className="iarf-app-loading__catalog-ribbon">
                    <SkeletonBlock className="iarf-app-loading__catalog-ribbon-label" />
                    <SkeletonBlock className="iarf-app-loading__catalog-ribbon-bar" />
                </div>
                <div className="iarf-app-loading__catalog-tabstrip">
                    <SkeletonBlock className="iarf-app-loading__catalog-tabs" />
                    <SkeletonBlock className="iarf-app-loading__catalog-filters" />
                </div>
                <div className="iarf-app-loading__catalog-body">
                    <SkeletonBlock className="iarf-app-loading__catalog-filter" />
                    <div className="iarf-app-loading__catalog-results">
                        <SkeletonBlock className="iarf-app-loading__catalog-heading" />
                        <div className="iarf-app-loading__catalog-cards">
                            {Array.from({ length: 6 }, (_, index) => (
                                <span key={index} className="iarf-app-loading__catalog-card">
                                    <SkeletonBlock className="iarf-app-loading__catalog-card-cover" />
                                </span>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

function MessagesSkeleton() {
    return (
        <div className="iarf-app-loading__shell iarf-app-loading__shell--messages">
            {Array.from({ length: 6 }, (_, index) => (
                <div key={index} className="iarf-app-loading__message-row">
                    <SkeletonBlock className="iarf-app-loading__message-avatar" />
                    <div className="iarf-app-loading__message-summary">
                        <SkeletonBlock className="iarf-app-loading__message-title" />
                        <SkeletonBlock className="iarf-app-loading__message-line" />
                        <SkeletonBlock className="iarf-app-loading__message-line iarf-app-loading__message-line--short" />
                    </div>
                </div>
            ))}
        </div>
    );
}

function RouteLoadingSurface({
    variant,
    compact,
    pathname,
}: Pick<ResolvedRouteLoadingProps, 'variant' | 'compact'> & { pathname: string }) {
    switch (variant) {
        case 'profile':
            return <ProfileSkeleton isSection={isMemberSection(pathname)} />;
        case 'course':
            return <CourseSkeleton page={courseSkeletonPage(pathname)} />;
        case 'catalog':
            return <CatalogSkeleton />;
        case 'messages':
            return <MessagesSkeleton />;
        default:
            return <GenericSkeleton compact={compact} />;
    }
}

export function RouteLoading({
    label = __('Loading...', 'iarf-network'),
    compact = false,
    className = '',
    stage = 'query',
    variant = 'generic',
}: RouteLoadingProps) {
    return (
        <RouteLoadingInstance
            key={variant}
            label={label}
            compact={compact}
            className={className}
            stage={stage}
            variant={variant}
        />
    );
}

function RouteLoadingInstance({
    label,
    compact,
    className,
    stage,
    variant,
}: ResolvedRouteLoadingProps) {
    const lifecycle = use(RouteLoadingLifecycleContext);
    if (!lifecycle)
        throw new Error('RouteLoading must be rendered inside RouteLoadingSessionProvider.');
    const location = useLocation();
    const routeId = location.pathname;
    const presentation = useMemo(
        () => lifecycle.acquire({ routeId, stage, variant }),
        [lifecycle, routeId, stage, variant],
    );
    useEffect(() => {
        lifecycle.retain(presentation);
        return () => lifecycle.release(presentation);
    }, [lifecycle, presentation]);
    const loaderStyle = {
        '--iarf-route-loading-animation-delay': presentation.animationDelay,
    } as CSSProperties;

    return (
        <div
            className={`iarf-app-loading iarf-route-loading iarf-route-loading--${variant} is-visible ${compact ? 'iarf-route-loading--compact' : ''} ${className}`}
            role="status"
            aria-live="polite"
            aria-busy="true"
            style={loaderStyle}
            data-iarf-loading-variant={variant}
            data-iarf-loading-session={presentation.sessionId}
            data-iarf-loading-stage={stage}
        >
            <span className="screen-reader-text">{label}</span>
            <div aria-hidden="true">
                <RouteLoadingSurface variant={variant} compact={compact} pathname={routeId} />
            </div>
        </div>
    );
}

export function CourseLoadingShell({ children }: { children: ReactNode }) {
    return (
        <div className="iarf-course-view-shell iarf-route-loading__course-shell">{children}</div>
    );
}

export function MessagesLoadingShell({ children }: { children: ReactNode }) {
    return (
        <div className="iarf-message-loading-shell">
            <div className="iarf-message-loading-shell__sidebar">
                <div className="iarf-message-loading-shell__header" aria-hidden="true">
                    <SkeletonBlock className="iarf-message-loading-shell__back" />
                    <SkeletonBlock className="iarf-message-loading-shell__title" />
                    <SkeletonBlock className="iarf-message-loading-shell__action" />
                    <SkeletonBlock className="iarf-message-loading-shell__action" />
                </div>
                <SkeletonBlock className="iarf-message-loading-shell__search" />
                <div className="iarf-message-loading-shell__list">{children}</div>
            </div>
            <div className="iarf-message-loading-shell__chat" aria-hidden="true" />
        </div>
    );
}

// Route loaders paint at once: a delayed but reserved skeleton is visually a blank page.
// React transitions keep already-revealed content in place instead.
export function RouteSuspenseFallback() {
    const location = useLocation();
    const spec = useMemo(() => getRouteLoadingSpec(location.pathname), [location.pathname]);
    const loader = <RouteLoading label={spec.label} stage="suspense" variant={spec.variant} />;

    if (spec.usesMessageShell) return <MessagesLoadingShell>{loader}</MessagesLoadingShell>;
    if (spec.preserveCourseShell) return <CourseLoadingShell>{loader}</CourseLoadingShell>;
    return loader;
}
