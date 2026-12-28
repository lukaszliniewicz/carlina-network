import { useQuery, type QueryClient } from '@tanstack/react-query';
import { getCourseWork, getLearningRecord } from '@/api';
import type { Course } from '@/types';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorStatus } from '@/shared/utils/errors';

const LEARNER_RECORD_KEY = 'lms-learning-record';
const COURSE_WORK_KEY = 'lms-course-work';

/**
 * A ticked session changes the learner's record and course work, and the course list's progress.
 * The course page keeps these reads mounted and does not refetch them on focus, so they are
 * marked stale here.
 */
export function invalidateAfterProgress(queryClient: QueryClient, courseId: number | string) {
    return Promise.all([
        queryClient.invalidateQueries({ queryKey: [LEARNER_RECORD_KEY, courseId] }),
        queryClient.invalidateQueries({ queryKey: [COURSE_WORK_KEY, courseId] }),
        queryClient.invalidateQueries({ queryKey: ['lms-courses'] }),
    ]);
}

/** One of an enrolled learner's own reads of the course. */
function useLearnerRead<T>(
    course: Course | undefined,
    queryKey: string,
    read: (courseId: number) => Promise<T>,
    offered: boolean | undefined,
) {
    const { data, isLoading, error, isFetching, refetch } = useQuery({
        queryKey: [queryKey, course?.id],
        queryFn: () => read(Number(course?.id)),
        enabled: Boolean(course?.id && offered),
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        retry: false,
    });
    return {
        data: course?.read_only_preview ? undefined : data,
        isLoading,
        // A tab's read that failed for a reason other than "not allowed" or "not found" keeps
        // the tab, with a way to try again, rather than taking it away.
        failed:
            !course?.read_only_preview &&
            Boolean(error) &&
            ![403, 404].includes(getApiErrorStatus(error) ?? 0),
        isFetching,
        refetch,
    };
}

/** An enrolled learner's course work and learning record, where the course has them. */
export function useCourseLearning(course: Course | undefined, isEnrolled: boolean | undefined) {
    const flags = course?.feature_flags;
    return {
        work: useLearnerRead(
            course,
            COURSE_WORK_KEY,
            getCourseWork,
            isEnrolled && flags?.learner_course_work,
        ),
        record: useLearnerRead(
            course,
            LEARNER_RECORD_KEY,
            getLearningRecord,
            isEnrolled && flags?.learning_profiles,
        ),
    };
}

export type CourseLearning = ReturnType<typeof useCourseLearning>;
