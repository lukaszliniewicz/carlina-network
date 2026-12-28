import type { Dispatch, ReactNode, RefObject, SetStateAction } from 'react';
import { Link } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { __ } from '@/shared/i18n/wordpress';
import CourseCalendarHeaderButton from '../../../components/CourseCalendarHeaderButton';
import CourseShareButton from '../../../share/CourseShareButton';
import { useCourseContext } from '../courseContextState';
import type { CourseLanguages } from '../courseLanguages';
import { ROOT } from '../courseSettings';
import CourseLanguageSwitch from './CourseLanguageSwitch';
import CourseManagerMenu from './CourseManagerMenu';

/** Above the cover: back to the catalogue, the timezone, and what can be done with the item. */
export default function CoursePageToolbar({
    course,
    activeTab,
    selectedSession,
    languages,
    localizationEditorEnabled,
    displayTz,
    setDisplayTz,
    coverSettings,
    recordingTriggerRef,
    setRecordingSession,
}: {
    course: Course;
    activeTab: string;
    selectedSession: CourseSyllabusItem | null;
    languages: CourseLanguages;
    localizationEditorEnabled: boolean;
    displayTz: string;
    setDisplayTz: Dispatch<SetStateAction<string>>;
    coverSettings: ReactNode;
    recordingTriggerRef: RefObject<HTMLButtonElement | null>;
    setRecordingSession: (session: CourseSyllabusItem) => void;
}) {
    const { hasFullAccess, setTourStepIndex, setRunTour } = useCourseContext();
    return (
        <div className="course-page-toolbar">
            <Link
                to={`${ROOT}/courses`}
                aria-label={__('Back to E-Learning Platform', 'iarf-network')}
                className="course-back-link"
            >
                <Icon name="arrow-left" />
                <span>{__('E-Learning Platform', 'iarf-network')}</span>
            </Link>
            {course.timezone && (
                <div className="course-timezone">
                    <Icon name="clock" />
                    <TimezoneCombobox
                        value={displayTz}
                        onChange={setDisplayTz}
                        label={
                            <>
                                <span aria-hidden="true">{__('Times in', 'iarf-network')}</span>
                                <span className="sr-only">
                                    {__('Times converted to your timezone:', 'iarf-network')}
                                </span>
                            </>
                        }
                        className="course-timezone-picker"
                        labelClassName="course-timezone-label"
                        inputClassName="course-timezone-input"
                    />
                </div>
            )}
            <div className="course-page-utilities tour-actions">
                <CourseLanguageSwitch course={course} languages={languages} />
                <CourseShareButton
                    key={`share-${course.id}`}
                    course={course}
                    page={activeTab === 'content' ? selectedSession : null}
                />
                <CourseCalendarHeaderButton key={`calendar-${course.id}`} course={course} compact />
                {hasFullAccess && (
                    <button
                        type="button"
                        onClick={() => {
                            setTourStepIndex(0);
                            setRunTour(true);
                        }}
                        aria-label={__('Take a tour', 'iarf-network')}
                        title={__('Take a tour', 'iarf-network')}
                        className="course-utility-button course-utility-button--worded"
                    >
                        <Icon name="compass" />
                        <span aria-hidden="true">{__('Take a tour', 'iarf-network')}</span>
                    </button>
                )}
                <CourseManagerMenu
                    course={course}
                    activeTab={activeTab}
                    selectedSession={selectedSession}
                    localizationEditorEnabled={localizationEditorEnabled}
                    coverSettings={coverSettings}
                    recordingTriggerRef={recordingTriggerRef}
                    setRecordingSession={setRecordingSession}
                />
            </div>
        </div>
    );
}
