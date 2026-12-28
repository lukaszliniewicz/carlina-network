import './courseDialogs.css';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { Course } from '@/types';
import { getSafeNavigationHref } from '@/shared/navigation/safeNavigation';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { interpolate } from '@/shared/i18n/interpolate';
import { courseSessionPath } from '../utils/permalinks';
import { withRoutePrefix } from '@/shared/navigation/routePrefix';
import { downloadIcsFile } from '@/features/calendar/utils/calendarExport';
import {
    buildCourseIcsCalendar,
    courseIcsFilename,
    describeCourseSession,
    flattenUpcomingCourseSessions,
    googleCalendarUrlForSession,
    outlookCalendarUrlsForSession,
    type CourseCalendarSession,
    type DescribedCourseSession,
} from '../utils/courseCalendarExport';

type Props = {
    course: Course;
    onClose: () => void;
    /** Leaf syllabus ID (an occurrence, or a single session) to select when the dialog opens. */
    initialSessionId?: number;
};

const formatSessionChoice = (session: CourseCalendarSession): string => {
    try {
        return new Date(session.startMs).toLocaleString(displayLocale(), {
            weekday: 'short',
            month: 'short',
            day: 'numeric',
            year: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            timeZoneName: 'short',
        });
    } catch {
        return session.title;
    }
};

const downloadIcsContent = (filename: string, content: string, count: number) => {
    downloadIcsFile({ filename, mime_type: 'text/calendar;charset=utf-8', content, count });
};

const externalLinkClassName =
    'course-dialog-button rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold transition-colors';

