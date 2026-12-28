import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import CourseNotifications from '../../../components/CourseNotifications';
import { coursePath } from '../../../utils/permalinks';
import AccessNotice from '../AccessNotice';
import { isPendingApproval } from '../courseAccess';
import { useCourseContext } from '../courseContextState';
import { useContentLanguagePath } from '../useContentLanguagePath';

/** How often the reader hears from this course. */
export default function CourseNotificationsTab({ course }: { course: Course }) {
    const contentLanguagePath = useContentLanguagePath();
    const { canManageNotifications, isLoggedIn } = useCourseContext();
    const pendingApproval = isPendingApproval(isLoggedIn);
    if (canManageNotifications)
        return (
            <div className="course-tab-body">
                <CourseNotifications courseId={course.id} />
            </div>
        );
    return (
        <div className="course-tab-body">
            <AccessNotice
                placement=""
                title={
                    pendingApproval
                        ? __('Account approval required', 'iarf-network')
                        : __('Enrolment required for notifications', 'iarf-network')
                }
                description={
                    pendingApproval
                        ? __(
                              'Notification preferences are available after account approval and enrolment.',
                              'iarf-network',
                          )
                        : __(
                              'Enrol to choose course notification preferences and receive participant updates.',
                              'iarf-network',
                          )
                }
                targetPath={contentLanguagePath(coursePath(course, 'notifications'))}
            />
        </div>
    );
}
