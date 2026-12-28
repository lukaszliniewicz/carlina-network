import { type RefObject } from 'react';
import { Link } from 'react-router';
import type { ContentLanguage, Course, CourseContributor, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { __ } from '@/shared/i18n/wordpress';
import MaterialCard from '../../components/MaterialCard';
import CourseContributorProfiles from '../../components/CourseContributorProfiles';
import type { RecordingControl } from '../../components/LocalizedMediaPlayer';
import { SessionActivities } from '../../learning/CourseWorkPanel';
import { contributorTabLabel } from '../../utils/contributorLabels';
import { courseSessionPath } from '../../utils/permalinks';
import { sessionRecordingPlan } from '../../utils/recordingPlan';
import CourseSessionRecording from './CourseRecordingInfo';
import CourseUnitMeeting, { CourseUnitTimes } from './CourseSessionSchedule';
import CourseUnitReadings from './CourseUnitReadings';
import CourseUnitSection from './CourseUnitSection';
import ReturnToReading from './ReturnToReading';
import { UNIT_SECTION_ID, type UnitPageModel, type UnitPageSession } from './unitPageModel';

export type { UnitPageSession } from './unitPageModel';

interface CourseUnitPageProps {
    course: Course;
    /** The open unit, or a time slot with its session as `parent`. */
    session: UnitPageSession;
    /** Its sections, as the outline's contents list them. */
    model: UnitPageModel;
    isSessionPast: (session: CourseSyllabusItem) => boolean;
    isSessionUpcoming: (session: CourseSyllabusItem) => boolean;
    isEnrolled: boolean;
    isLoggedIn: boolean;
    language: string;
    languageRegistry: ContentLanguage[];
    contentLanguagePath: (path: string) => string;
    recordingControlRef: RefObject<RecordingControl | null>;
    seekStart: number | null;
    /** Offered after following a recording time from a text: back to the text. */
    textReturn: boolean;
    onTextReturn: () => void;
    displayTz: string;
    /** "This session isn't available in … yet", when the page fell back to the original. */
    fallbackNotice: string | null;
    contributors: CourseContributor[];
    /** The `lang` of a session's own title. */
    titleLang?: (row: CourseSyllabusItem) => string | undefined;
    completed: boolean;
    onToggleComplete: () => void;
}

/**
 * A unit's page under the banner (P11), in labelled sections that say what they hold: Meeting
 * while one is ahead, Recording (Video on a lesson), Readings, Resources, the activities, About,
 * and once a session held at several times is over, its Time slots. A time slot's page leads with
 * its own time, note and recording, then shows its session's readings, resources and
 * description, labelled as the session's: they are read from the session, never copied. Below
 * it, "Mark as complete" in the quiet form beside previous and next.
 */
export default function CourseUnitPage({
    course,
    session,
    model,
    isSessionPast,
    isSessionUpcoming,
    isEnrolled,
    isLoggedIn,
    language,
    languageRegistry,
    contentLanguagePath,
    recordingControlRef,
    seekStart,
    textReturn,
    onTextReturn,
    displayTz,
    fallbackNotice,
    contributors,
    titleLang,
    completed,
    onToggleComplete,
}: CourseUnitPageProps) {
    const { unit, slot } = model;
    const parent = session.parent;
    const unitHref = (row: CourseSyllabusItem) =>
        contentLanguagePath(courseSessionPath(course, row));
    const materials = session.attachments ?? [];
    const sharedMaterials = slot ? (unit.attachments ?? []) : [];

    // Previous and next step through the course's units; a time slot steps from its session.
    const units = course.syllabus ?? [];
    const position = units.findIndex((row) => String(row.id) === String(unit.id));
    const previous = position > 0 ? units[position - 1] : null;
    const next = position >= 0 && position < units.length - 1 ? units[position + 1] : null;

    // Before the session, whether it will be recorded is said under its times (P11).
    const plan = sessionRecordingPlan(course, session);
    const planInMeeting = model.meeting && !model.recording && plan !== 'unspecified';

    const resourcesLead = slot
        ? materials.length > 0
            ? __('This time’s own, then the session’s.', 'iarf-network')
            : __('The session’s files and links, the same at every time.', 'iarf-network')
        : __('Files and links to open or download.', 'iarf-network');
    const aboutTitle = slot
        ? __('About the session', 'iarf-network')
        : model.live
          ? __('About this session', 'iarf-network')
          : __('About this lesson', 'iarf-network');

    return (
        <div className="course-session-column animate-fade-in">
            {fallbackNotice && (
                // The amber classes follow the theme's warning colours, light and dark.
                <div
                    role="status"
                    className="course-session-notice border border-amber-200 bg-amber-50 text-amber-950"
                >
                    {fallbackNotice}
                </div>
            )}
            <CourseUnitMeeting
                course={course}
                model={model}
                displayTz={displayTz}
                isSessionPast={isSessionPast}
                occurrenceHref={unitHref}
                titleLang={titleLang}
                recordingPlan={planInMeeting ? plan : null}
            />
            <CourseSessionRecording
                course={course}
                session={session}
                isPast={isSessionPast(session)}
                isUpcoming={isSessionUpcoming(session)}
                isEnrolled={isEnrolled}
                language={language}
                languageRegistry={languageRegistry}
                href={unitHref}
                controlRef={recordingControlRef}
                startAt={seekStart}
                lesson={!model.live}
                planNote={!planInMeeting}
                parent={parent}
                parentIsPast={Boolean(parent && isSessionPast(parent))}
                parentIsUpcoming={Boolean(parent && isSessionUpcoming(parent))}
            />
            {textReturn && <ReturnToReading onReturn={onTextReturn} />}
            <CourseUnitReadings
                course={course}
                unit={unit}
                texts={model.texts}
                onTimeSlot={Boolean(slot)}
                language={language}
                contentLanguagePath={contentLanguagePath}
            />
            {model.resources > 0 && (
                <CourseUnitSection
                    id={UNIT_SECTION_ID.resources}
                    icon="paperclip"
                    title={__('Resources', 'iarf-network')}
                    lead={resourcesLead}
                >
                    {materials.length > 0 && (
                        <div className="course-material-list">
                            {materials.map((att) => (
                                <MaterialCard key={att.id} att={att} />
                            ))}
                        </div>
                    )}
                    {sharedMaterials.length > 0 && (
                        <div className={materials.length > 0 ? 'mt-6' : undefined}>
                            {materials.length > 0 && (
                                <h3 className="course-material-subheading">
                                    {__('From the session', 'iarf-network')}
                                </h3>
                            )}
                            <div className="course-material-list">
                                {sharedMaterials.map((att) => (
                                    <MaterialCard key={att.id} att={att} />
                                ))}
                            </div>
                        </div>
                    )}
                </CourseUnitSection>
            )}
            {course.feature_flags?.learner_course_work && isEnrolled && (
                <SessionActivities
                    courseId={Number(course.id)}
                    sessionId={Number(session.id)}
                    occurrence={Boolean(parent)}
                />
            )}
            {model.about && (
                <CourseUnitSection id={UNIT_SECTION_ID.about} icon="circle-info" title={aboutTitle}>
                    {unit.description && (
                        <SafeHtml
                            as="div"
                            className="course-session-introduction prose max-w-none"
                            html={unit.description}
                        />
                    )}
                    {contributors.length > 0 && (
                        <div className="course-unit-people">
                            <CourseContributorProfiles
                                contributors={contributors}
                                compact
                                showContact
                                isLoggedIn={isLoggedIn}
                                title={contributorTabLabel(contributors)}
                                headingAs="h3"
                                sessionSection
                            />
                        </div>
                    )}
                </CourseUnitSection>
            )}
            <CourseUnitTimes
                model={model}
                displayTz={displayTz}
                isSessionPast={isSessionPast}
                occurrenceHref={unitHref}
                titleLang={titleLang}
            />
            {(isEnrolled || previous || next) && (
                <div className="course-unit-footer">
                    {isEnrolled && (
                        <button
                            type="button"
                            onClick={onToggleComplete}
                            className={`course-complete-button${completed ? ' is-complete' : ''}`}
                        >
                            {completed && <Icon name="check" />}
                            <span>
                                {completed
                                    ? __('Mark Incomplete', 'iarf-network')
                                    : __('Mark as Complete', 'iarf-network')}
                            </span>
                        </button>
                    )}
                    {(previous || next) && (
                        <nav
                            className="course-unit-steps"
                            aria-label={__('Previous and next session', 'iarf-network')}
                        >
                            {previous && (
                                <Link to={unitHref(previous)} className="course-unit-step">
                                    <Icon name="chevron-left" />
                                    <span className="course-unit-step-text">
                                        <span className="course-unit-step-label">
                                            {__('Previous', 'iarf-network')}
                                        </span>
                                        <span
                                            className="course-unit-step-title"
                                            lang={titleLang?.(previous)}
                                        >
                                            {previous.title}
                                        </span>
                                    </span>
                                </Link>
                            )}
                            {next && (
                                <Link to={unitHref(next)} className="course-unit-step is-next">
                                    <span className="course-unit-step-text">
                                        <span className="course-unit-step-label">
                                            {__('Next', 'iarf-network')}
                                        </span>
                                        <span
                                            className="course-unit-step-title"
                                            lang={titleLang?.(next)}
                                        >
                                            {next.title}
                                        </span>
                                    </span>
                                    <Icon name="chevron-right" />
                                </Link>
                            )}
                        </nav>
                    )}
                </div>
            )}
        </div>
    );
}
