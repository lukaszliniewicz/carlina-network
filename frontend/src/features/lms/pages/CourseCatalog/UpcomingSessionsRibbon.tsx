import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { formatDateTime, interfaceLocale } from '@/shared/i18n';
import { getUserTimezone } from '@/shared/utils/userTimezone';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { coursePath, courseSessionPath } from '@/features/lms/utils/permalinks';
import CourseRouteLink from '@/features/lms/components/CourseRouteLink';
import { courseTextLanguage } from '@/features/lms/utils/courseTextLanguage';
import {
    catalogueOffersJoin,
    catalogueSessionMeetings,
    isMeetingLive,
    type CatalogueMeeting,
} from '@/features/lms/utils/liveMeetings';
import { useNow } from '@/features/lms/utils/useNow';
import './catalogueJoin.css';

interface UpcomingSessionsRibbonProps {
    courses: Course[];
    limit?: number;
    /** Opens the catalogue's calendar, which has the sessions a phone does not show here. */
    onShowCalendar?: () => void;
}

interface UpcomingSessionCard {
    course: Course;
    meeting: CatalogueMeeting;
    startsAt: Date;
}

export default function UpcomingSessionsRibbon({
    courses,
    limit = 4,
    onShowCalendar,
}: UpcomingSessionsRibbonProps) {
    const viewerZone = getUserTimezone();
    const now = useNow();
    // One entry per session: its soonest meeting that has not ended, so a session under way
    // stays here, with Join, until it ends. The list read carries dates and never a link.
    const allSessions = courses
        .filter((course) => course.status === 'published' && course.is_completed != 1)
        .flatMap<UpcomingSessionCard>((course) =>
            catalogueSessionMeetings(course, now).map((meeting) => ({
                course,
                meeting,
                startsAt: new Date(meeting.startMs),
            })),
        )
        .sort((left, right) => left.startsAt.getTime() - right.startsAt.getTime());
    const sessions = allSessions.slice(0, Math.max(1, limit));

    if (!sessions.length) return null;

    return (
        <section
            className="upcoming-sessions-ribbon mb-7"
            aria-label={__('Coming up', 'iarf-network')}
        >
            <div className="mb-2.5 flex items-baseline justify-between gap-4 px-0.5">
                <div className="text-[11px] font-bold uppercase tracking-[0.16em] text-gray-500">
                    {__('Coming up', 'iarf-network')}
                </div>
                {allSessions.length > 1 && onShowCalendar ? (
                    <button
                        type="button"
                        onClick={onShowCalendar}
                        className="-my-2 inline-flex min-h-11 items-center text-xs font-bold text-primary sm:hidden"
                    >
                        {sprintf(
                            /* translators: %d: the number of further upcoming sessions. */
                            __('+%d later', 'iarf-network'),
                            allSessions.length - 1,
                        )}
                    </button>
                ) : (
                    <span className="text-xs text-gray-500 sm:hidden">
                        {__('Next session', 'iarf-network')}
                    </span>
                )}
                <span className="hidden text-xs text-gray-500 sm:inline">
                    {__('Times shown in your timezone', 'iarf-network')}
                </span>
            </div>

            <div className="upcoming-sessions-bar overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                <div className="flex min-w-0">
                    {sessions.map((session, index) => {
                        const { course, meeting, startsAt } = session;
                        const sessionId = meeting.sessionId;
                        const sessionTitle = meeting.title || __('Session', 'iarf-network');
                        const href =
                            sessionId > 0
                                ? courseSessionPath(course, sessionId)
                                : coursePath(course);
                        // Join only for someone who may view the content; the join address
                        // checks again before it forwards to any meeting.
                        const joinable =
                            Boolean(course.capabilities?.can_view_content) &&
                            catalogueOffersJoin(meeting, now);
                        const month = formatDateTime(startsAt, {
                            month: 'short',
                            timeZone: viewerZone,
                        }).toUpperCase();
                        const day = formatDateTime(startsAt, {
                            day: 'numeric',
                            timeZone: viewerZone,
                        });
                        const when = formatDateTime(startsAt, {
                            weekday: 'short',
                            hour: 'numeric',
                            minute: '2-digit',
                            timeZoneName: 'short',
                            timeZone: viewerZone,
                        });
                        const visibility =
                            index === 0
                                ? 'flex'
                                : index === 1
                                  ? 'hidden sm:flex'
                                  : 'hidden lg:flex';
                        const divider =
                            index === 0
                                ? ''
                                : index === 1
                                  ? 'sm:border-l sm:border-gray-100'
                                  : 'lg:border-l lg:border-gray-100';

                        return (
                            <div
                                key={`${course.id}:${sessionId || startsAt.toISOString()}`}
                                className={`${visibility} ${divider} upcoming-sessions-cell min-w-0 flex-1 items-center`}
                            >
                                <CourseRouteLink
                                    course={course}
                                    to={href}
                                    className="group flex min-w-0 flex-1 items-center gap-3.5 self-stretch px-4 py-3.5 no-underline transition-colors hover:bg-[var(--iarf-appearance-sunken)] focus-visible:bg-[var(--iarf-appearance-sunken)] focus-visible:outline-none"
                                >
                                    <span className="upcoming-sessions-date flex w-11 shrink-0 flex-col items-center justify-center border-r border-gray-100 pr-3 text-center">
                                        <span className="text-[11px] font-bold uppercase tracking-[0.12em] text-primary">
                                            {month}
                                        </span>
                                        <span className="mt-0.5 text-xl font-semibold leading-none text-gray-900">
                                            {day}
                                        </span>
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span
                                            className="line-clamp-2 text-xs font-semibold leading-4 text-gray-600"
                                            lang={courseTextLanguage(course, interfaceLocale)}
                                        >
                                            {course.title}
                                        </span>
                                        <span
                                            className="mt-0.5 block truncate text-sm font-semibold leading-snug text-gray-900 group-hover:text-primary"
                                            lang={courseTextLanguage(course, interfaceLocale)}
                                        >
                                            {sessionTitle}
                                        </span>
                                        <span className="mt-1 flex items-center gap-1.5 text-xs text-gray-500">
                                            {isMeetingLive(meeting, now) ? (
                                                <span className="catalogue-live-label">
                                                    {__('Live now', 'iarf-network')}
                                                </span>
                                            ) : (
                                                <Icon
                                                    name="clock"
                                                    className="text-[10px] text-gray-400"
                                                />
                                            )}
                                            <span className="truncate">{when}</span>
                                        </span>
                                    </span>
                                    {!joinable && (
                                        <Icon
                                            name="chevron-right"
                                            className="shrink-0 text-xs text-gray-300 transition-transform group-hover:translate-x-0.5 group-hover:text-primary"
                                        />
                                    )}
                                </CourseRouteLink>
                                {joinable && (
                                    <CourseRouteLink
                                        course={course}
                                        to={coursePath(course, 'join')}
                                        className="catalogue-join-button mr-3"
                                    >
                                        <Icon name="video" />
                                        {__('Join', 'iarf-network')}
                                        <span className="sr-only">{sessionTitle}</span>
                                    </CourseRouteLink>
                                )}
                            </div>
                        );
                    })}
                </div>
            </div>
        </section>
    );
}
