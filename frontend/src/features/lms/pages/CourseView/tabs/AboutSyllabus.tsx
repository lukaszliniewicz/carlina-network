import type { Dispatch, SetStateAction } from 'react';
import { Link } from 'react-router';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { formatMinutes } from '@/shared/i18n/locale';
import { formatTimezoneLabel } from '@/shared/utils/timezoneOptions';
import SessionCoverImage from '../../../components/SessionCoverImage';
import { courseSessionPath } from '../../../utils/permalinks';
import { opensUnit } from '../courseAccess';
import { useCourseContext } from '../courseContextState';
import { courseItemLabels } from '../courseItemLabels';
import { formatInTimezone, safeDate, type ProcessedCourseSession } from '../courseSessionTimes';
import { useContentLanguagePath } from '../useContentLanguagePath';

/** One session with its time or times; it opens the session where the reader may see it. */
function SyllabusRow({
    course,
    session: s,
    displayTz,
}: {
    course: Course;
    session: ProcessedCourseSession;
    displayTz: string;
}) {
    const contentLanguagePath = useContentLanguagePath();
    const { hasFullAccess } = useCourseContext();
    const opens = opensUnit(course, s, hasFullAccess);
    const { isUpcoming, isRepeated, originalIndex } = s;
    let dateStr = s.start_date
        ? formatInTimezone(s.start_date, displayTz, 'full')
        : ['live', 'webinar', 'event'].includes(course.type)
          ? __('Date TBA', 'iarf-network')
          : null;

    if (isRepeated) {
        dateStr = null;
    }

    return (
        <div
            className={`course-syllabus-row relative ${isUpcoming ? 'course-syllabus-upcoming ' : 'course-syllabus-past '}flex gap-4 p-3 rounded border items-start transition-all ${
                isUpcoming
                    ? 'bg-white border-primary/40 shadow-sm ring-1 ring-primary/10'
                    : 'bg-gray-50 border-gray-100 opacity-80'
            } ${opens ? 'cursor-pointer hover:shadow-md hover:border-primary/50' : ''}`}
        >
            <div
                className={`font-bold w-6 text-center mt-0.5 ${isUpcoming ? 'text-primary' : 'text-gray-500'}`}
            >
                {originalIndex + 1}
            </div>
            <SessionCoverImage course={course} session={s} />
            <div className="min-w-0 flex-1">
                <div className={`font-medium ${isUpcoming ? 'text-primary' : 'text-gray-800'}`}>
                    {opens ? (
                        <Link
                            to={contentLanguagePath(courseSessionPath(course, s))}
                            className="text-inherit no-underline after:absolute after:inset-0 after:content-[''] rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        >
                            {s.title}
                        </Link>
                    ) : (
                        s.title
                    )}
                    {isUpcoming && (
                        <span className="ml-2 text-[11px] uppercase bg-primary text-white px-1.5 py-0.5 rounded font-bold">
                            {__('Upcoming', 'iarf-network')}
                        </span>
                    )}
                </div>

                {isRepeated ? (
                    <div className="mt-1 space-y-1">
                        {(s.occurrences ?? []).map((o, k) => {
                            const d = o.start_date
                                ? formatInTimezone(o.start_date, displayTz, 'full')
                                : __('Date TBA', 'iarf-network');
                            const isOccUpcoming =
                                o.start_date && safeDate(o.start_date) > new Date();
                            const slotClass = `text-xs flex gap-2 p-1 rounded -ml-1 ${opens ? 'relative z-10 hover:bg-blue-50 text-inherit no-underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary' : ''} ${isOccUpcoming ? 'text-gray-700' : 'text-gray-500'}`;
                            const slotContent = (
                                <>
                                    <span className="font-bold text-gray-500 w-4">
                                        {String.fromCharCode(65 + k)}.
                                    </span>
                                    <span>
                                        {o.title}:{' '}
                                        <span className={isOccUpcoming ? 'font-bold' : ''}>
                                            {d}
                                        </span>
                                    </span>
                                </>
                            );
                            return opens ? (
                                <Link
                                    key={o.id || o.slug || `${o.title}:${o.start_date}`}
                                    to={contentLanguagePath(courseSessionPath(course, o))}
                                    className={slotClass}
                                >
                                    {slotContent}
                                </Link>
                            ) : (
                                <div
                                    key={o.id || o.slug || `${o.title}:${o.start_date}`}
                                    className={slotClass}
                                >
                                    {slotContent}
                                </div>
                            );
                        })}
                    </div>
                ) : (
                    dateStr && (
                        <div
                            className={`text-xs mt-0.5 ${isUpcoming ? 'text-gray-700 font-bold' : 'text-gray-500'}`}
                        >
                            {dateStr}
                        </div>
                    )
                )}
            </div>
            <div className="text-xs text-gray-500 mt-0.5 flex flex-col items-end gap-1">
                <div>{formatMinutes(Number(s.duration_minutes))}</div>
                {opens && <Icon name="chevron-right" className="text-gray-300" />}
            </div>
        </div>
    );
}

