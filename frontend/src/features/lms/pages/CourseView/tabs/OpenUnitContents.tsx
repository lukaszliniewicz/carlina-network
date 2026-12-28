import { useLocation } from 'react-router';
import type { Course } from '@/types';
import { _x } from '@/shared/i18n/wordpress';
import type { CourseUnit } from '../../../utils/courseUnits';
import { courseTextPath } from '../../../utils/permalinks';
import { useCourseContext } from '../courseContextState';
import { CourseUnitContents, type OutlineProps } from '../CourseOutline';
import { courseOutlineNames } from '../courseOutlineProps';
import { unitPosition } from '../unitPosition';
import type { UnitPageModel } from '../unitPageModel';
import { useContentLanguagePath } from '../useContentLanguagePath';
import type { CourseOutlineState } from '../useCourseOutlineState';

/** The open unit's sections, in the outline's place until the reader asks for the whole list. */
export default function OpenUnitContents({
    course,
    selectedSession,
    unitModel,
    outline,
    outlineState: { setOutlineListOn, outlineRef },
    onNavigate,
}: {
    course: Course;
    selectedSession: CourseUnit;
    unitModel: UnitPageModel;
    outline: OutlineProps;
    outlineState: CourseOutlineState;
    /** Called after a section is chosen, so a sheet can close. */
    onNavigate?: () => void;
}) {
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const { isEnrolled } = useCourseContext();
    const { allLabel } = courseOutlineNames(course);
    const units = course.syllabus ?? [];
    const at = units.findIndex((unit) => Number(unit.id) === Number(unitModel.unit.id));
    return (
        <CourseUnitContents
            model={unitModel}
            position={unitPosition(course, unitModel.unit)}
            allLabel={allLabel}
            onAll={() => {
                setOutlineListOn(location.key);
                // The button goes with the contents: focus moves to the open unit
                // in the list that replaces them, in the sidebar or the sheet.
                window.requestAnimationFrame(() => {
                    const scope =
                        document.querySelector('.course-outline-sheet[open]') ?? outlineRef.current;
                    (
                        scope?.querySelector<HTMLElement>(
                            '.course-outline-list [aria-current="page"]',
                        ) ?? scope?.querySelector<HTMLElement>('.course-outline-list a')
                    )?.focus({ preventScroll: true });
                });
            }}
            recordingLabel={
                unitModel.live
                    ? _x('Recording', 'noun, section heading', 'iarf-network')
                    : _x('Video', 'noun, section heading on a lesson', 'iarf-network')
            }
            aboutLabel={_x('About', 'a section of a session page', 'iarf-network')}
            activitySource={
                isEnrolled && course.feature_flags?.learner_course_work
                    ? {
                          courseId: Number(course.id),
                          sessionId: Number(selectedSession.id),
                          occurrence: Boolean(selectedSession.parent),
                      }
                    : null
            }
            href={outline.href}
            textHref={(entry) =>
                contentLanguagePath(courseTextPath(course, unitModel.unit, entry.id))
            }
            next={at >= 0 ? (units[at + 1] ?? null) : null}
            nextLabel={_x(
                'Next',
                'the next session ahead, a tag in the list of sessions',
                'iarf-network',
            )}
            currentId={selectedSession.id}
            onNavigate={onNavigate}
            titleLang={outline.titleLang}
        />
    );
}
