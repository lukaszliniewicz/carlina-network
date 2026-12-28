import { lazy, Suspense, useEffect, useRef, useState, type ReactNode } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { __ } from '@/shared/i18n/wordpress';
import { coverObjectPosition } from '@/shared/media/coverPosition';
import {
    resolveCourseHeaderImage,
    resolveCourseHeaderImageFit,
    resolveCourseHeaderLayout,
    type HeaderSession,
} from '../utils/sessionCoverImage';
import type { CourseHeaderPreview } from './CourseCoverSettings';

const CourseCoverSettings = lazy(() =>
    loadChunkWithRecovery(() => import('./CourseCoverSettings')),
);

const invalidateCourseQueries = (
    queryClient: ReturnType<typeof useQueryClient>,
    courseId: number,
) =>
    Promise.all([
        queryClient.invalidateQueries({ queryKey: ['lms-course'] }),
        queryClient.invalidateQueries({ queryKey: ['lms-courses'] }),
        queryClient.invalidateQueries({ queryKey: ['course-activity-card', courseId] }),
    ]);

export default function CourseCover({
    course,
    children,
    renderToolbar,
    session,
    compact = false,
    short = false,
}: {
    course: Course;
    children?: ReactNode;
    renderToolbar?: (coverSettings: ReactNode) => ReactNode;
    session?: HeaderSession | null;
    compact?: boolean;
    /** Every tab but About: the shorter banner (lessons plan 6.2). */
    short?: boolean;
}) {
    const queryClient = useQueryClient();
    const coverRef = useRef<HTMLDivElement>(null);
    const canManage = Boolean(course.capabilities?.can_manage_course);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [failedUrl, setFailedUrl] = useState('');
    const [headerPreview, setHeaderPreview] = useState<{
        courseId: Course['id'];
        sessionId: number | null;
        settings: CourseHeaderPreview;
    } | null>(null);
    const sessionId = (session?.parent ?? session)?.id ?? null;
    const header =
        headerPreview?.courseId === course.id && headerPreview.sessionId === sessionId
            ? headerPreview.settings
            : course;
    const hero = resolveCourseHeaderImage(course, session);
    // The settings' preview of the open session's fit and layout, on the session and on the
    // session a time slot follows.
    const sessionPreview = {
        ...('session_image_fit' in header ? { image_fit: header.session_image_fit } : {}),
        ...('session_header_layout' in header
            ? { header_layout: header.session_header_layout }
            : {}),
    };
    const previewSession =
        session && Object.keys(sessionPreview).length > 0
            ? {
                  ...session,
                  ...sessionPreview,
                  ...(session.parent ? { parent: { ...session.parent, ...sessionPreview } } : {}),
              }
            : session;
    const layout = resolveCourseHeaderLayout({ ...course, ...header }, previewSession);
    const imageFit = resolveCourseHeaderImageFit({ ...course, ...header }, previewSession);
    // On a session's page its title leads the banner, so only another session's cover is named.
    const sessionCaption =
        !session && course.hero_image?.source === 'session' ? course.hero_image.session_title : '';
    const hasImage = hero.url !== '' && failedUrl !== hero.url;

    useEffect(() => {
        const boundary = Date.parse(course.hero_image?.changes_at || '');
        if (!Number.isFinite(boundary) || course.hero_image?.source !== 'session' || session)
            return;
        const refresh = () => void invalidateCourseQueries(queryClient, Number(course.id));
        // Clamp long delays and stale server boundaries; neither may cause a hot loop.
        let timer: number;
        const schedule = () => {
            const remaining = boundary - Date.now() + 500;
            timer = window.setTimeout(
                remaining > 2_147_483_647 ? schedule : refresh,
                remaining > 0 ? Math.min(remaining, 2_147_483_647) : 60_000,
            );
        };
        schedule();
        const onVisible = () => {
            if (document.visibilityState === 'visible' && Date.now() >= boundary) refresh();
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [course.id, course.hero_image?.source, course.hero_image?.changes_at, queryClient, session]);

    if (!hero.url && !canManage && !children) return null;
    const coverSettings = canManage && (
        <details
            className="course-cover-settings"
            onToggle={(event) => event.currentTarget.open && setSettingsOpen(true)}
        >
            <summary>
                <Icon name="image" />
                <span>{__('Cover and thumbnail', 'iarf-network')}</span>
                <Icon name="chevron-down" />
            </summary>
            {settingsOpen && (
                <Suspense
                    fallback={
                        <p className="p-3 text-sm" role="status">
                            {__('Loading cover controls…', 'iarf-network')}
                        </p>
                    }
                >
                    <CourseCoverSettings
                        key={`${course.id}:${sessionId ?? 'item'}`}
                        course={course}
                        session={session}
                        onHeaderPreviewChange={(settings) =>
                            setHeaderPreview(
                                settings ? { courseId: course.id, sessionId, settings } : null,
                            )
                        }
                        getPreviewAspectRatio={() => {
                            const bounds = coverRef.current?.getBoundingClientRect();
                            return bounds?.width && bounds.height
                                ? bounds.width / bounds.height
                                : 3;
                        }}
                    />
                </Suspense>
            )}
        </details>
    );

    return (
        <>
            {renderToolbar?.(coverSettings)}
            <div
                className={`course-hero ${children ? 'course-hero--header' : ''} ${compact ? 'course-hero--compact' : ''} ${short && !compact ? 'course-hero--short' : ''} ${hasImage && !compact ? 'course-hero--image' : ''} ${layout === 'split' && hasImage && !compact ? 'course-hero--split' : ''}`}
            >
                {hasImage && !compact && (
                    <div ref={coverRef} className="course-hero-media">
                        <img
                            key={hero.url}
                            src={hero.url}
                            srcSet={hero.srcset || undefined}
                            sizes={layout === 'split' ? '(min-width: 768px) 48vw, 100vw' : '100vw'}
                            width={hero.width || undefined}
                            height={hero.height || undefined}
                            alt=""
                            decoding="async"
                            fetchPriority="high"
                            style={{
                                objectPosition: coverObjectPosition(hero.position),
                                objectFit: layout === 'split' ? imageFit : 'cover',
                            }}
                            onError={(event) => {
                                const image = event.currentTarget;
                                if (
                                    hero.originalUrl &&
                                    image.dataset.originalFallback !== 'true' &&
                                    image.src !== hero.originalUrl
                                ) {
                                    image.dataset.originalFallback = 'true';
                                    image.srcset = '';
                                    image.src = hero.originalUrl;
                                } else {
                                    setFailedUrl(hero.url);
                                }
                            }}
                            className="course-hero-image"
                        />
                    </div>
                )}
                {hasImage && !compact && children && layout !== 'split' && (
                    <div className="course-hero-scrim" aria-hidden="true" />
                )}
                {!renderToolbar && coverSettings}
                {children && (
                    <div className="course-hero-content">
                        {children}
                        {sessionCaption && !compact && (
                            <p className="course-hero-caption">
                                <span>
                                    {course.hero_image?.phase === 'current'
                                        ? __('In session', 'iarf-network')
                                        : __('Coming next', 'iarf-network')}
                                </span>{' '}
                                {sessionCaption}
                            </p>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}
