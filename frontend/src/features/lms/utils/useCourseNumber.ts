import { useQuery } from '@tanstack/react-query';
import { getCourse } from '@/api';
import { NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

/** The number of the course an address names. The app's own links carry it; an address with the course's name finds it first. */
export function useCourseNumber(id: string) {
    const hasNumber = /^\d+$/.test(id);
    const numberQuery = useQuery({
        queryKey: ['lms-course-number', id],
        queryFn: () => getCourse(id).then((course) => Number(course.id)),
        enabled: id !== '' && !hasNumber,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        retry: false,
    });
    return { courseId: hasNumber ? Number(id) : (numberQuery.data ?? 0), numberQuery };
}
