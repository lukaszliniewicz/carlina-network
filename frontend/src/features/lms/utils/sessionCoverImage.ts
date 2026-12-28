import type { Course, CourseSyllabusItem } from '@/types';
import { normalizeCoverPosition } from '../../../shared/media/coverPosition.ts';
import {
    resolvePageCoverImage,
    resolveHeroCoverImage,
    type PageCoverImage,
} from './catalogueImage.ts';

const numberOrUndefined = (value: unknown): number | undefined =>
    typeof value === 'number' && Number.isFinite(value) ? value : undefined;

export type HeaderSession = CourseSyllabusItem & { parent?: CourseSyllabusItem };

export const resolveSessionCoverImage = (session: HeaderSession): PageCoverImage | null => {
    const image = session.parent ?? session;
    if (!image?.image_url) return null;
    return {
        url: image.image_url,
        originalUrl: image.image_original_url || image.image_url,
        srcset: image.image_srcset || undefined,
        sizes: image.image_sizes || undefined,
        width: numberOrUndefined(image.image_width),
        height: numberOrUndefined(image.image_height),
        alt: image.image_alt || session.title,
        position: normalizeCoverPosition(image.image_position),
    };
};

/** Delivery variants can differ even when both surfaces use the same attachment. */
export const hasDistinctSessionCover = (course: Course, session: HeaderSession): boolean => {
    const image = session.parent ?? session;
    if (!image?.image_url) return false;
    if (Number(image.image_attachment_id) > 0 && Number(course.image_attachment_id) > 0)
        return Number(image.image_attachment_id) !== Number(course.image_attachment_id);
    const itemUrls = [course.image_url, course.image_original_url].filter(Boolean);
    return ![image.image_url, image.image_original_url].some(
        (url) => Boolean(url) && itemUrls.includes(url),
    );
};

/** A session without artwork falls back to the item, never an unrelated next session. */
export const resolveCourseHeaderImage = (
    course: Course,
    session?: HeaderSession | null,
): PageCoverImage =>
    session
        ? resolveSessionCoverImage(session) || resolvePageCoverImage(course)
        : resolveHeroCoverImage(course);

/** Only the owner of the displayed session image can override the item default. */
export const resolveCourseHeaderImageFit = (
    course: Course,
    session?: HeaderSession | null,
): 'contain' | 'cover' => {
    const image = session?.parent ?? session;
    const fit = session
        ? image?.image_url
            ? image.image_fit
            : null
        : course.hero_image?.source === 'session'
          ? course.hero_image.image_fit
          : null;
    return fit === 'contain' || fit === 'cover'
        ? fit
        : course.header_image_fit === 'cover'
          ? 'cover'
          : 'contain';
};

/**
 * The banner's layout (868): the open session's own, else the course's. A time slot follows its
 * session. Without a session open it is the course's, even when the banner shows a session's
 * cover, so the course's setting always decides the course's own pages.
 */
export const resolveCourseHeaderLayout = (
    course: Pick<Course, 'header_layout'>,
    session?: HeaderSession | null,
): 'immersive' | 'split' => {
    const own = session ? (session.parent ?? session).header_layout : null;
    const layout = own === 'immersive' || own === 'split' ? own : course.header_layout;
    return layout === 'split' ? 'split' : 'immersive';
};
