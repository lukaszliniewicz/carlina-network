import type { ReactNode, RefObject } from 'react';
import { Link } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import CoursePreviewAccessPanel from '../../../components/CoursePreviewAccessPanel';
import CourseTextQuickEdit from '../../../components/CourseTextQuickEdit';
import { courseManagementPath } from '../../../utils/permalinks';
import CourseActionsMenu from '../CourseActionsMenu';
import { useCourseContext } from '../courseContextState';

/** The item's own menu for its managers, translators and graders: each sees what they may do. */
export default function CourseManagerMenu({
    course,
    activeTab,
    selectedSession,
    localizationEditorEnabled,
    coverSettings,
    recordingTriggerRef,
    setRecordingSession,
}: {
    course: Course;
    activeTab: string;
    selectedSession: CourseSyllabusItem | null;
    localizationEditorEnabled: boolean;
    /** The cover's own settings, from CourseCover. */
    coverSettings: ReactNode;
    /** Takes the focus back when the recording's editor closes. */
    recordingTriggerRef: RefObject<HTMLButtonElement | null>;
    setRecordingSession: (session: CourseSyllabusItem) => void;
}) {
    const { hasFullAccess, canManageCourse } = useCourseContext();
    const hasManagerActions = Boolean(
        course.capabilities?.can_manage_course ||
        course.capabilities?.can_manage_preview_access ||
        (localizationEditorEnabled && course.capabilities?.can_translate) ||
        (course.feature_flags?.management_workspace &&
            (course.capabilities?.can_view_learning_analytics ||
                course.capabilities?.can_grade_assessments ||
                course.capabilities?.can_manage_assessments ||
                course.capabilities?.can_manage_completion_rules ||
                course.capabilities?.can_manage_certificates ||
                course.capabilities?.can_manage_course_staff ||
                course.capabilities?.can_translate)),
    );
    if (!hasManagerActions) return null;
    return (
        <CourseActionsMenu>
            {course.capabilities?.can_manage_course && (
                <Link
                    to={courseManagementPath(course, 'content')}
                    aria-label={__('Edit', 'iarf-network')}
                    title={__('Edit', 'iarf-network')}
                    className="course-manager-action"
                >
                    <Icon name="list-check" />
                    <span>{__('Edit', 'iarf-network')}</span>
                </Link>
            )}
            <CourseTextQuickEdit
                key={`title-${course.id}`}
                course={course}
                field="title"
                triggerLabel={__('Edit title', 'iarf-network')}
            />
            <CourseTextQuickEdit
                key={`description-${course.id}`}
                course={course}
                field="description"
                triggerLabel={__('Edit description', 'iarf-network')}
            />
            {course.feature_flags?.management_workspace &&
                (course.capabilities?.can_manage_course ||
                    course.capabilities?.can_view_learning_analytics ||
                    course.capabilities?.can_grade_assessments ||
                    course.capabilities?.can_manage_assessments ||
                    course.capabilities?.can_manage_completion_rules ||
                    course.capabilities?.can_manage_certificates ||
                    course.capabilities?.can_manage_course_staff ||
                    course.capabilities?.can_translate) && (
                    <Link
                        to={courseManagementPath(course, 'overview')}
                        aria-label={__('Manage learning', 'iarf-network')}
                        title={__('Manage learning', 'iarf-network')}
                        className="course-manager-action"
                    >
                        <Icon name="chart-line" />
                        <span>{__('Manage learning', 'iarf-network')}</span>
                    </Link>
                )}
            {localizationEditorEnabled &&
                (course.capabilities?.can_manage_course || course.capabilities?.can_translate) && (
                    <Link
                        to={courseManagementPath(course, 'translations')}
                        aria-label={__('Languages and translation', 'iarf-network')}
                        title={__('Languages and translation', 'iarf-network')}
                        className="course-manager-action"
                    >
                        <Icon name="globe" />
                        <span>{__('Languages & translation', 'iarf-network')}</span>
                    </Link>
                )}
            <CoursePreviewAccessPanel
                key={`preview-access-${course.id}`}
                course={course}
                triggerClassName="course-manager-action"
            />
            {hasFullAccess && canManageCourse && activeTab === 'content' && selectedSession && (
                <button
                    ref={recordingTriggerRef}
                    type="button"
                    onClick={() => setRecordingSession(selectedSession)}
                    className="course-manager-action"
                >
                    <Icon name="video" />
                    <span>{__('Manage recording', 'iarf-network')}</span>
                </button>
            )}
            {coverSettings}
        </CourseActionsMenu>
    );
}
