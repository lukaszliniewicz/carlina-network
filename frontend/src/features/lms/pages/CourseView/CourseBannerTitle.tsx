import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import {
    formatMeetingDays,
    formatMeetingStart,
    isMeetingLive,
    isPageMeeting,
    pageMeetings,
    type NextCourseMeeting,
    type PageRow,
} from '../../utils/liveMeetings';
import {
    CourseNextSessionLine,
    JoinLink,
    LiveBadge,
    type TitleLanguage,
} from './CourseNextMeeting';
import { hasRecordingToWatch } from '../../utils/recordingPlan';
import { unitPosition } from './unitPosition';
import './courseBanner.css';

/**
 * A meeting on a unit's page that is not the line with the filled Join: one quiet line, its
 * time and Join as a text link. The course's next meeting says "Next:"; the page's own, while
 * another meeting is live, says its time slot and time.
 */
function CourseQuietMeetingLine({
    next,
    now,
    timeZone,
    canViewContent,
    own = false,
    titleLang,
}: {
    next: NextCourseMeeting;
    now: number;
    timeZone: string;
    canViewContent: boolean;
    own?: boolean;
    titleLang: TitleLanguage;
}) {
    const { meeting } = next;
    const live = isMeetingLive(meeting, now);
    const start = formatMeetingStart(meeting.startMs, timeZone, displayLocale());
    return (
        <p className="course-dot-list course-unit-next">
            {live && (
                <span className="course-dot-item">
                    <LiveBadge />
                </span>
            )}
            {own && meeting.slot && (
                <span className="course-dot-item" lang={titleLang(meeting.slot)}>
                    {meeting.slot.title}
                </span>
            )}
            <span className="course-dot-item">
                {live || own
                    ? start
                    : sprintf(
                          /* translators: %s: day, date and time of the next live session, with the time zone, e.g. "Sat 19 Dec, 17:00 CET". */
                          __('Next: %s', 'iarf-network'),
                          start,
                      )}
            </span>
            {canViewContent && meeting.joinUrl && (
                <span className="course-dot-item">
                    <JoinLink meeting={meeting} className="course-join-link" icon={false} />
                </span>
            )}
        </p>
    );
}

/**
 * Another session's meeting that is live now, on a unit's page: it takes the banner's filled
 * Join ("Live now", the session's title, Join), since that is where the reader is expected.
 * Someone who may not join sees its time instead.
 */
function CourseLiveElsewhereLine({
    next,
    timeZone,
    canViewContent,
    titleLang,
}: {
    next: NextCourseMeeting;
    timeZone: string;
    canViewContent: boolean;
    titleLang: TitleLanguage;
}) {
    const { meeting } = next;
    const canJoin = canViewContent && meeting.joinUrl !== '';
    return (
        <div className="course-next-session">
            <div className="course-next-session-row">
                <p className="course-dot-list course-next-session-when">
                    <span className="course-dot-item">
                        <LiveBadge />
                    </span>
                    <span className="course-dot-item" lang={titleLang(meeting.unit)}>
                        {meeting.unit.title}
                    </span>
                    {!canJoin && (
                        <span className="course-dot-item course-next-session-time">
                            {formatMeetingStart(meeting.startMs, timeZone, displayLocale())}
                        </span>
                    )}
                </p>
                {canJoin && <JoinLink meeting={meeting} className="course-join-button" />}
            </div>
        </div>
    );
}

/** Brings the session's recording into view and moves the focus to it. */
function showRecording() {
    const section = document.getElementById('recording');
    if (!section) return;
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    section.scrollIntoView({ block: 'start', behavior: reduce ? 'auto' : 'smooth' });
    section.focus({ preventScroll: true });
}

/** Whether an element's text is cut by its line clamp. */
function useClamped(element: HTMLElement | null): boolean {
    const [clamped, setClamped] = useState(false);
    useEffect(() => {
        if (!element) return;
        // A first notice comes as soon as the element is observed.
        const observer = new ResizeObserver(() =>
            setClamped(element.scrollHeight > element.clientHeight + 1),
        );
        observer.observe(element);
        return () => observer.disconnect();
    }, [element]);
    return clamped;
}

/**
 * What the course banner says (lessons plan 6.2, decision 19). On a unit's page the unit leads:
 * the course's name is the small line above, a link to About, with "Session 2 of 4"; the
 * session's title is the page's `h1`; under it its own time and Join, or once it is over the
 * day it was held, its recording and the course's next meeting. A meeting of another session
 * that is live now takes the filled Join. A time slot's page leads with its session, the slot's
 * name and time under it. Every other tab keeps the course's title and the next-session line.
 */
