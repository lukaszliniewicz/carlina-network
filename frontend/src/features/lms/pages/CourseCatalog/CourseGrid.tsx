import type { ReactNode } from 'react';
import { courseCatalogueGroup, sessionTimestamp } from './catalogueLayout';
import Icon from '@/shared/components/Icon';
import type { LmsSettings } from '@/api/lms';
import type { ContentLanguage, Course, CourseLanguageAvailability } from '@/types';
import { courseManagementPath, coursePath, courseSessionPath } from '../../utils/permalinks';
import { publicRoleLabel } from '../../utils/contributorLabels';
import CourseCardCalendarAction from '../../components/CourseCardCalendarAction';
import CourseLeaveButton from '../../components/CourseLeaveButton';
import CourseRouteLink from '../../components/CourseRouteLink';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import { coverObjectPosition } from '@/shared/media/coverPosition';
import { resolveCatalogueCardImage } from '../../utils/catalogueImage';
import { resolveAvailableCourseLanguage } from '../CourseView/contentLanguagePreference';
import { courseTextLanguage } from '../../utils/courseTextLanguage';
import { interfaceLocale } from '@/shared/i18n';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale, languageName } from '@/shared/i18n/locale';
import { htmlToPlainText } from '@/shared/utils/plainText';
import { courseTypeLabel } from '../../utils/courseTypeLabel';
import { catalogueJoinMeeting, type CatalogueCourse } from '../../utils/liveMeetings';
import { useNow } from '../../utils/useNow';
import CourseLanguagesSummary from './CourseLanguagesSummary';
import './catalogueJoin.css';
import './catalogueList.css';

type CourseGridProps = {
    items: Course[];
    scope: string;
    contentLanguage: string;
    contentLanguages: ContentLanguage[];
    lmsSettings?: LmsSettings | null;
    isApprovedMember: boolean;
    discoveryCard?: ReactNode;
    discoveryPanel?: ReactNode;
    /**
     * The catalogue read (scope=all), whose time slots stay listed until they end: the
     * timing source for cards from reads that list only future starts.
     */
    timingCourses?: Array<CatalogueCourse & Pick<Course, 'id'>>;
    /** "list" for the past shelf: a short row per course instead of a card (P9). */
    layout?: 'cards' | 'list';
};

type LanguageCoverage = {
    code: string;
    level: 'text' | 'subtitled' | 'dubbed';
    updatePending: boolean;
};

const languageCode = (language?: ContentLanguage | string) =>
    typeof language === 'string' ? language : language?.language_code || language?.code || '';

const contentLanguageName = (code: string, contentLanguages: ContentLanguage[]) => {
    const entry = contentLanguages.find(
        (language) => languageCode(language).toLowerCase() === String(code || '').toLowerCase(),
    );
    if (entry) return entry.native_name || entry.english_name || entry.label || code;
    return languageName(code);
};

