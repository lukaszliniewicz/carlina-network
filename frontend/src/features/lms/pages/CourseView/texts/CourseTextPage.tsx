import {
    useCallback,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
    type MouseEvent,
    type ReactNode,
    type RefObject,
} from 'react';
import { Link, useLocation, useNavigate } from 'react-router';
import type { Course, CourseSyllabusItem, CourseTextOutlineEntry } from '@/types';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { withRoutePrefix } from '@/shared/navigation/routePrefix';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorStatus } from '@/shared/utils/errors';
import { syllabusUnitSchedule, unitMeetsLive } from '../../../utils/liveMeetings';
import { normalizeSessionDuration, sessionStartMs } from '../../../utils/courseCalendarExport';
import { useNow } from '../../../utils/useNow';
import { courseManagementPath, courseSessionPath, courseTextPath } from '../../../utils/permalinks';
import CourseTextBody from './CourseTextBody';
import { textPlaceKey, useTextPlace } from '../learnerPlace';
import {
    findTextEntry,
    headingIdFromHash,
    isTeaser,
    navigableOutline,
    recordingOwner,
    textNeighbours,
    type TextNeighbour,
    readingTimeLabel,
} from './courseTexts';
import {
    readingAddress,
    rememberReadingPlace,
    seekLinks,
    useRestoreReadingPlace,
} from './readingPlace';
import { TextBodySkeleton, TextFallbackLine, TextLoadError } from './textParts';
import { useCourseText, useTextResolvers } from './useCourseText';
import './courseTexts.css';

const WIDE_LAYOUT = '(min-width: 72rem)';

const prefersReducedMotion = () =>
    window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;

function useMediaQuery(query: string): boolean {
    const [matches, setMatches] = useState(() => window.matchMedia?.(query).matches ?? false);
    useEffect(() => {
        const list = window.matchMedia?.(query);
        if (!list) return;
        const change = () => setMatches(list.matches);
        list.addEventListener('change', change);
        return () => list.removeEventListener('change', change);
    }, [query]);
    return matches;
}

/**
 * The heading the reader is in: the last one above the top third of the window. The observer
 * only says when to look again, so it is right in both directions.
 */
function useCurrentHeading(
    body: RefObject<HTMLElement | null>,
    outline: CourseTextOutlineEntry[],
    ready: boolean,
): string {
    const [current, setCurrent] = useState('');
    useEffect(() => {
        const node = body.current;
        if (!ready || !node || outline.length === 0) return;
        const headings = outline
            .map((entry) => node.querySelector<HTMLElement>(`#${CSS.escape(entry.id)}`))
            .filter((heading): heading is HTMLElement => heading !== null);
        let frame = 0;
        const measure = () => {
            frame = 0;
            const line = window.innerHeight * 0.3;
            // At the end of the page the last sections cannot reach the line: one in view counts.
            const atEnd =
                window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
            let found = '';
            for (const heading of headings) {
                const top = heading.getBoundingClientRect().top;
                if (top <= line || (atEnd && top < window.innerHeight)) found = heading.id;
                else break;
            }
            setCurrent(found);
        };
        const schedule = () => {
            if (!frame) frame = requestAnimationFrame(measure);
        };
        window.addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', schedule);
        measure();
        return () => {
            window.removeEventListener('scroll', schedule);
            window.removeEventListener('resize', schedule);
            cancelAnimationFrame(frame);
        };
    }, [body, outline, ready]);
    return current;
}

