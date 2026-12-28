import { useEffect } from 'react';
import { useLocation, useParams } from 'react-router';
import type { AudienceObject } from '@/api/lms/audience';
import { useCourseContext } from '../pages/CourseView/courseContextState';
import { findTextEntry } from '../pages/CourseView/texts/textIndex';
import { opensWholeCourse, unitSharedUntil } from '../share/shareLinks';
import { findCourseUnit } from '../utils/courseUnits';
import { unitLock } from '../utils/unitProgression';
import { countAudience, whenSeen } from './countAudience';
import { countsAudience } from './countsAudience';

function useOpened(courseId: number, object: AudienceObject, id: number) {
    useEffect(() => {
        if (!courseId || !id) return;
        return whenSeen(() => countAudience(courseId, { object, id, metric: 'open' }));
    }, [courseId, id, object]);
}

/**
 * Counts what is opened on a course's pages: the course, the session or text on screen, and the
 * files followed from it. It draws nothing. The server decides what counts in the end; this
 * only keeps from asking about a page that shows no content.
 */
export default function CourseAudienceCounter() {
    const { course } = useCourseContext();
    const { session, text } = useParams();
    const { search } = useLocation();
    const counted = course && countsAudience(course, search) ? course : null;
    const courseId = Number(counted?.id ?? 0);

    const unitTarget = session || new URLSearchParams(search).get('session') || '';
    const unit = counted && unitTarget ? findCourseUnit(counted, unitTarget) : null;
    const unitOpen = Boolean(
        counted &&
        unit &&
        !unitLock(unit, unit.parent) &&
        (opensWholeCourse(counted) || unitSharedUntil(counted, unit) !== null),
    );
    const textId = counted && text && unitOpen ? Number(findTextEntry(counted, text)?.id ?? 0) : 0;

    useOpened(courseId, 'course', courseId);
    useOpened(courseId, 'session', unitOpen && !text ? Number(unit?.id ?? 0) : 0);
    useOpened(courseId, 'text', textId);

    useEffect(() => {
        if (!courseId) return;
        const onFollow = (event: MouseEvent) => {
            // The middle button opens a link too; the right one only its menu.
            if (event.button > 1 || !(event.target instanceof Element)) return;
            if (!event.target.closest('a[href]')) return;
            // The card of a file carries its id (MaterialCard).
            const card = event.target.closest<HTMLElement>('[data-course-resource]');
            const id = Number(card?.dataset.courseResource ?? 0);
            if (id > 0) countAudience(courseId, { object: 'resource', id, metric: 'open' });
        };
        document.addEventListener('click', onFollow, true);
        document.addEventListener('auxclick', onFollow, true);
        return () => {
            document.removeEventListener('click', onFollow, true);
            document.removeEventListener('auxclick', onFollow, true);
        };
    }, [courseId]);

    return null;
}
