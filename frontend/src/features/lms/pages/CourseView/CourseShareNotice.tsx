import { useLocation } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import SharedAccessNotice from '../../share/SharedAccessNotice';
import { courseSessionPath } from '../../utils/permalinks';
import { useCourseContext } from './courseContextState';
import { getLoginUrl } from './courseLoginUrl';
import { REGISTER_URL } from './courseSettings';
import { useContentLanguagePath } from './useContentLanguagePath';

/** What the share link this page was reached by opens, under the tabs or a text's bar. */
export default function CourseShareNotice({
    course,
    unit,
}: {
    course: Course;
    /** The open session, if any. */
    unit: CourseSyllabusItem | null;
}) {
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const { shareLink, retryShareLink, isLoggedIn } = useCourseContext();
    return (
        <SharedAccessNotice
            course={course}
            status={shareLink}
            onRetry={retryShareLink}
            currentUnitId={unit ? Number(unit.parent_id) || Number(unit.id) : null}
            unitHref={(row) => contentLanguagePath(courseSessionPath(course, row))}
            signInHref={getLoginUrl(`${location.pathname}${location.search}`)}
            registerHref={REGISTER_URL}
            isLoggedIn={isLoggedIn}
        />
    );
}