function TextContents({
    outline,
    current,
    body,
    collapsible,
}: {
    outline: CourseTextOutlineEntry[];
    current: string;
    body: RefObject<HTMLElement | null>;
    collapsible: boolean;
}) {
    const [open, setOpen] = useState(false);
    const listId = useId();
    const jump = (event: MouseEvent<HTMLAnchorElement>, id: string) => {
        const heading = body.current?.querySelector<HTMLElement>(`#${CSS.escape(id)}`);
        if (!heading) return;
        event.preventDefault();
        heading.scrollIntoView({
            block: 'start',
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
        });
        heading.setAttribute('tabindex', '-1');
        heading.focus({ preventScroll: true });
        window.history.replaceState(window.history.state, '', `#${id}`);
        if (collapsible) setOpen(false);
    };
    const list = (
        <ol id={listId} className="course-text-contents-list">
            {outline.map((entry) => (
                <li key={entry.id} className={`course-text-contents-level-${entry.level}`}>
                    <a
                        href={`#${entry.id}`}
                        aria-current={current === entry.id ? 'location' : undefined}
                        onClick={(event) => jump(event, entry.id)}
                    >
                        {entry.text}
                    </a>
                </li>
            ))}
        </ol>
    );
    return (
        <nav
            aria-label={__('On this page', 'iarf-network')}
            className={`course-text-contents${collapsible ? ' is-collapsible' : ''}`}
        >
            {collapsible ? (
                <>
                    <button
                        type="button"
                        className="course-text-contents-toggle"
                        aria-expanded={open}
                        aria-controls={listId}
                        onClick={() => setOpen((value) => !value)}
                    >
                        <span>{__('On this page', 'iarf-network')}</span>
                        <Icon name="chevron-down" />
                    </button>
                    {open && list}
                </>
            ) : (
                <>
                    <p className="course-text-contents-title">
                        {__('On this page', 'iarf-network')}
                    </p>
                    {list}
                </>
            )}
        </nav>
    );
}

/**
 * A text's own page, `/courses/{course}/content/{unit}/text/{id}` (lessons plan 6.3): a slim bar,
 * the reading column, "On this page", and previous and next through the unit's texts.
 */
