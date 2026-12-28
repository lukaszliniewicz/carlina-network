import { Suspense, lazy, useState } from 'react';
import { Link } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { displayLocale } from '@/shared/i18n/locale';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { formatMeetingStart, slotName } from '../../utils/liveMeetings';
import { sessionStartMs } from '../../utils/courseCalendarExport';
import CourseUnitSection from './CourseUnitSection';
import { UNIT_SECTION_ID, type UnitPageModel } from './unitPageModel';

const CourseCalendarDialog = lazy(() =>
    loadChunkWithRecovery(() => import('../../components/CourseCalendarDialog')),
);

type TitleLang = (row: CourseSyllabusItem) => string | undefined;

interface MeetingProps {
    course: Course;
    model: UnitPageModel;
    displayTz: string;
    isSessionPast: (session: CourseSyllabusItem) => boolean;
    occurrenceHref: (occurrence: CourseSyllabusItem) => string;
    titleLang?: TitleLang;
    /** Said under the times before the session, where it helps someone decide whether to join. */
    recordingPlan?: 'planned' | 'not_planned' | null;
}

const durationLabel = (minutes: number) =>
    sprintf(
        /* translators: %d: length of the session in minutes. */
        _n('%d minute', '%d minutes', minutes, 'iarf-network'),
        minutes,
    );

/** The first paragraph of a time slot's note, as plain text for one line under its name. */
const firstLine = (html: string | null | undefined): string => {
    if (!html) return '';
    const body = new DOMParser().parseFromString(html, 'text/html').body;
    const first = Array.from(body.children).find((child) => child.textContent?.trim());
    return (first ?? body).textContent?.replace(/\s+/g, ' ').trim() ?? '';
};

/** The meeting's passcode, selectable in one click. */
function Passcode({ code }: { code: string }) {
    return (
        <span className="course-meeting-passcode">
            <Icon name="key" />
            <span>
                {interpolate(
                    /* translators: <code/> is the meeting passcode. */
                    __('Passcode: <code/>', 'iarf-network'),
                    { code: <span className="course-meeting-passcode-code">{code}</span> },
                )}
            </span>
        </span>
    );
}

/**
 * One meeting as a row (lessons plan 6.2, zone 1): a time slot's name and the first line of its
 * note, the time in the reader's zone as the banner writes it, the length, then Join as a quiet
 * button with the passcode beside it. A session page has no filled Join: the banner's is quiet
 * too, so the two read as one (9 December). The name links to the slot's page unless it is
 * this page.
 */