export default function CourseBannerTitle({
    course,
    label,
    page,
    lang,
    titleLang,
    aboutHref,
    next,
    now,
    timeZone,
    canViewContent,
    isSessionPast,
    isSessionUpcoming,
}: {
    course: Course;
    /** The kind of item, "Course" or "Webinar", over the course's title. */
    label: string;
    /** The unit open on the Course Content tab, or null on any other view. */
    page: PageRow | null;
    /** The `lang` of the course's own text. */
    lang?: string;
    /** The `lang` of a session's or a time slot's own title. */
    titleLang: TitleLanguage;
    aboutHref: string;
    next: NextCourseMeeting | null;
    now: number;
    timeZone: string;
    canViewContent: boolean;
    isSessionPast: (session: CourseSyllabusItem) => boolean;
    isSessionUpcoming: (session: CourseSyllabusItem) => boolean;
}) {
    const [title, setTitle] = useState<HTMLHeadingElement | null>(null);
    const clamped = useClamped(title);

    if (!page)
        return (
            <>
                <span className="course-hero-eyebrow">{label}</span>
                <h1
                    className="course-hero-title font-heading text-gray-900 leading-tight"
                    lang={lang}
                >
                    {course.title}
                </h1>
                <CourseNextSessionLine
                    next={next}
                    now={now}
                    timeZone={timeZone}
                    canViewContent={canViewContent}
                    titleLang={titleLang}
                />
            </>
        );

    const unit = page.parent ?? page;
    const slot = page.parent ? page : null;
    const position = unitPosition(course, unit);
    // The unit's section (P7), named between the course and the position.
    const section = course.structure?.sections?.find((candidate) =>
        candidate.unit_ids.some((id) => Number(id) === Number(unit.id)),
    );
    // A single-session webinar often shares its title with its session: say it once.
    const sameTitle =
        !position && unit.title.trim().toLowerCase() === course.title.trim().toLowerCase();
    const { own, held } = pageMeetings(course, page, now);
    // Another session's meeting live now takes the filled Join; the page's own steps back.
    const liveElsewhere =
        next &&
        isMeetingLive(next.meeting, now) &&
        !isPageMeeting(next.meeting, own) &&
        !(own && isMeetingLive(own.meeting, now))
            ? next
            : null;
    const quietNext = next && !liveElsewhere && !isPageMeeting(next.meeting, own) ? next : null;
    const recording =
        canViewContent &&
        held !== null &&
        hasRecordingToWatch({
            course,
            session: page,
            isPast: isSessionPast(page),
            isUpcoming: isSessionUpcoming(page),
            parent: page.parent,
            parentIsPast: Boolean(page.parent && isSessionPast(page.parent)),
            parentIsUpcoming: Boolean(page.parent && isSessionUpcoming(page.parent)),
        });

    return (
        <>
            {/* The tour's step for the Course Content tab points here: short, and in view. */}
            <div className="course-hero-heading tour-content-main-header">
                <p className="course-dot-list course-hero-context">
                    <span className="course-dot-item">
                        <Link
                            to={aboutHref}
                            className="course-hero-course-link"
                            lang={sameTitle ? undefined : lang}
                        >
                            {sameTitle ? label : course.title}
                        </Link>
                    </span>
                    {section && (
                        <span className="course-dot-item course-hero-section">{section.title}</span>
                    )}
                    {position && <span className="course-dot-item">{position}</span>}
                </p>
                <h1
                    ref={setTitle}
                    className="course-hero-title course-hero-title--unit font-heading text-gray-900 leading-tight"
                    lang={titleLang(unit)}
                    title={clamped ? unit.title : undefined}
                >
                    {unit.title}
                </h1>
            </div>
            {liveElsewhere && (
                <CourseLiveElsewhereLine
                    next={liveElsewhere}
                    timeZone={timeZone}
                    canViewContent={canViewContent}
                    titleLang={titleLang}
                />
            )}
            {own &&
                (liveElsewhere ? (
                    <CourseQuietMeetingLine
                        next={own}
                        now={now}
                        timeZone={timeZone}
                        canViewContent={canViewContent}
                        titleLang={titleLang}
                        own
                    />
                ) : (
                    <CourseNextSessionLine
                        next={own}
                        now={now}
                        timeZone={timeZone}
                        canViewContent={canViewContent}
                        titleLang={titleLang}
                        own
                    />
                ))}
            {held && (
                <p className="course-dot-list course-unit-held">
                    {slot && (
                        <span className="course-dot-item" lang={titleLang(slot)}>
                            {slot.title}
                        </span>
                    )}
                    <span className="course-dot-item">
                        {sprintf(
                            /* translators: %s: the day a past session was held, e.g. "21 November 2026", or the days, e.g. "21 – 22 November 2026". */
                            __('Held on %s', 'iarf-network'),
                            formatMeetingDays(held.firstMs, held.lastMs, timeZone, displayLocale()),
                        )}
                    </span>
                </p>
            )}
            {(recording || quietNext) && (
                <div className="course-unit-actions">
                    {recording && (
                        <button
                            type="button"
                            className={liveElsewhere ? 'course-watch-link' : 'course-watch-button'}
                            onClick={showRecording}
                        >
                            {!liveElsewhere && <Icon name="play" />}
                            <span>{__('Watch the recording', 'iarf-network')}</span>
                        </button>
                    )}
                    {quietNext && (
                        <CourseQuietMeetingLine
                            next={quietNext}
                            now={now}
                            timeZone={timeZone}
                            canViewContent={canViewContent}
                            titleLang={titleLang}
                        />
                    )}
                </div>
            )}
        </>
    );
}