/** The sessions on About, split into upcoming and past where the course has both. */
export default function AboutSyllabus({
    course,
    processedSyllabus,
    displayTz,
    aboutSyllabusTab,
    setAboutSyllabusTab,
}: {
    course: Course;
    processedSyllabus: ProcessedCourseSession[];
    displayTz: string;
    aboutSyllabusTab: string;
    setAboutSyllabusTab: Dispatch<SetStateAction<string>>;
}) {
    const { labelSyllabus } = courseItemLabels(course);
    const upcomingSyllabus = processedSyllabus.filter((i) => i.isUpcoming);
    const pastSyllabus = processedSyllabus.filter((i) => !i.isUpcoming);
    const shouldSplitSyllabus = upcomingSyllabus.length > 0 && pastSyllabus.length > 0;

    const resolvedAboutSyllabusTab =
        aboutSyllabusTab === 'upcoming' && upcomingSyllabus.length === 0 && pastSyllabus.length > 0
            ? 'past'
            : aboutSyllabusTab;
    const renderItem = (session: ProcessedCourseSession) => (
        <SyllabusRow key={session.id} course={course} session={session} displayTz={displayTz} />
    );

    return (
        <section>
            <div className="flex flex-col lg:flex-row lg:justify-between lg:items-end gap-4 mb-6">
                <h3 className="text-2xl font-bold text-gray-900 font-heading">{labelSyllabus}</h3>
                {course.timezone && (
                    <div className="text-xs text-gray-500 flex items-center gap-1.5 bg-gray-50 px-2.5 py-1.5 rounded-md border border-gray-100 self-start lg:self-auto">
                        <Icon name="clock" />
                        {interpolate(
                            /* translators: <zone/> is the timezone the times are shown in. */
                            __('Times adjusted to <zone/>', 'iarf-network'),
                            {
                                zone: <strong>{formatTimezoneLabel(displayTz)}</strong>,
                            },
                        )}
                    </div>
                )}
            </div>
            <div className="space-y-3">
                {shouldSplitSyllabus ? (
                    <div className="space-y-5">
                        <div className="flex bg-gray-100/80 p-1 rounded-xl w-fit border border-gray-200/50">
                            <button
                                type="button"
                                onClick={() => setAboutSyllabusTab('upcoming')}
                                className={`flex items-center gap-2 px-5 py-2 text-sm font-bold rounded-lg cursor-pointer transition-all select-none ${resolvedAboutSyllabusTab === 'upcoming' ? 'bg-white shadow-sm text-blue-600 ring-1 ring-gray-200/50' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'}`}
                            >
                                <Icon name="calendar-check" /> {__('Upcoming', 'iarf-network')}{' '}
                                <span className="bg-gray-200/70 text-gray-600 px-1.5 py-0.5 rounded text-xs">
                                    {upcomingSyllabus.length}
                                </span>
                            </button>
                            <button
                                type="button"
                                onClick={() => setAboutSyllabusTab('past')}
                                className={`flex items-center gap-2 px-5 py-2 text-sm font-bold rounded-lg cursor-pointer transition-all select-none ${resolvedAboutSyllabusTab === 'past' ? 'bg-white shadow-sm text-gray-700 ring-1 ring-gray-200/50' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-200/50'}`}
                            >
                                <Icon name="history" /> {__('Past', 'iarf-network')}{' '}
                                <span className="bg-gray-200/70 text-gray-600 px-1.5 py-0.5 rounded text-xs">
                                    {pastSyllabus.length}
                                </span>
                            </button>
                        </div>

                        <div className="space-y-3 animate-fade-in">
                            {resolvedAboutSyllabusTab === 'upcoming'
                                ? upcomingSyllabus.map(renderItem)
                                : pastSyllabus.map(renderItem)}
                        </div>
                    </div>
                ) : (
                    processedSyllabus.map(renderItem)
                )}
            </div>
        </section>
    );
}