const formatCourseDate = (date: string) =>
    new Date(sessionTimestamp(date) ?? date).toLocaleDateString(displayLocale(), {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
/** A run's span in months ("Feb – May 2026"), short enough for a list row; one month shows its date. */
const formatMonthRange = (first: string, last?: string) => {
    const start = new Date(sessionTimestamp(first) ?? first);
    const end = last ? new Date(sessionTimestamp(last) ?? last) : start;
    const months = new Intl.DateTimeFormat(displayLocale(), { month: 'short', year: 'numeric' });
    if (months.format(start) === months.format(end)) return formatCourseDate(first);
    return typeof months.formatRange === 'function'
        ? months.formatRange(start, end)
        : `${months.format(start)} – ${months.format(end)}`;
};
// The list thumbnail is 5rem wide on phones and 7rem elsewhere (catalogueList.css).
const CATALOGUE_LIST_THUMB_SIZES = '(max-width: 479px) 5rem, 7rem';

const COURSE_GRID_LOADED_AT = Date.now();

const getCoverage = (course: Course, includeCoverage: boolean): LanguageCoverage[] =>
    (includeCoverage ? course.available_languages || [] : [])
        .filter((entry: CourseLanguageAvailability | string) =>
            typeof entry === 'string'
                ? entry.toLowerCase() === String(course.source_language || 'en').toLowerCase()
                : Boolean(entry.source || entry.has_translated_session),
        )
        .map((entry: CourseLanguageAvailability | string) => ({
            code: typeof entry === 'string' ? entry : entry.language || entry.language_code || '',
            level:
                typeof entry === 'string'
                    ? 'text'
                    : entry.available_delivery_level ||
                      (entry.audio
                          ? 'dubbed'
                          : entry.subtitles
                            ? 'subtitled'
                            : entry.delivery_level || 'text'),
            updatePending: typeof entry === 'string' ? false : Boolean(entry.carried_forward),
        }))
        .filter((entry) => Boolean(entry.code));

export default function CourseGrid({
    items,
    scope,
    contentLanguage,
    contentLanguages,
    lmsSettings,
    isApprovedMember,
    discoveryCard,
    discoveryPanel,
    timingCourses = [],
    layout = 'cards',
}: CourseGridProps) {
    'use memo';
    const now = useNow();
    const timingById = new Map(timingCourses.map((entry) => [Number(entry.id), entry]));
    const cards: ReactNode[] = items.map((course) => {
        const localizedPublicReadsEnabled = Boolean(
            course?.feature_flags?.localized_public_reads ??
            lmsSettings?.localized_public_reads_enabled,
        );
        const coverage = getCoverage(
            course,
            scope === 'translations' || localizedPublicReadsEnabled,
        );
        const resolvedCourseLanguage = resolveAvailableCourseLanguage({
            requestedLanguage: course.resolved_language || contentLanguage,
            sourceLanguage: course.source_language,
            availableLanguages: coverage.map((entry) => entry.code),
        });
        // Under a language prefix the path carries the language, never ?lang.
        const courseLanguageSearch =
            localizedPublicReadsEnabled && resolvedCourseLanguage && !ROUTE_PREFIX
                ? `?lang=${encodeURIComponent(resolvedCourseLanguage)}`
                : '';
        // A self-paced course continues at the learner's next lesson (P10).
        const mineTab = course.type === 'self-paced' ? 'continue' : 'content';
        const localizedCoursePath =
            scope === 'translations'
                ? courseManagementPath(course, 'translations')
                : `${coursePath(course, scope === 'mine' ? mineTab : 'about')}${courseLanguageSearch}`;
        const plainDescription = htmlToPlainText(course.description || '');
        // From thirty minutes before a session until it ends, Join goes to the course's join
        // address, which checks access again. Only for someone who may view the content.
        const listed: CatalogueCourse = course;
        const joinMeeting =
            scope !== 'translations' && course.capabilities?.can_view_content
                ? catalogueJoinMeeting(
                      {
                          ...listed,
                          upcoming_occurrences:
                              listed.upcoming_occurrences ??
                              timingById.get(Number(course.id))?.upcoming_occurrences,
                      },
                      now,
                  )
                : null;
        const textLanguage = courseTextLanguage(course, interfaceLocale);
        const isPastCourse = courseCatalogueGroup(course) === 'past';
        const sessionDate = (canonical?: string, legacy?: string) =>
            sessionTimestamp(canonical) !== null
                ? canonical
                : sessionTimestamp(legacy) !== null
                  ? legacy
                  : undefined;
        const firstSessionDate = sessionDate(course.first_session_time, course.first_session_date);
        const lastSessionDate = sessionDate(course.last_session_time, course.last_session_date);
        const nextSessionDate = sessionDate(course.next_session_time, course.next_session_date);
        if (layout === 'list') {
            const card = resolveCatalogueCardImage(course);
            const listDate =
                course.type === 'webinar' && firstSessionDate
                    ? sprintf(
                          /* translators: %s: the date of the session. */
                          __('Held on %s', 'iarf-network'),
                          formatCourseDate(firstSessionDate),
                      )
                    : firstSessionDate
                      ? formatMonthRange(firstSessionDate, lastSessionDate)
                      : '';
            const people = (course.contributors || [])
                .slice(0, 2)
                .map((person) => person.name)
                .join(', ');
            return (
                <li key={course.id} className="min-w-0">
                    <CourseRouteLink
                        course={course}
                        to={localizedCoursePath}
                        className="catalogue-list-row group"
                    >
                        <span className="catalogue-list-thumb" aria-hidden="true">
                            {card.url ? (
                                <img
                                    src={card.url}
                                    srcSet={card.srcset || undefined}
                                    sizes={CATALOGUE_LIST_THUMB_SIZES}
                                    style={{ objectPosition: coverObjectPosition(card.position) }}
                                    alt=""
                                    loading="lazy"
                                    decoding="async"
                                />
                            ) : (
                                <Icon name="graduation-cap" />
                            )}
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="catalogue-list-kind">
                                {courseTypeLabel(course.type)}
                                {listDate ? ` · ${listDate}` : ''}
                            </span>
                            <h3 className="catalogue-list-title" lang={textLanguage}>
                                {course.title}
                            </h3>
                            {people && <span className="catalogue-list-people">{people}</span>}
                        </span>
                        <Icon name="chevron-right" className="catalogue-list-chevron" />
                    </CourseRouteLink>
                </li>
            );
        }

        let dateMeta = null;

        if (course.type === 'webinar') {
            if (isPastCourse && firstSessionDate) {
                dateMeta = (
                    <div className="text-xs text-gray-500 mb-3 flex items-center gap-1.5">
                        <Icon name="calendar-check" />{' '}
                        {sprintf(
                            /* translators: %s: the date of the session. */
                            __('Held on %s', 'iarf-network'),
                            formatCourseDate(firstSessionDate),
                        )}
                    </div>
                );
            } else if (!isPastCourse && firstSessionDate) {
                dateMeta = (
                    <div className="text-xs text-primary font-bold mb-3 flex items-center gap-1.5">
                        <Icon name="calendar" />{' '}
                        {sprintf(
                            /* translators: %s: the date of the session. */
                            __('Date: %s', 'iarf-network'),
                            formatCourseDate(firstSessionDate),
                        )}
                    </div>
                );
            }
        } else if (
            course.type === 'live' ||
            course.type === 'cohort' ||
            course.type === 'event' ||
            course.type === 'series'
        ) {
            if (isPastCourse && firstSessionDate) {
                const end =
                    lastSessionDate &&
                    formatCourseDate(lastSessionDate) !== formatCourseDate(firstSessionDate)
                        ? ` - ${formatCourseDate(lastSessionDate)}`
                        : '';
                dateMeta = (
                    <div className="text-xs text-gray-500 mb-3 flex items-center gap-1.5">
                        <Icon name="history" />{' '}
                        {sprintf(
                            /* translators: %s: the date the run started. */
                            __('Run: %s', 'iarf-network'),
                            formatCourseDate(firstSessionDate),
                        )}
                        {end}
                    </div>
                );
            } else if (!isPastCourse) {
                const firstSessionIsFuture = Boolean(
                    firstSessionDate &&
                    (sessionTimestamp(firstSessionDate) ?? 0) > COURSE_GRID_LOADED_AT,
                );
                // The upcoming session's date opens that session's page. The read gives its
                // id (a time slot's, when the session has slots), which the course page
                // resolves like a slug.
                const nextSessionPath =
                    scope !== 'translations' && course.next_session_id
                        ? `${courseSessionPath(course, course.next_session_id)}${courseLanguageSearch}`
                        : '';
                const sessionDateLink = (label: string) =>
                    nextSessionPath ? (
                        <CourseRouteLink
                            course={course}
                            to={nextSessionPath}
                            className="catalogue-next-session-link"
                        >
                            {label}
                        </CourseRouteLink>
                    ) : (
                        label
                    );
                const started = firstSessionDate ? (
                    <div className="text-xs text-gray-500 mb-0.5">
                        <span className="font-bold">
                            {firstSessionIsFuture
                                ? __('Starts:', 'iarf-network')
                                : __('Started:', 'iarf-network')}
                        </span>{' '}
                        {firstSessionIsFuture
                            ? sessionDateLink(formatCourseDate(firstSessionDate))
                            : formatCourseDate(firstSessionDate)}
                    </div>
                ) : null;
                const next =
                    nextSessionDate && !firstSessionIsFuture ? (
                        <div className="text-xs text-primary font-bold">
                            <Icon name="angles-right" className="mr-1" />{' '}
                            {sessionDateLink(
                                sprintf(
                                    /* translators: %s: the date of the next session. */
                                    __('Next: %s', 'iarf-network'),
                                    formatCourseDate(nextSessionDate),
                                ),
                            )}
                        </div>
                    ) : null;
                if (started || next) {
                    dateMeta = (
                        <div className="mb-3 p-2 bg-gray-50 rounded border border-gray-100">
                            {started}
                            {next}
                        </div>
                    );
                }
            }
        }

        return (
            <div
                key={course.id}
                className="bg-white border border-border rounded-xl shadow-sm hover:shadow-md transition-all flex flex-col group h-full"
            >
                <CourseRouteLink
                    course={course}
                    to={localizedCoursePath}
                    className="aspect-video bg-gray-100 relative overflow-hidden block rounded-t-xl"
                >
                    {(() => {
                        const card = resolveCatalogueCardImage(course);
                        return card.url ? (
                            <img
                                src={card.url}
                                style={{ objectPosition: coverObjectPosition(card.position) }}
                                srcSet={card.srcset || undefined}
                                sizes="(max-width: 768px) 100vw, (max-width: 1280px) 50vw, 33vw"
                                width={card.width || undefined}
                                height={card.height || undefined}
                                alt={card.alt}
                                loading="lazy"
                                decoding="async"
                                onError={(event) => {
                                    const image = event.currentTarget;
                                    if (
                                        card.originalUrl &&
                                        image.dataset.originalFallback !== 'true' &&
                                        image.src !== card.originalUrl
                                    ) {
                                        image.dataset.originalFallback = 'true';
                                        image.srcset = '';
                                        image.src = card.originalUrl;
                                    }
                                }}
                                className="w-full h-full object-cover transition-transform duration-500 group-hover:scale-105"
                            />
                        ) : (
                            <div className="w-full h-full flex items-center justify-center text-gray-500">
                                <Icon name="graduation-cap" className="text-4xl" />
                            </div>
                        );
                    })()}
                    <div className="absolute top-2 right-2 left-2 flex flex-wrap justify-end gap-2">
                        {isPastCourse && course.type !== 'self-paced' && (
                            <span className="bg-green-600/90 text-white px-2 py-1 text-xs font-bold rounded uppercase tracking-wider shadow-sm backdrop-blur-sm whitespace-nowrap">
                                {__('Concluded', 'iarf-network')}
                            </span>
                        )}
                        <span className="bg-white/90 px-2 py-1 text-xs font-bold rounded uppercase tracking-wider text-gray-700 shadow-sm backdrop-blur-sm whitespace-nowrap">
                            {courseTypeLabel(course.type)}
                        </span>
                        {/* A visitor learns above the list what an account opens. */}
                        {scope !== 'translations' &&
                            (isApprovedMember || course.access_mode === 'public') && (
                                <span
                                    className={`px-2 py-1 text-xs font-bold rounded uppercase tracking-wider shadow-sm backdrop-blur-sm whitespace-nowrap ${course.access_mode === 'public' ? 'bg-blue-600/90 text-white' : 'bg-white/90 text-gray-700'}`}
                                >
                                    {course.access_mode === 'public'
                                        ? __('Public', 'iarf-network')
                                        : course.access_mode === 'members'
                                          ? __('Members', 'iarf-network')
                                          : __('Enrolment', 'iarf-network')}
                                </span>
                            )}
                    </div>
                </CourseRouteLink>
                <div className="p-5 flex-1 flex flex-col">
                    <CourseRouteLink course={course} to={localizedCoursePath}>
                        <h3
                            className="font-bold text-lg text-gray-900 mb-2 line-clamp-2 leading-tight hover:text-primary transition-colors"
                            lang={textLanguage}
                        >
                            {course.title}
                        </h3>
                    </CourseRouteLink>
                    <CourseLanguagesSummary
                        entries={coverage.map((entry) => ({
                            ...entry,
                            name: contentLanguageName(entry.code, contentLanguages),
                        }))}
                        currentLanguage={contentLanguage}
                    />

                    {!!course.contributors?.length && (
                        <div className="flex items-center gap-2 mb-3">
                            {course.contributors[0].photo_url ? (
                                <img
                                    src={course.contributors[0].photo_url}
                                    loading="lazy"
                                    decoding="async"
                                    width={24}
                                    height={24}
                                    className="w-6 h-6 rounded-full object-cover"
                                    alt=""
                                />
                            ) : (
                                <div className="w-6 h-6 rounded-full bg-gray-200 flex items-center justify-center text-xs text-gray-500">
                                    <Icon name="user" />
                                </div>
                            )}
                            <span className="text-xs text-gray-500 font-medium">
                                {publicRoleLabel(course.contributors[0].role)}:{' '}
                                {course.contributors
                                    .slice(0, 2)
                                    .map((person) => person.name)
                                    .join(', ')}
                                {course.contributors.length > 2
                                    ? ` +${course.contributors.length - 2}`
                                    : ''}
                            </span>
                        </div>
                    )}

                    {dateMeta}

                    <div className="mb-4 flex-1">
                        <div className="text-sm text-gray-600 line-clamp-3" lang={textLanguage}>
                            {plainDescription}
                        </div>
                    </div>

                    <div className="mt-auto flex gap-2 pt-4">
                        {joinMeeting && (
                            <CourseRouteLink
                                course={course}
                                to={coursePath(course, 'join')}
                                className="catalogue-join-button"
                            >
                                <Icon name="video" />
                                {__('Join', 'iarf-network')}
                                <span className="sr-only">{course.title}</span>
                            </CourseRouteLink>
                        )}
                        <CourseRouteLink
                            course={course}
                            to={localizedCoursePath}
                            className="flex min-h-11 flex-1 items-center justify-center px-3 text-center bg-gray-50 hover:bg-gray-100 text-gray-700 font-bold rounded border border-gray-200 transition-colors"
                        >
                            {scope === 'translations'
                                ? __('Open translation workspace', 'iarf-network')
                                : scope === 'mine'
                                  ? __('Continue', 'iarf-network')
                                  : course.type === 'webinar'
                                    ? __('View Webinar', 'iarf-network')
                                    : course.type === 'series'
                                      ? __('View Series', 'iarf-network')
                                      : course.type === 'event'
                                        ? __('View Event', 'iarf-network')
                                        : __('View Course', 'iarf-network')}
                        </CourseRouteLink>
                        {scope === 'mine' && (
                            <CourseLeaveButton
                                course={course}
                                compact
                                search={courseLanguageSearch}
                            />
                        )}
                        <CourseCardCalendarAction course={course} language={contentLanguage} />
                    </div>
                </div>
            </div>
        );
    });
    if (discoveryCard) {
        cards.push(
            <div key="partner-gateway" className="min-w-0">
                {discoveryCard}
            </div>,
        );
        if (discoveryPanel) {
            cards.push(
                <div key="partner-panel" className="col-span-full min-w-0">
                    {discoveryPanel}
                </div>,
            );
        }
    }
    if (layout === 'list') return <ul className="catalogue-list">{cards}</ul>;
    return <div className="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3">{cards}</div>;
}