function MeetingRow({
    row,
    unit,
    displayTz,
    isSessionPast,
    named = false,
    href,
    note = '',
    titleLang,
}: {
    row: CourseSyllabusItem;
    unit: CourseSyllabusItem;
    displayTz: string;
    isSessionPast: (session: CourseSyllabusItem) => boolean;
    /** Show the time slot's name. */
    named?: boolean;
    /** The time slot's own page, when the row is not on it. */
    href?: string;
    note?: string;
    titleLang?: TitleLang;
}) {
    const past = isSessionPast(row);
    const startMs = sessionStartMs(row);
    const name = named ? slotName({ unit, slot: row }) : '';
    const minutes = row.duration_minutes && row.duration_minutes > 0 ? row.duration_minutes : 0;
    const title = named ? row.title : unit.title;
    return (
        <li className={`course-meeting-row ${past ? 'is-past' : ''}`}>
            <div className="course-meeting-row-main">
                {name && (
                    <h3 className="course-meeting-row-name" lang={titleLang?.(row)}>
                        {href ? <Link to={href}>{name}</Link> : name}
                    </h3>
                )}
                {note && <p className="course-meeting-row-note">{note}</p>}
                <p className="course-dot-list course-meeting-row-when">
                    <span className="course-dot-item">
                        {startMs !== null
                            ? formatMeetingStart(startMs, displayTz, displayLocale())
                            : __('Time to be confirmed', 'iarf-network')}
                    </span>
                    {minutes > 0 && (
                        <span className="course-dot-item">{durationLabel(minutes)}</span>
                    )}
                </p>
            </div>
            {!past && (
                <div className="course-meeting-row-actions">
                    {row.zoom_join_url ? (
                        <>
                            <a
                                href={row.zoom_join_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="course-join-quiet"
                                aria-label={sprintf(
                                    /* translators: %s: the title of the live session or time slot. */
                                    __('Join: %s', 'iarf-network'),
                                    title,
                                )}
                            >
                                <Icon name="video" />
                                <span>{__('Join', 'iarf-network')}</span>
                            </a>
                            {row.zoom_passcode && <Passcode code={row.zoom_passcode} />}
                        </>
                    ) : (
                        <span className="course-meeting-row-pending">
                            {__('Meeting link not yet available.', 'iarf-network')}
                        </span>
                    )}
                </div>
            )}
        </li>
    );
}

/** "Add to calendar" for this page's meeting, in the dialog the course header opens. */
function AddToCalendar({ course, sessionId }: { course: Course; sessionId: number }) {
    const [open, setOpen] = useState(false);
    if (course.status !== 'published') return null;
    return (
        <>
            <button
                type="button"
                className="course-meeting-calendar"
                aria-haspopup="dialog"
                onClick={() => setOpen(true)}
            >
                <Icon name="calendar-plus" />
                <span>{__('Add to calendar', 'iarf-network')}</span>
            </button>
            {open && (
                <Suspense fallback={null}>
                    <CourseCalendarDialog
                        course={course}
                        initialSessionId={sessionId}
                        onClose={() => setOpen(false)}
                    />
                </Suspense>
            )}
        </>
    );
}

/**
 * Meeting, the first section of a unit's page while a meeting is ahead (P11). One meeting: its
 * row. A session held at several times: a row for each, with its name, the first line of its
 * own note and its own Join, so nobody has to open a slot to find its link; the page never says
 * the times are the same. A time slot's page leads with its own time and its whole note, then
 * the session's other times.
 */
export default function CourseUnitMeeting({
    course,
    model,
    displayTz,
    isSessionPast,
    occurrenceHref,
    titleLang,
    recordingPlan = null,
}: MeetingProps) {
    const { unit, slot, slots, note } = model;
    if (!model.meeting) return null;
    const several = slots.length > 1;
    const rowNote = (row: CourseSyllabusItem) =>
        row.description && row.description !== unit.description ? firstLine(row.description) : '';
    const ahead = (slot ? [slot] : several ? slots : [slots[0] ?? unit]).find(
        (row) => !isSessionPast(row) && sessionStartMs(row) !== null,
    );
    const footer = (ahead || recordingPlan) && (
        <div className="course-meeting-footer">
            {ahead && <AddToCalendar course={course} sessionId={Number(ahead.id)} />}
            {recordingPlan && (
                <p className="course-recording-plan-note course-meeting-plan-note">
                    <Icon name="play" />
                    {recordingPlan === 'planned'
                        ? __('A recording is planned for this session.', 'iarf-network')
                        : __('No recording is planned for this session.', 'iarf-network')}
                </p>
            )}
        </div>
    );

    if (slot) {
        const others = slots.filter((row) => String(row.id) !== String(slot.id));
        return (
            <CourseUnitSection
                id={UNIT_SECTION_ID.meeting}
                icon="video"
                title={__('Meeting', 'iarf-network')}
                lead={
                    several
                        ? sprintf(
                              /* translators: %d: how many times the session is held (2 or more). */
                              _n(
                                  'One of the %d times this session is held.',
                                  'One of the %d times this session is held.',
                                  slots.length,
                                  'iarf-network',
                              ),
                              slots.length,
                          )
                        : undefined
                }
            >
                <ul className="course-meeting-rows">
                    <MeetingRow
                        row={slot}
                        unit={unit}
                        displayTz={displayTz}
                        isSessionPast={isSessionPast}
                        named
                        titleLang={titleLang}
                    />
                </ul>
                {note && (
                    <SafeHtml
                        as="div"
                        className="course-meeting-note prose max-w-none"
                        html={note}
                    />
                )}
                {footer}
                {others.length > 0 && (
                    <>
                        <h3 className="course-material-subheading course-meeting-others-heading">
                            {__('Other times', 'iarf-network')}
                        </h3>
                        <ul className="course-meeting-rows">
                            {others.map((row) => (
                                <MeetingRow
                                    key={row.id}
                                    row={row}
                                    unit={unit}
                                    displayTz={displayTz}
                                    isSessionPast={isSessionPast}
                                    named
                                    href={occurrenceHref(row)}
                                    note={rowNote(row)}
                                    titleLang={titleLang}
                                />
                            ))}
                        </ul>
                    </>
                )}
            </CourseUnitSection>
        );
    }

    return (
        <CourseUnitSection
            id={UNIT_SECTION_ID.meeting}
            icon="video"
            title={__('Meeting', 'iarf-network')}
            lead={
                several
                    ? sprintf(
                          /* translators: %d: how many times the session is held (2 or more). */
                          _n(
                              'Held at %d times. Join the one that suits you.',
                              'Held at %d times. Join the one that suits you.',
                              slots.length,
                              'iarf-network',
                          ),
                          slots.length,
                      )
                    : __('A live meeting online. Join it from here.', 'iarf-network')
            }
        >
            <ul className="course-meeting-rows">
                {several ? (
                    slots.map((row) => (
                        <MeetingRow
                            key={row.id}
                            row={row}
                            unit={unit}
                            displayTz={displayTz}
                            isSessionPast={isSessionPast}
                            named
                            href={occurrenceHref(row)}
                            note={rowNote(row)}
                            titleLang={titleLang}
                        />
                    ))
                ) : (
                    <MeetingRow
                        row={slots[0] ?? unit}
                        unit={unit}
                        displayTz={displayTz}
                        isSessionPast={isSessionPast}
                    />
                )}
            </ul>
            {footer}
        </CourseUnitSection>
    );
}

/**
 * Time slots, at the end of the page of a session held at several times once they are all
 * over (P11): each time with its name, the first line of its note and when it was held, linking
 * to its page, where its own recording and note are.
 */
export function CourseUnitTimes({
    model,
    displayTz,
    isSessionPast,
    occurrenceHref,
    titleLang,
}: Omit<MeetingProps, 'course'>) {
    const { unit, slots } = model;
    if (!model.times) return null;
    return (
        <CourseUnitSection
            id={UNIT_SECTION_ID.times}
            icon="calendar"
            title={__('Time slots', 'iarf-network')}
            lead={__('Each time has its own page, with its own notes.', 'iarf-network')}
        >
            <ul className="course-meeting-rows">
                {slots.map((row) => (
                    <MeetingRow
                        key={row.id}
                        row={row}
                        unit={unit}
                        displayTz={displayTz}
                        isSessionPast={isSessionPast}
                        named
                        href={occurrenceHref(row)}
                        note={
                            row.description && row.description !== unit.description
                                ? firstLine(row.description)
                                : ''
                        }
                        titleLang={titleLang}
                    />
                ))}
            </ul>
        </CourseUnitSection>
    );
}
