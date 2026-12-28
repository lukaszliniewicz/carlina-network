import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getCourseText } from '@/api';
import type { Course, CourseSyllabusItem } from '@/types';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { withRoutePrefix } from '@/shared/navigation/routePrefix';
import { getApiErrorStatus } from '@/shared/utils/errors';
import { materialOpenAction } from './materialLink';
import type { TextLinkResolvers } from './prepareTextHtml';
import { planSeek, readerAddressAtPage, referencedMaterial, withSeekTime } from './courseTexts';

/**
 * One text, in the course's language choice, and from the working draft exactly when the course
 * read is. The reader's access is part of the key: after enrolling (or leaving, or approval) the
 * text is read again, not served from the teaser.
 */
export function useCourseText({
    courseId,
    textId,
    language,
    previewDraft,
    canViewContent,
}: {
    courseId: number;
    textId: number | string;
    language: string;
    previewDraft: boolean;
    canViewContent: boolean;
}) {
    return useQuery({
        queryKey: [
            'lms-course-text',
            courseId,
            String(textId),
            language || 'source',
            previewDraft,
            canViewContent,
        ],
        queryFn: () =>
            getCourseText(courseId, textId, {
                language,
                ...(previewDraft ? { view: 'working_draft' as const } : {}),
            }),
        staleTime: previewDraft ? 0 : NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
        retry: (failures, error) => {
            const status = getApiErrorStatus(error);
            return !(status && status >= 400 && status < 500) && failures < 2;
        },
    });
}

/**
 * Where a text's recording times and material references lead. Decided once per text (the clock
 * is read when the text opens), so the body is not rendered again while it is being read.
 */
export function useTextResolvers({
    course,
    unit,
    inPlace,
    sessionHref,
}: {
    course: Course;
    unit: CourseSyllabusItem;
    inPlace: boolean;
    sessionHref: (item: CourseSyllabusItem) => string;
}): TextLinkResolvers {
    const [now] = useState(() => Date.now());
    return useMemo(
        () => ({
            seek: (seconds, slot) => planSeek({ course, unit, seconds, slot, inPlace, now }),
            seekHref: (plan) => withSeekTime(sessionHref(plan.item), plan.seconds),
            documentHref: (path) => withRoutePrefix(path, course),
            material: (resourceId, page) => {
                const material = referencedMaterial(course, unit, resourceId);
                const action = material ? materialOpenAction(material) : null;
                if (!action) return null;
                return {
                    url: readerAddressAtPage(action.url, action.readerFormat, page),
                    newTab: action.newTab,
                };
            },
        }),
        [course, inPlace, now, sessionHref, unit],
    );
}
