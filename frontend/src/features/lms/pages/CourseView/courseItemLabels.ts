import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import { contributorTabLabel } from '../../utils/contributorLabels';

/** What a course page calls its item and its parts: a webinar has an agenda, a course a syllabus. */
export function courseItemLabels(course: Course | undefined) {
    const isWebinar = course?.type === 'webinar';
    const isSeries = course?.type === 'series';
    const isEvent = course?.type === 'event';
    const labelCourse = isWebinar
        ? __('Webinar', 'iarf-network')
        : isSeries
          ? __('Discussion Series', 'iarf-network')
          : isEvent
            ? __('Event', 'iarf-network')
            : __('Course', 'iarf-network');
    const labelContent = isWebinar
        ? __('Webinar Content', 'iarf-network')
        : isSeries
          ? __('Series Content', 'iarf-network')
          : isEvent
            ? __('Event Recordings', 'iarf-network')
            : __('Course Content', 'iarf-network');
    const labelSyllabus = isWebinar
        ? __('Agenda', 'iarf-network')
        : isSeries
          ? __('Meeting Schedule', 'iarf-network')
          : isEvent
            ? __('Programme & Recordings', 'iarf-network')
            : __('Syllabus Overview', 'iarf-network');
    // Sentences that name the item type stay whole: articles and adjectives agree
    // with that noun, so it is never interpolated into a shared sentence.
    const itemTypeSentence = (webinar: string, series: string, event: string, course: string) =>
        isWebinar ? webinar : isSeries ? series : isEvent ? event : course;
    const labelContributors = contributorTabLabel(course?.contributors || []);
    return {
        isWebinar,
        labelCourse,
        labelContent,
        labelSyllabus,
        labelContributors,
        itemTypeSentence,
    };
}

/** A webinar with one meeting: its page needs no outline. */
export const isSingleSessionWebinar = (course: Course | undefined): boolean =>
    course?.type === 'webinar' &&
    course?.syllabus?.length === 1 &&
    (!course.syllabus[0].occurrences || course.syllabus[0].occurrences.length === 0);
