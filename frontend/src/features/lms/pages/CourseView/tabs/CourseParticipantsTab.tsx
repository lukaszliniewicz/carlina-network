import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import CourseStudents from '../../../components/CourseStudents';
import { coursePath } from '../../../utils/permalinks';
import AccessNotice from '../AccessNotice';
import { isPendingApproval } from '../courseAccess';
import { useCourseContext } from '../courseContextState';
import { useContentLanguagePath } from '../useContentLanguagePath';

/** Who takes part, for enrolled participants and course leaders. */
export default function CourseParticipantsTab({ course }: { course: Course }) {
    const contentLanguagePath = useContentLanguagePath();
    const { canViewParticipants, isLoggedIn } = useCourseContext();
    const pendingApproval = isPendingApproval(isLoggedIn);
    if (canViewParticipants)
        return (
            <div className="course-tab-body">
                <CourseStudents
                    courseId={course.id}
                    isInstructor={Boolean(course.capabilities?.can_manage_course)}
                    canAddPeople={Boolean(course.capabilities?.can_add_participants)}
                    courseType={course.type}
                />
            </div>
        );
    return (
        <div className="course-tab-body">
            <AccessNotice
                placement=""
                title={
                    pendingApproval
                        ? __('Account approval required', 'iarf-network')
                        : __('Participant list is private', 'iarf-network')
                }
                description={
                    pendingApproval
                        ? __(
                              'Participant features are available after account approval and enrolment.',
                              'iarf-network',
                          )
                        : isLoggedIn
                          ? __(
                                'Only enrolled participants and course leaders can view this list.',
                                'iarf-network',
                            )
                          : __('Sign in and enrol to view the participant list.', 'iarf-network')
                }
                targetPath={contentLanguagePath(coursePath(course, 'students'))}
            />
        </div>
    );
}