export default function CourseTextPage({
    course,
    unit,
    textId,
    language,
    previewDraft,
    canViewContent,
    contentLanguagePath,
    nextSessionLine,
    draftNotice,
    accessNotice,
}: {
    course: Course;
    /** The unit the text belongs to. */
    unit: CourseSyllabusItem;
    textId: string;
    /** The course's language choice. */
    language: string;
    previewDraft: boolean;
    /** Whether the reader may view the course's content (keys the text's read). */
    canViewContent: boolean;
    contentLanguagePath: (path: string) => string;
    /** The course's next-session line with Join. */
    nextSessionLine: ReactNode;
    draftNotice: ReactNode;
    /** The enrol or sign-in control the course page offers, coming back to `targetPath`. */
    accessNotice: (targetPath: string) => ReactNode;
}) {
    const now = useNow();
    const navigate = useNavigate();
    const location = useLocation();
    const titleId = useId();
    const bodyRef = useRef<HTMLDivElement>(null);
    const wide = useMediaQuery(WIDE_LAYOUT);
    const entry = findTextEntry(course, textId);
    const query = useCourseText({
        courseId: course.id,
        textId,
        language,
        previewDraft,
        canViewContent,
    });
    const { refetch } = query;
    const refetchText = useCallback(() => void refetch(), [refetch]);
    const text = query.data;
    const readable = Boolean(text && !isTeaser(text));
    // Where the learner stopped reading, on this device (P10). Continue says in which language
    // it found the place, for a text now read in another one (P11).
    const resumeState = location.state as {
        resumePlace?: boolean;
        placeLanguage?: string;
    } | null;
    const placeLanguage = resumeState?.placeLanguage;
    const place = useTextPlace(
        text ? textPlaceKey(course.id, textId, text.language) : null,
        bodyRef,
        readable,
        Boolean(resumeState?.resumePlace),
        text && placeLanguage && placeLanguage !== text.language
            ? textPlaceKey(course.id, textId, placeLanguage)
            : null,
    );
    const missing = getApiErrorStatus(query.error) === 404 || (!entry && query.isError);
    const sessionHref = useCallback(
        (item: CourseSyllabusItem) => contentLanguagePath(courseSessionPath(course, item)),
        [contentLanguagePath, course],
    );
    const resolvers = useTextResolvers({ course, unit, inPlace: false, sessionHref });
    const outline = useMemo(
        () => (readable && text ? navigableOutline(text.outline) : []),
        [readable, text],
    );
    const current = useCurrentHeading(bodyRef, outline, readable);
    useRestoreReadingPlace(bodyRef, readable);

    // Previous and next move the focus to the title of what they open.
    const focusTitle = Boolean((location.state as { focusTitle?: boolean } | null)?.focusTitle);
    useEffect(() => {
        if (focusTitle) document.getElementById(titleId)?.focus({ preventScroll: true });
    }, [focusTitle, textId, titleId]);

    // An address with a heading opens at that heading once the text is in.
    useEffect(() => {
        const id = headingIdFromHash(location.hash);
        if (!readable || !id) return;
        const frame = window.requestAnimationFrame(() =>
            document.getElementById(id)?.scrollIntoView({ block: 'start' }),
        );
        return () => window.cancelAnimationFrame(frame);
    }, [location.hash, readable]);

    const onSeekOpen = useCallback(
        (href: string, link: HTMLAnchorElement) => {
            rememberReadingPlace(
                readingAddress(location),
                seekLinks(bodyRef.current).indexOf(link),
            );
            navigate(href, { state: { textReturn: true } });
        },
        [location, navigate],
    );

    const unitIndex = (course.syllabus ?? []).findIndex((item) => item.id === unit.id);
    const unitLabel = unitMeetsLive(syllabusUnitSchedule(unit), course)
        ? sprintf(
              /* translators: %d: the number of the session in the course. */
              __('Session %d', 'iarf-network'),
              unitIndex + 1,
          )
        : sprintf(
              /* translators: %d: the number of the lesson in the course. */
              __('Lesson %d', 'iarf-network'),
              unitIndex + 1,
          );
    const title = text?.title || entry?.title || '';
    // The text editor (P4) is for the course's managers, where course structure is on.
    const canEdit = Boolean(
        course.feature_flags?.course_structure && course.capabilities?.can_manage_course === true,
    );
    const minutes = text?.reading_minutes ?? entry?.reading_minutes ?? 0;
    const { previous, next } = textNeighbours(course, unit, textId);
    const unitRecording = recordingOwner(course, unit, null, now);
    const neighbourHref = (neighbour: TextNeighbour) =>
        neighbour.kind === 'text'
            ? contentLanguagePath(courseTextPath(course, unit, neighbour.entry.id))
            : sessionHref(neighbour.unit);
    // A session still to be held at several times opens on its time slots, as its page does.
    const slotsAhead = (unit.occurrences ?? []).some((slot) => {
        const startMs = sessionStartMs(slot);
        return startMs === null || startMs + normalizeSessionDuration(slot) * 60_000 > now;
    });
    // Before a unit's first text is its own page, whose title the bar already shows: name the
    // zone it opens on instead (lessons plan 6.3): its time slots while some are ahead, then
    // the recording once there is one.
    const ownUnitLabel = slotsAhead
        ? __('Time slots', 'iarf-network')
        : unitRecording
          ? __('Recording', 'iarf-network')
          : unit.description
            ? __('Description', 'iarf-network')
            : unit.title;
    const neighbourTitle = (neighbour: TextNeighbour) =>
        neighbour.kind === 'text'
            ? neighbour.entry.title
            : String(neighbour.unit.id) === String(unit.id)
              ? ownUnitLabel
              : neighbour.unit.title;
    const contents =
        outline.length > 1 ? (
            <TextContents outline={outline} current={current} body={bodyRef} collapsible={!wide} />
        ) : null;

    return (
        <div className="course-reader">
            {/* One quiet row (lessons plan 6.3): back to the unit, and the next meeting. */}
            <div className="course-reader-bar">
                <Link to={sessionHref(unit)} className="course-reader-back">
                    <Icon name="arrow-left" />
                    <span className="course-reader-back-text">
                        <span className="course-reader-back-unit">{unitLabel}</span>{' '}
                        <span className="course-reader-back-separator" aria-hidden="true">
                            ·
                        </span>{' '}
                        <span className="course-reader-back-title">{unit.title}</span>
                    </span>
                </Link>
                <div className="course-reader-next">{nextSessionLine}</div>
            </div>
            <div className={`course-reader-layout${contents && wide ? ' has-contents' : ''}`}>
                <article className="course-reader-article" lang={text?.language}>
                    {draftNotice}
                    {missing ? (
                        <div className="course-reader-missing">
                            <Heading
                                as="h1"
                                size="page"
                                id={titleId}
                                tabIndex={-1}
                                className="course-reader-title"
                            >
                                {__('Nothing was found at this address.', 'iarf-network')}
                            </Heading>
                            <Link to={sessionHref(unit)} className="course-text-button">
                                {sprintf(
                                    /* translators: %s: the title of a session or lesson. */
                                    __('Back to %s', 'iarf-network'),
                                    unit.title,
                                )}
                            </Link>
                        </div>
                    ) : (
                        <>
                            {/* The reading time under the title, as where a text is read in place. */}
                            <header className="course-reader-header">
                                <Heading
                                    as="h1"
                                    size="page"
                                    id={titleId}
                                    tabIndex={-1}
                                    className="course-reader-title"
                                >
                                    {title}
                                </Heading>
                                {(minutes > 0 || canEdit) && (
                                    <p className="course-text-meta">
                                        {readingTimeLabel(minutes)}
                                        {canEdit && (
                                            <Link
                                                to={`${courseManagementPath(course, 'texts')}${encodeURIComponent(textId)}/`}
                                                state={{
                                                    returnTo: location.pathname + location.search,
                                                }}
                                                className={`inline-flex items-center gap-1.5 font-semibold text-primary no-underline hover:underline${minutes > 0 ? ' ml-4' : ''}`}
                                            >
                                                <Icon name="pen" />
                                                {_x(
                                                    'Edit',
                                                    'opens the course text being read in its editor',
                                                    'iarf-network',
                                                )}
                                            </Link>
                                        )}
                                    </p>
                                )}
                            </header>
                            {!wide && contents}
                            {query.isPending ? (
                                <TextBodySkeleton />
                            ) : !text ? (
                                <TextLoadError title={title} onRetry={() => void query.refetch()} />
                            ) : !readable ? (
                                accessNotice(location.pathname + location.search)
                            ) : (
                                <>
                                    {query.isError && (
                                        <TextLoadError
                                            title={title}
                                            onRetry={() => void query.refetch()}
                                        />
                                    )}
                                    {text.fallback && (
                                        <TextFallbackLine
                                            requested={language}
                                            shown={text.language}
                                        />
                                    )}
                                    {place.offer && (
                                        <button
                                            type="button"
                                            className="course-text-resume"
                                            onClick={place.resume}
                                        >
                                            <Icon name="bookmark" />
                                            {__('Continue where you stopped', 'iarf-network')}
                                        </button>
                                    )}
                                    <CourseTextBody
                                        body={text.body ?? ''}
                                        lang={text.language}
                                        permalink={withRoutePrefix(
                                            courseTextPath(course, unit, textId),
                                            course,
                                        )}
                                        resolvers={resolvers}
                                        onSeekOpen={onSeekOpen}
                                        bodyRef={bodyRef}
                                        onImagesExpired={refetchText}
                                    />
                                </>
                            )}
                        </>
                    )}
                    {(previous || next) && !missing && (
                        <nav
                            aria-label={__('Previous and next', 'iarf-network')}
                            className="course-reader-pager"
                        >
                            {previous && (
                                <Link
                                    to={neighbourHref(previous)}
                                    state={previous.kind === 'text' ? { focusTitle: true } : null}
                                    className="course-reader-pager-link is-previous"
                                >
                                    <span className="course-reader-pager-label">
                                        <Icon name="chevron-left" />
                                        {__('Previous', 'iarf-network')}
                                    </span>
                                    <span className="course-reader-pager-title">
                                        {neighbourTitle(previous)}
                                    </span>
                                </Link>
                            )}
                            {next && (
                                <Link
                                    to={neighbourHref(next)}
                                    state={next.kind === 'text' ? { focusTitle: true } : null}
                                    className="course-reader-pager-link is-next"
                                >
                                    <span className="course-reader-pager-label">
                                        {__('Next', 'iarf-network')}
                                        <Icon name="chevron-right" />
                                    </span>
                                    <span className="course-reader-pager-title">
                                        {neighbourTitle(next)}
                                    </span>
                                </Link>
                            )}
                        </nav>
                    )}
                </article>
                {wide && contents && <aside className="course-reader-aside">{contents}</aside>}
            </div>
        </div>
    );
}