export default function CourseCalendarDialog({ course, onClose, initialSessionId }: Props) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const closeRef = useRef<HTMLButtonElement>(null);
    const titleId = useId();
    const settings = window.IARF_Settings;
    const calendarRoot = (settings?.app_root || '/network').replace(/\/$/, '');
    const signedIn = Number(settings?.user_id) > 0;
    const calendarPath =
        signedIn && settings?.user_slug
            ? `${calendarRoot}/members/${encodeURIComponent(settings.user_slug)}/calendar?sync=1`
            : `${calendarRoot}/calendar?sync=1`;
    const loginUrl = new URL(
        getSafeNavigationHref(settings?.login_url, '/wp-login.php', window.location.origin),
        window.location.origin,
    );
    loginUrl.searchParams.set('redirect_to', `${window.location.origin}${calendarPath}`);
    const calendarSyncHref = signedIn ? calendarPath : loginUrl.toString();
    useDocumentScrollLock();

    // Captured at mount (the dialog mounts on open), so the list never
    // relies on a frozen stale "now" from an earlier render.
    const [openedAt] = useState(() => Date.now());
    const sessions = useMemo(
        () => flattenUpcomingCourseSessions(course, openedAt),
        [course, openedAt],
    );
    const [selectedId, setSelectedId] = useState<number | null>(initialSessionId ?? null);
    const activeId = sessions.some((session) => session.sessionId === selectedId)
        ? selectedId
        : (sessions[0]?.sessionId ?? null);
    const selected = sessions.find((session) => session.sessionId === activeId) ?? null;

    const site = useMemo(
        () => ({ origin: window.location.origin, host: window.location.hostname }),
        [],
    );
    const described = useMemo(
        () =>
            new Map<number, DescribedCourseSession>(
                sessions.map((session) => [
                    session.sessionId,
                    describeCourseSession(
                        course,
                        session,
                        site,
                        // An exported event links the session page a reader can open:
                        // prefixed only when the course has this page's language.
                        withRoutePrefix(courseSessionPath(course, session.sessionId), course),
                    ),
                ]),
            ),
        [course, sessions, site],
    );

    useEffect(() => {
        const dialog = dialogRef.current;
        const returnFocus =
            document.activeElement instanceof HTMLElement ? document.activeElement : null;
        dialog?.showModal();
        closeRef.current?.focus();
        return () => {
            // React removes the dialog before passive cleanup, so native
            // dialog focus restoration alone can leave focus on the body.
            if (dialog?.open) dialog.close();
            if (returnFocus?.isConnected) returnFocus.focus({ preventScroll: true });
        };
    }, []);

    const downloadEvents = (scope: 'all' | 'single') => {
        const picked = scope === 'all' ? sessions : selected ? [selected] : [];
        if (picked.length === 0) return;
        const events = picked.map((session) => described.get(session.sessionId)!).filter(Boolean);
        const filename = courseIcsFilename(course, scope, selected?.sessionId);
        try {
            downloadIcsContent(
                filename,
                buildCourseIcsCalendar(course.title, events),
                events.length,
            );
            toast.success(
                scope === 'all'
                    ? sprintf(
                          /* translators: %d: the number of upcoming sessions saved in this file. */
                          _n(
                              '%d upcoming session downloaded.',
                              '%d upcoming sessions downloaded.',
                              events.length,
                              'iarf-network',
                          ),
                          events.length,
                      )
                    : __('Session downloaded.', 'iarf-network'),
            );
        } catch {
            toast.error(
                __('The calendar file could not be downloaded. Try again.', 'iarf-network'),
            );
        }
    };

    const selectedEvent = selected ? described.get(selected.sessionId) : undefined;
    const outlook = selectedEvent ? outlookCalendarUrlsForSession(selectedEvent) : null;

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                onCancel={(event) => {
                    event.preventDefault();
                    onClose();
                }}
                className="course-dialog fixed inset-0 m-auto max-h-[calc(100dvh-24px)] w-[calc(100vw-24px)] max-w-xl overflow-y-auto rounded-2xl border border-gray-200 bg-white p-0 text-gray-900 shadow-2xl backdrop:bg-slate-950/60"
            >
                <header className="flex items-start justify-between gap-4 border-b border-gray-100 px-5 py-4">
                    <div className="min-w-0">
                        <p className="text-xs font-bold uppercase tracking-[0.15em] text-blue-700">
                            {__('Add to calendar', 'iarf-network')}
                        </p>
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            id={titleId}
                            className="mt-1 text-gray-900"
                        >
                            {course.title}
                        </Heading>
                    </div>
                    <button
                        ref={closeRef}
                        type="button"
                        onClick={onClose}
                        aria-label={__('Close add to calendar', 'iarf-network')}
                        className="course-dialog-close h-10 w-10 flex-none rounded-lg text-gray-500"
                    >
                        <Icon name="xmark" />
                    </button>
                </header>

                <div className="space-y-5 p-5">
                    {sessions.length === 0 ? (
                        <p
                            role="status"
                            className="rounded-xl bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-600"
                        >
                            {__(
                                'There are no upcoming sessions to save. Session times may have passed or still be announced.',
                                'iarf-network',
                            )}
                        </p>
                    ) : (
                        <>
                            {sessions.length > 1 && (
                                <section
                                    aria-label={__('Save every upcoming session', 'iarf-network')}
                                    className="course-dialog-note rounded-xl border p-4"
                                >
                                    <button
                                        type="button"
                                        onClick={() => downloadEvents('all')}
                                        className="course-dialog-primary w-full rounded-lg px-5 py-2.5 text-sm font-bold transition-colors"
                                    >
                                        <Icon name="download" />
                                        {sprintf(
                                            /* translators: %d: the number of upcoming sessions. */
                                            _n(
                                                'Save %d upcoming session (.ics)',
                                                'Save all %d upcoming sessions (.ics)',
                                                sessions.length,
                                                'iarf-network',
                                            ),
                                            sessions.length,
                                        )}
                                    </button>
                                    <p className="mb-0 mt-2 text-xs leading-5">
                                        {interpolate(
                                            __(
                                                'Google Calendar cannot take many events from one link, so download the file and import it: on a computer open <link>Google Calendar</link>, then Settings → Import & export → Import.',
                                                'iarf-network',
                                            ),
                                            {
                                                link: (
                                                    <a
                                                        href="https://calendar.google.com/calendar/"
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="font-bold underline"
                                                    />
                                                ),
                                            },
                                        )}
                                    </p>
                                </section>
                            )}

                            {sessions.length > 1 && (
                                <div>
                                    <label
                                        htmlFor="course-calendar-session"
                                        className="mb-2 block text-sm font-bold text-gray-800"
                                    >
                                        {__('Add one session', 'iarf-network')}
                                    </label>
                                    <select
                                        id="course-calendar-session"
                                        value={activeId ?? ''}
                                        onChange={(event) =>
                                            setSelectedId(Number(event.target.value))
                                        }
                                        className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-gray-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
                                    >
                                        {sessions.map((session) => (
                                            <option
                                                key={session.sessionId}
                                                value={session.sessionId}
                                            >
                                                {formatSessionChoice(session)} - {session.title}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {selected && selectedEvent && (
                                <section
                                    aria-label={
                                        sessions.length > 1
                                            ? __('Selected session', 'iarf-network')
                                            : __('Upcoming session', 'iarf-network')
                                    }
                                    className="rounded-xl border border-gray-200 p-4"
                                >
                                    <p className="mt-0 text-sm font-bold text-gray-900">
                                        {selected.title}
                                    </p>
                                    <p className="mb-3 mt-1 text-sm text-gray-600">
                                        {formatSessionChoice(selected)}
                                        {selected.durationMinutes > 0
                                            ? sprintf(
                                                  /* translators: %d: the length of the session in minutes. */
                                                  _n(
                                                      ' · %d minute',
                                                      ' · %d minutes',
                                                      selected.durationMinutes,
                                                      'iarf-network',
                                                  ),
                                                  selected.durationMinutes,
                                              )
                                            : ''}
                                    </p>
                                    <div className="flex flex-col gap-2">
                                        <a
                                            href={googleCalendarUrlForSession(selectedEvent)}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className={externalLinkClassName}
                                        >
                                            <Icon name="calendar-plus" /> Google Calendar
                                        </a>
                                        {outlook && (
                                            <div className="flex flex-col gap-2 sm:flex-row">
                                                <a
                                                    href={outlook.personal}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className={`${externalLinkClassName} flex-1`}
                                                >
                                                    {__('Outlook (personal)', 'iarf-network')}
                                                </a>
                                                <a
                                                    href={outlook.work}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className={`${externalLinkClassName} flex-1`}
                                                >
                                                    {__('Outlook (work)', 'iarf-network')}
                                                </a>
                                            </div>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => downloadEvents('single')}
                                            className={externalLinkClassName}
                                        >
                                            <Icon name="download" />{' '}
                                            {__('Apple / other (.ics)', 'iarf-network')}
                                        </button>
                                    </div>
                                </section>
                            )}

                            <p className="rounded-xl bg-gray-50 px-4 py-3 text-xs leading-5 text-gray-600">
                                {__('Saved events do not update automatically.', 'iarf-network')}
                                <span className="mt-1 block">
                                    {__('Prefer automatic updates?', 'iarf-network')}{' '}
                                    {signedIn
                                        ? interpolate(
                                              __(
                                                  '<link>Set up calendar sync once</link> for all your enrolled courses and meetings.',
                                                  'iarf-network',
                                              ),
                                              {
                                                  link: (
                                                      <a
                                                          href={calendarSyncHref}
                                                          className="font-bold text-primary underline underline-offset-2"
                                                      />
                                                  ),
                                              },
                                          )
                                        : interpolate(
                                              __(
                                                  '<link>Sign in to set up calendar sync once</link> for all your enrolled courses and meetings.',
                                                  'iarf-network',
                                              ),
                                              {
                                                  link: (
                                                      <a
                                                          href={calendarSyncHref}
                                                          className="font-bold text-primary underline underline-offset-2"
                                                      />
                                                  ),
                                              },
                                          )}
                                </span>
                            </p>
                            {course.capabilities?.can_view_content === false && (
                                <p className="rounded-xl bg-gray-50 px-4 py-3 text-xs leading-5 text-gray-600">
                                    {__(
                                        'You can save these dates now. Joining details are not part of this export - sign in and enrol as required to see them. The course link is included, but saved copies do not gain joining details later on their own.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                        </>
                    )}
                </div>

                <footer className="flex items-center justify-end gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="course-dialog-button rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold"
                    >
                        {__('Done', 'iarf-network')}
                    </button>
                </footer>
            </dialog>
        </ScopedPortal>
    );
}
