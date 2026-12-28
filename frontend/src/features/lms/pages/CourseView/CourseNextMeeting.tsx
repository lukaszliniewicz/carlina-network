import { useId, useState, type MouseEvent } from 'react';
import type { CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { displayLocale } from '@/shared/i18n/locale';
import {
    formatMeetingStart,
    formatMeetingStartCompact,
    isMeetingLive,
    slotName,
    type CourseMeeting,
    type NextCourseMeeting,
} from '../../utils/liveMeetings';
import './courseNextMeeting.css';

const meetingTitle = (meeting: CourseMeeting) => meeting.slot?.title || meeting.unit.title;

/**
 * A Join link to a meeting the read carries a link for. A view has at most one filled Join
 * (`course-join-button`, in the course header); a session's own page has none, its Join being
 * the outlined `course-join-quiet` in the banner and in the meeting's row; any other is the
 * quiet text link (`course-join-link`, without the icon).
 */
export function JoinLink({
    meeting,
    className,
    label = __('Join', 'iarf-network'),
    icon = true,
    onClick,
}: {
    meeting: CourseMeeting;
    className: string;
    label?: string;
    icon?: boolean;
    onClick?: (event: MouseEvent<HTMLAnchorElement>) => void;
}) {
    return (
        <a
            href={meeting.joinUrl}
            target="_blank"
            rel="noopener noreferrer"
            className={className}
            onClick={onClick}
            aria-label={sprintf(
                /* translators: %s: the title of the live session or time slot. */
                __('Join: %s', 'iarf-network'),
                meetingTitle(meeting),
            )}
        >
            {icon && <Icon name="video" />}
            <span>{label}</span>
        </a>
    );
}

/** The `lang` of a session's or a time slot's own title, when it differs from the page's. */
export type TitleLanguage = (row: CourseSyllabusItem) => string | undefined;

export function LiveBadge() {
    return (
        <span className="course-live-badge">
            <span className="course-live-dot" aria-hidden="true" />
            {__('Live now', 'iarf-network')}
        </span>
    );
}

/**
 * The time in the reading page's bar: the full form, and below 640 px a short one in its place
 * on screen ("19 Dec, 17:00"). The short one is hidden from assistive technology; the full one
 * stays readable to it at every width.
 */
function BarTime({ full, short }: { full: string; short: string }) {
    return (
        <span className="course-next-session-bar-time">
            <span className="course-next-session-full">{full}</span>
            <span className="course-next-session-short" aria-hidden="true">
                {short}
            </span>
        </span>
    );
}

/** How many of a session's times the header lists before "+N more times". */
const TIMES_SHOWN = 2;

/**
 * The course header's next-session line, on every tab: "Next: Sat 19 Dec, 17:00 CET" with
 * the header's one filled Join, and "Live now" from ten minutes before the start. A session
 * held at several times lists them instead, numbered and alike, each with the same quiet
 * Join and no filled button, so that no time looks like the main one. Nothing is laid over the
 * cover. Join appears only for someone who may view the content, and only when the read
 * carries a link.
 *
 * `bar` is the reading page's compact form (lessons plan 6.3): the next time, muted, and Join
 * as a text link; filled, with "Live now", only while the meeting is live. No other times.
 *
 * `own` is a unit's page and its own meetings (lessons plan 6.2): the time without "Next:", and
 * the time slot's name before it when the session is held at several times.
 */
export function CourseNextSessionLine({
    next,
    now,
    timeZone,
    canViewContent,
    variant = 'banner',
    own = false,
    titleLang,
    liveName,
}: {
    next: NextCourseMeeting | null;
    now: number;
    timeZone: string;
    canViewContent: boolean;
    variant?: 'banner' | 'bar';
    own?: boolean;
    titleLang?: TitleLanguage;
    /** In the bar, how to name the live meeting when it is not the page's own. */
    liveName?: { title: string; row: CourseSyllabusItem };
}) {
    const [allTimesShown, setAllTimesShown] = useState(false);
    const otherTimesId = useId();
    if (!next) return null;
    const { meeting, sessionMeetings } = next;
    const locale = displayLocale();
    const live = isMeetingLive(meeting, now);
    const canJoin = canViewContent && meeting.joinUrl !== '';
    const start = formatMeetingStart(meeting.startMs, timeZone, locale);
    const nextStart = own
        ? start
        : sprintf(
              /* translators: %s: day, date and time of the next live session, with the time zone, e.g. "Sat 19 Dec, 17:00 CET". */
              __('Next: %s', 'iarf-network'),
              start,
          );
    const ownSlot = own ? meeting.slot : null;
    // While live, the filled Join says enough; the time stays for someone who cannot join.
    const when = live ? (canJoin ? '' : start) : nextStart;

    if (variant === 'bar') {
        const short = formatMeetingStartCompact(meeting.startMs, timeZone, locale);
        return (
            <div className="course-next-session is-bar">
                {live ? (
                    <>
                        <LiveBadge />
                        {liveName && (
                            <span
                                className="course-next-session-bar-title"
                                lang={titleLang?.(liveName.row)}
                            >
                                {liveName.title}
                            </span>
                        )}
                        {canJoin ? (
                            <JoinLink meeting={meeting} className="course-join-button" />
                        ) : (
                            <BarTime full={start} short={short} />
                        )}
                    </>
                ) : (
                    <>
                        <BarTime full={nextStart} short={short} />
                        {canJoin && (
                            <JoinLink meeting={meeting} className="course-join-link" icon={false} />
                        )}
                    </>
                )}
            </div>
        );
    }

    if (sessionMeetings.length > 1) {
        const moreTimes = sessionMeetings.length - TIMES_SHOWN;
        const shownTimes =
            allTimesShown || moreTimes <= 0
                ? sessionMeetings
                : sessionMeetings.slice(0, TIMES_SHOWN);
        return (
            <div className="course-next-session is-list">
                {/* A unit's own page has its title as the heading; elsewhere name the session. */}
                {!own && (
                    <p className="course-next-session-when">
                        {interpolate(
                            /* translators: <title/> is the title of the next session, whose times are listed under this line. */
                            __('Next session: <title/>', 'iarf-network'),
                            {
                                title: (
                                    <span lang={titleLang?.(meeting.unit)}>
                                        {meeting.unit.title}
                                    </span>
                                ),
                            },
                        )}
                    </p>
                )}
                <ol id={otherTimesId} role="list" className="course-next-session-times">
                    {shownTimes.map((slotMeeting) => (
                        <li key={slotMeeting.slot?.id ?? slotMeeting.unit.id}>
                            <span className="course-dot-list course-next-session-time-row">
                                {isMeetingLive(slotMeeting, now) && (
                                    <span className="course-dot-item">
                                        <LiveBadge />
                                    </span>
                                )}
                                <span className="course-dot-item">
                                    {formatMeetingStart(slotMeeting.startMs, timeZone, locale)}
                                </span>
                                <span
                                    className="course-dot-item"
                                    lang={titleLang?.(slotMeeting.slot ?? slotMeeting.unit)}
                                >
                                    {slotName(slotMeeting)}
                                </span>
                                {canViewContent && slotMeeting.joinUrl && (
                                    <span className="course-dot-item">
                                        <JoinLink
                                            meeting={slotMeeting}
                                            className="course-join-link"
                                            icon={false}
                                        />
                                    </span>
                                )}
                            </span>
                        </li>
                    ))}
                </ol>
                {moreTimes > 0 && (
                    <button
                        type="button"
                        className="course-next-session-more"
                        aria-expanded={allTimesShown}
                        aria-controls={otherTimesId}
                        onClick={() => setAllTimesShown((shown) => !shown)}
                    >
                        {sprintf(
                            /* translators: %d: how many other upcoming time slots the session has. */
                            _n('+%d more time', '+%d more times', moreTimes, 'iarf-network'),
                            moreTimes,
                        )}
                        <Icon name="chevron-down" />
                    </button>
                )}
            </div>
        );
    }

    return (
        <div className="course-next-session">
            <div className="course-next-session-row">
                {/* Items separated by "·" that never begins or ends a line (course-dot-list). */}
                <p className="course-dot-list course-next-session-when">
                    {live && (
                        <span className="course-dot-item">
                            <LiveBadge />
                        </span>
                    )}
                    {ownSlot && (
                        <span className="course-dot-item" lang={titleLang?.(ownSlot)}>
                            {slotName({ unit: meeting.unit, slot: ownSlot })}
                        </span>
                    )}
                    {when && (
                        <span
                            className={`course-dot-item ${live ? 'course-next-session-time' : ''}`}
                        >
                            {when}
                        </span>
                    )}
                </p>
                {/* On the session's own page Join is quiet: the meeting's row under the tabs
                    has it again with the passcode (9 December). */}
                {canJoin && (
                    <JoinLink
                        meeting={meeting}
                        className={own ? 'course-join-quiet' : 'course-join-button'}
                    />
                )}
            </div>
        </div>
    );
}
