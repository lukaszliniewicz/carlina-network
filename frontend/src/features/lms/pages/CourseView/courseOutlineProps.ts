import type { Course, CourseSyllabusItem } from '@/types';
import { interfaceLocale } from '@/shared/i18n';
import { __ } from '@/shared/i18n/wordpress';
import { unitTextLanguage } from '../../utils/courseTextLanguage';
import { courseSessionPath } from '../../utils/permalinks';
import { readingMinutesByUnit, unitLock } from '../../utils/unitProgression';
import type { OutlineProps } from './CourseOutline';
import { courseSessionProgressPercent } from './courseSessionProgress';
import { formatInTimezone, type ProcessedCourseSession } from './courseSessionTimes';
import { earlierFoldCount, outlineGroups } from './outlineFold';
import { courseLiveUnits } from './unitPosition';
import type { CourseOutlineState } from './useCourseOutlineState';

/** One list in course order, beside the session from 1024 px and in a sheet below it. */
export function courseOutlineProps({
    course,
    processedSyllabus,
    selectedSession,
    isEnrolled,
    displayTz,
    contentLanguagePath,
    outlineState: { expandedParents, setExpandedParents },
}: {
    course: Course;
    processedSyllabus: ProcessedCourseSession[];
    selectedSession: CourseSyllabusItem | null;
    isEnrolled: boolean | undefined;
    displayTz: string;
    contentLanguagePath: (path: string) => string;
    outlineState: CourseOutlineState;
}): OutlineProps {
    const userProgress = course.user_progress || [];
    const progressPercent = courseSessionProgressPercent(course.syllabus || [], userProgress);
    const toggleExpand = (id: string | number, isExpanded: boolean) => {
        setExpandedParents((prev) => ({ ...prev, [id]: !isExpanded }));
    };

    // A live item's session without a date is still to be announced, so it is ahead.
    const datesFollow = ['live', 'webinar', 'series', 'event'].includes(course.type);
    const foldUnits = processedSyllabus.map((unit) => {
        const dated = [unit, ...(unit.occurrences ?? [])].some((row) => Boolean(row.start_date));
        const ahead = unit.isUpcoming || (!dated && datesFollow);
        return { ahead, held: dated && !ahead };
    });
    return {
        units: course.syllabus ?? [],
        currentId: selectedSession?.id ?? null,
        // A self-paced learner's next lesson comes from their progress (P10).
        nextId:
            course.type === 'self-paced' && course.progression
                ? course.progression.next_unit_id
                : (processedSyllabus.find((unit) => unit.isUpcoming)?.id ?? null),
        progress: userProgress,
        progressPercent,
        showProgress: Boolean(isEnrolled),
        expanded: expandedParents,
        onToggle: toggleExpand,
        href: (row) => contentLanguagePath(courseSessionPath(course, row)),
        lockOf: (row: CourseSyllabusItem) => unitLock(row),
        readingMinutes: readingMinutesByUnit(course.structure?.pages),
        formatDate: (date) => formatInTimezone(date, displayTz, 'short'),
        titleLang: (row) => unitTextLanguage(row, course, interfaceLocale),
        sections: course.structure?.sections,
        foldEarlier: course.type === 'self-paced' ? 0 : earlierFoldCount(foldUnits),
        // A course's own sections already head its list.
        groups:
            course.type === 'self-paced' || course.structure?.sections?.length
                ? null
                : outlineGroups(foldUnits),
    };
}

/** Named for what the course has (rule 3): a self-paced course has lessons, not sessions. */
export function courseOutlineNames(course: Course): { outlineTitle: string; allLabel: string } {
    const liveUnits = courseLiveUnits(course);
    const allLive = liveUnits.live === liveUnits.total;
    const outlineTitle = allLive
        ? __('Sessions', 'iarf-network')
        : liveUnits.live === 0
          ? __('Lessons', 'iarf-network')
          : __('Contents', 'iarf-network');
    const allLabel = allLive
        ? __('All sessions', 'iarf-network')
        : liveUnits.live === 0
          ? __('All lessons', 'iarf-network')
          : __('All sessions and lessons', 'iarf-network');
    return { outlineTitle, allLabel };
}
