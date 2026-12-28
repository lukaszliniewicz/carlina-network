import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import type { CourseSection, CourseSyllabusItem, CourseTextEntry } from '@/types';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { slotName } from '../../utils/liveMeetings';
import { courseSessionDone } from './courseSessionProgress';
import { readingTimeLabel } from './texts/courseTexts';
import { timeLabel } from './timeLabel';
import { unitLockShort, type UnitLock } from '../../utils/unitProgression';
import {
    sessionActivityCount,
    useSessionActivities,
    type SessionActivitySource,
} from '../../learning/sessionActivities';
import {
    UNIT_SECTION_ID,
    goToUnitSection,
    type UnitPageModel,
    type UnitSectionKey,
} from './unitPageModel';
import { GROUP_ROWS, type OutlineGroups } from './outlineFold';

export interface OutlineProps {
    /** The course's units in order. */
    units: CourseSyllabusItem[];
    /** The open unit or time slot. */
    currentId: string | number | null;
    /** The first unit still ahead, marked "Next". */
    nextId: string | number | null;
    progress: readonly (number | string)[];
    progressPercent: number;
    showProgress: boolean;
    expanded: Record<string, boolean>;
    onToggle: (id: string | number, expanded: boolean) => void;
    href: (row: CourseSyllabusItem, parent?: CourseSyllabusItem) => string;
    /** The server's lock on a unit for this learner (P10); none for staff. */
    lockOf?: (row: CourseSyllabusItem) => UnitLock | null;
    /** Reading minutes of each unit's texts. */
    readingMinutes?: ReadonlyMap<number, number>;
    formatDate: (date: string) => string | null;
    /** Called after a row is chosen, so a sheet can close. */
    onNavigate?: () => void;
    titleLang?: (row: CourseSyllabusItem) => string | undefined;
    /** How many units at the top fold behind "N earlier sessions" (earlierFoldCount). */
    foldEarlier?: number;
    /** Past and Upcoming headings instead of that fold (outlineGroups). */
    groups?: OutlineGroups | null;
    /** The course's sections, each with its units in course order (structure.sections). */
    sections?: readonly CourseSection[];
}

const sameId = (a: string | number | null | undefined, b: string | number | null | undefined) =>
    a !== null && a !== undefined && b !== null && b !== undefined && String(a) === String(b);

/**
 * The course's units as one list in course order (lessons plan 6.2): the number, or a tick
 * when done, the title, and the date with "Next" on the first one still ahead. The open
 * row is marked by weight and tone. A session held at several times lists them beneath it,
 * open while one of them or the session is shown. A dated course divides into Past and
 * Upcoming (outlineFold.ts): Past stays closed while something is still to come, unless one
 * of its sessions is shown. Where that is not possible, the sessions held at the start of a
 * long course fold behind one line. Sessions keep their numbers either way.
 */
export function CourseOutlineList({
    units,
    currentId,
    nextId,
    progress,
    progressPercent,
    showProgress,
    expanded,
    onToggle,
    href,
    lockOf,
    readingMinutes,
    formatDate,
    onNavigate,
    titleLang,
    foldEarlier = 0,
    groups = null,
    sections,
}: OutlineProps) {
    const marked = new Set(progress.map(Number));
    const listId = useId();
    // Unset, the earlier sessions show while one of them is open; a click then decides.
    const [earlierChosen, setEarlierChosen] = useState<boolean | null>(null);
    const [closedSections, setClosedSections] = useState<Record<number, boolean>>({});
    const [groupChosen, setGroupChosen] = useState<Record<string, boolean>>({});
    const [groupWhole, setGroupWhole] = useState<Record<string, boolean>>({});
    const openIndex = units.findIndex(
        (unit) =>
            sameId(unit.id, currentId) ||
            (unit.occurrences ?? []).some((slot) => sameId(slot.id, currentId)),
    );
    const earlierShown =
        foldEarlier > 0 && (earlierChosen ?? (openIndex >= 0 && openIndex < foldEarlier));
    const firstShown = foldEarlier > 0 && !earlierShown ? foldEarlier : 0;
    const renderUnit = (unit: CourseSyllabusItem, index: number) => {
        const slots = unit.occurrences ?? [];
        const open = sameId(unit.id, currentId) || slots.some((slot) => sameId(slot.id, currentId));
        const slotsShown = slots.length > 0 && (expanded[unit.id] ?? open);
        const done = courseSessionDone(unit, marked);
        const lock = done ? null : (lockOf?.(unit) ?? null);
        const locked = lock !== null;
        const date = unit.start_date ? formatDate(unit.start_date) : null;
        const minutes = readingMinutes?.get(Number(unit.id)) ?? 0;
        const lockText = lock ? unitLockShort(lock, (at) => formatDate(at) ?? at) : '';
        return (
            <li key={unit.id} className="course-outline-item">
                <div className="course-outline-line">
                    <Link
                        to={href(unit)}
                        onClick={onNavigate}
                        className={`course-outline-row${open ? ' is-open' : ''}`}
                        aria-current={sameId(unit.id, currentId) ? 'page' : undefined}
                    >
                        <span
                            className={`course-outline-mark${done ? ' is-done' : ''}${locked ? ' is-locked' : ''}`}
                        >
                            {done ? (
                                <>
                                    <Icon name="check" />
                                    <span className="screen-reader-text">
                                        {__('Completed', 'iarf-network')}
                                    </span>
                                </>
                            ) : locked ? (
                                <>
                                    <Icon name="lock" />
                                    <span className="screen-reader-text">
                                        {__('Locked', 'iarf-network')}
                                    </span>
                                </>
                            ) : (
                                index + 1
                            )}
                        </span>
                        <span className="course-outline-text">
                            <span className="course-outline-name" lang={titleLang?.(unit)}>
                                {unit.title}
                            </span>
                            {(date || lockText || minutes > 0 || sameId(unit.id, nextId)) && (
                                <span className="course-outline-meta">
                                    {date && <span>{date}</span>}
                                    {lockText && (
                                        <span className="course-outline-lock">{lockText}</span>
                                    )}
                                    {minutes > 0 && <span>{readingTimeLabel(minutes)}</span>}
                                    {sameId(unit.id, nextId) && (
                                        <span className="course-outline-next">
                                            {_x(
                                                'Next',
                                                'the next session ahead, a tag in the list of sessions',
                                                'iarf-network',
                                            )}
                                        </span>
                                    )}
                                </span>
                            )}
                        </span>
                    </Link>
                    {slots.length > 0 && (
                        <button
                            type="button"
                            className="course-outline-toggle"
                            aria-expanded={slotsShown}
                            aria-label={
                                slotsShown
                                    ? sprintf(
                                          /* translators: %s: the title of the session. */
                                          __('Hide time slots for %s', 'iarf-network'),
                                          unit.title,
                                      )
                                    : sprintf(
                                          /* translators: %s: the title of the session. */
                                          __('Show time slots for %s', 'iarf-network'),
                                          unit.title,
                                      )
                            }
                            onClick={() => onToggle(unit.id, slotsShown)}
                        >
                            <Icon
                                name="chevron-down"
                                className={slotsShown ? 'rotate-180' : undefined}
                            />
                        </button>
                    )}
                </div>
                {slotsShown && (
                    <ol role="list" className="course-outline-slots">
                        {slots.map((slot, slotIndex) => {
                            const slotDate = slot.start_date ? formatDate(slot.start_date) : null;
                            const current = sameId(slot.id, currentId);
                            const slotDone = marked.has(Number(slot.id));
                            return (
                                <li key={slot.id}>
                                    <Link
                                        to={href(slot, unit)}
                                        onClick={onNavigate}
                                        className={`course-outline-row is-slot${current ? ' is-open' : ''}`}
                                        aria-current={current ? 'page' : undefined}
                                    >
                                        <span
                                            className={`course-outline-mark${slotDone ? ' is-done' : ''}`}
                                            aria-hidden={slotDone ? undefined : 'true'}
                                        >
                                            {slotDone ? (
                                                <>
                                                    <Icon name="check" />
                                                    <span className="screen-reader-text">
                                                        {__('Completed', 'iarf-network')}
                                                    </span>
                                                </>
                                            ) : (
                                                String.fromCharCode(65 + slotIndex)
                                            )}
                                        </span>
                                        <span className="course-outline-text">
                                            <span
                                                className="course-outline-name"
                                                lang={titleLang?.(slot)}
                                            >
                                                {slotName({ unit, slot })}
                                            </span>
                                            {slotDate && (
                                                <span className="course-outline-meta">
                                                    {slotDate}
                                                </span>
                                            )}
                                        </span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ol>
                )}
            </li>
        );
    };

    // Sections own no order (plan, section 3 rule 1): a heading is drawn wherever the section
    // changes, over a run of units; a split section shows its heading for each of its runs.
    const sectionOf = new Map<string, CourseSection>();
    for (const section of sections ?? [])
        for (const id of section.unit_ids) sectionOf.set(String(id), section);
    const unitById = new Map(units.map((unit) => [String(unit.id), unit]));
    const rows: ReactNode[] = [];
    for (let index = firstShown; index < units.length;) {
        const section = sectionOf.get(String(units[index].id));
        if (!section) {
            rows.push(renderUnit(units[index], index));
            index += 1;
            continue;
        }
        const start = index;
        while (index < units.length && sectionOf.get(String(units[index].id)) === section)
            index += 1;
        const runId = `${listId}-section-${section.id}-${start}`;
        const closed = closedSections[section.id] ?? false;
        const members = section.unit_ids
            .map((id) => unitById.get(String(id)))
            .filter((unit): unit is CourseSyllabusItem => Boolean(unit));
        const done = members.filter((unit) => courseSessionDone(unit, marked)).length;
        const sectionMinutes = members.reduce(
            (sum, unit) => sum + (readingMinutes?.get(Number(unit.id)) ?? 0),
            0,
        );
        rows.push(
            <li key={runId} className="course-outline-section">
                <Heading as="h3" size="body" className="course-outline-heading">
                    <button
                        type="button"
                        className="course-outline-section-toggle"
                        aria-expanded={!closed}
                        aria-controls={runId}
                        onClick={() =>
                            setClosedSections((current) => ({ ...current, [section.id]: !closed }))
                        }
                    >
                        <span className="course-outline-mark" aria-hidden="true">
                            <Icon
                                name="chevron-down"
                                className={closed ? '-rotate-90' : undefined}
                            />
                        </span>
                        <span className="course-outline-section-title">{section.title}</span>
                        {sectionMinutes > 0 && (
                            <span className="course-outline-section-minutes">
                                {readingTimeLabel(sectionMinutes)}
                            </span>
                        )}
                        {showProgress && members.length > 0 && (
                            <span className="course-outline-section-count">
                                <span aria-hidden="true">
                                    {sprintf(
                                        /* translators: 1: units completed in a section of the course outline, 2: units in it. Shown as "2 of 4". */
                                        __('%1$d of %2$d', 'iarf-network'),
                                        done,
                                        members.length,
                                    )}
                                </span>
                                <span className="screen-reader-text">
                                    {sprintf(
                                        /* translators: 1: units completed in a section of the course outline, 2: units in it. */
                                        __('%1$d of %2$d completed', 'iarf-network'),
                                        done,
                                        members.length,
                                    )}
                                </span>
                            </span>
                        )}
                    </button>
                </Heading>
                {!closed && (
                    <ol id={runId} role="list" className="course-outline-section-list">
                        {units
                            .slice(start, index)
                            .map((unit, offset) => renderUnit(unit, start + offset))}
                    </ol>
                )}
            </li>,
        );
    }

    const renderGroup = (key: 'past' | 'upcoming', title: string, from: number, to: number) => {
        if (to <= from) return null;
        const holdsOpen = openIndex >= from && openIndex < to;
        const alone = from === 0 && to === units.length;
        const shown = groupChosen[key] ?? (key === 'upcoming' || alone || holdsOpen);
        // Someone who opens Past themselves wants what is in it: only a group that opens on
        // its own is cut short, and never above the session being read.
        const whole =
            groupWhole[key] ||
            (key === 'past' && !alone) ||
            to - from <= GROUP_ROWS + 1 ||
            openIndex >= from + GROUP_ROWS;
        const end = whole ? to : from + GROUP_ROWS;
        const groupId = `${listId}-${key}`;
        return (
            <li key={key} className="course-outline-section course-outline-group">
                <Heading as="h3" size="body" className="course-outline-heading">
                    <button
                        type="button"
                        className="course-outline-section-toggle"
                        aria-expanded={shown}
                        aria-controls={groupId}
                        onClick={() => setGroupChosen((current) => ({ ...current, [key]: !shown }))}
                    >
                        <span className="course-outline-mark" aria-hidden="true">
                            <Icon
                                name="chevron-down"
                                className={shown ? undefined : '-rotate-90'}
                            />
                        </span>
                        <span className="course-outline-section-title">{title}</span>
                        <span className="course-outline-section-count">{to - from}</span>
                    </button>
                </Heading>
                {shown && (
                    <ol id={groupId} role="list" className="course-outline-section-list">
                        {units
                            .slice(from, end)
                            .map((unit, offset) => renderUnit(unit, from + offset))}
                        {end < to && (
                            <li>
                                <button
                                    type="button"
                                    className="course-outline-earlier"
                                    onClick={() =>
                                        setGroupWhole((current) => ({ ...current, [key]: true }))
                                    }
                                >
                                    <span className="course-outline-mark" aria-hidden="true">
                                        <Icon name="chevron-down" />
                                    </span>
                                    <span>
                                        {sprintf(
                                            /* translators: %d: how many more sessions the list has. */
                                            _n(
                                                'Show %d more session',
                                                'Show %d more sessions',
                                                to - end,
                                                'iarf-network',
                                            ),
                                            to - end,
                                        )}
                                    </span>
                                </button>
                            </li>
                        )}
                    </ol>
                )}
            </li>
        );
    };

    return (
        <>
            {showProgress && (
                <div className="course-outline-progress">
                    <div
                        className="course-progress-track"
                        role="progressbar"
                        aria-label={__('Course progress', 'iarf-network')}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={progressPercent}
                    >
                        <div
                            className="course-progress-fill"
                            style={{ width: `${progressPercent}%` }}
                        ></div>
                    </div>
                    <div className="course-outline-progress-label">
                        <span>{__('Progress', 'iarf-network')}</span>
                        <span>
                            {interpolate(
                                /* translators: <progress/> is the completion percentage, for example 40. */
                                __('<progress/>% Complete', 'iarf-network'),
                                { progress: <span>{progressPercent}</span> },
                            )}
                        </span>
                    </div>
                </div>
            )}
            {!groups && foldEarlier > 0 && (
                <button
                    type="button"
                    className="course-outline-earlier"
                    aria-expanded={earlierShown}
                    aria-controls={listId}
                    onClick={() => setEarlierChosen(!earlierShown)}
                >
                    <span className="course-outline-mark" aria-hidden="true">
                        <Icon
                            name="chevron-down"
                            className={earlierShown ? 'rotate-180' : undefined}
                        />
                    </span>
                    <span>
                        {earlierShown
                            ? __('Hide earlier sessions', 'iarf-network')
                            : sprintf(
                                  /* translators: %d: how many sessions held earlier are folded away. */
                                  _n(
                                      '%d earlier session',
                                      '%d earlier sessions',
                                      foldEarlier,
                                      'iarf-network',
                                  ),
                                  foldEarlier,
                              )}
                    </span>
                </button>
            )}
            <ol id={listId} role="list" className="course-outline-list">
                {groups ? (
                    <>
                        {renderGroup('past', __('Past', 'iarf-network'), 0, groups.past)}
                        {renderGroup(
                            'upcoming',
                            __('Upcoming', 'iarf-network'),
                            groups.past,
                            units.length,
                        )}
                    </>
                ) : (
                    rows
                )}
            </ol>
        </>
    );
}

/**
 * With a unit open, the outline drills into it (P11): "All sessions" back to the list, where the
 * unit sits in the course and its title, then its sections as links, each scrolling the page to
 * it (Readings by title, opening the reader; Resources with a count), and the next unit at the
 * foot. A time slot's page lists its session's times under Meeting with the open one marked.
 * The title is not a heading: the banner's `h1` says it once (9 December).
 */
export function CourseUnitContents({
    model,
    position,
    allLabel,
    onAll,
    recordingLabel,
    aboutLabel,
    href,
    textHref,
    next,
    nextLabel,
    currentId,
    onNavigate,
    titleLang,
    activitySource,
}: {
    model: UnitPageModel;
    /** "Session 2 of 4", or empty. */
    position: string;
    /** "All sessions", "All lessons". */
    allLabel: string;
    onAll: () => void;
    recordingLabel: string;
    aboutLabel: string;
    href: (row: CourseSyllabusItem) => string;
    textHref: (entry: CourseTextEntry) => string;
    next: CourseSyllabusItem | null;
    nextLabel: string;
    currentId: string | number | null;
    onNavigate?: () => void;
    titleLang?: (row: CourseSyllabusItem) => string | undefined;
    /** The unit's activities, when the member may have any; the page's section asks the same. */
    activitySource: SessionActivitySource | null;
}) {
    const { unit, slot, slots, texts } = model;
    const titleId = useId();
    const activities = sessionActivityCount(useSessionActivities(activitySource).data);
    // How many a section holds: the number, and in words for a screen reader.
    const count = (n: number, words: string) => (
        <span className="course-unit-contents-count">
            <span aria-hidden="true">{n}</span>
            <span className="screen-reader-text">{words}</span>
        </span>
    );
    const section = (
        key: UnitSectionKey,
        icon: string,
        label: ReactNode,
        extra?: ReactNode,
        sub?: ReactNode,
    ) => (
        <li className="course-unit-contents-item">
            <a
                href={`#${UNIT_SECTION_ID[key]}`}
                className="course-unit-contents-link"
                onClick={(event) => {
                    event.preventDefault();
                    onNavigate?.();
                    goToUnitSection(key);
                }}
            >
                <Icon name={icon} className="course-unit-contents-icon" />
                <span className="course-unit-contents-label">{label}</span>
                {extra}
            </a>
            {sub}
        </li>
    );
    const timeLinks = slots.length > 1 && (
        <ol role="list" className="course-unit-contents-sub">
            {slots.map((row) => {
                const current = sameId(row.id, currentId);
                return (
                    <li key={row.id}>
                        <Link
                            to={href(row)}
                            onClick={onNavigate}
                            aria-current={current ? 'page' : undefined}
                            className={`course-unit-contents-sublink${current ? ' is-open' : ''}`}
                            lang={titleLang?.(row)}
                        >
                            {timeLabel(unit, row)}
                        </Link>
                    </li>
                );
            })}
        </ol>
    );
    return (
        <div className="course-unit-contents">
            <button type="button" className="course-unit-contents-back" onClick={onAll}>
                <Icon name="chevron-left" />
                <span>{allLabel}</span>
            </button>
            <div className="course-unit-contents-head">
                {position && <p className="course-unit-contents-position">{position}</p>}
                <p id={titleId} className="course-unit-contents-title" lang={titleLang?.(unit)}>
                    {slot ? (
                        <Link to={href(unit)} onClick={onNavigate}>
                            {unit.title}
                        </Link>
                    ) : (
                        unit.title
                    )}
                </p>
            </div>
            <ul role="list" className="course-unit-contents-list" aria-labelledby={titleId}>
                {model.meeting &&
                    section('meeting', 'video', __('Meeting', 'iarf-network'), null, timeLinks)}
                {model.recording && section('recording', 'play', recordingLabel)}
                {texts.length > 0 &&
                    section(
                        'readings',
                        'book-open',
                        __('Readings', 'iarf-network'),
                        null,
                        <ol role="list" className="course-unit-contents-sub">
                            {texts.map((entry) => (
                                <li key={entry.id}>
                                    <Link
                                        to={textHref(entry)}
                                        onClick={onNavigate}
                                        className="course-unit-contents-sublink"
                                    >
                                        <span>{entry.title}</span>
                                        {entry.reading_minutes > 0 && (
                                            <span className="course-unit-contents-meta">
                                                {readingTimeLabel(entry.reading_minutes)}
                                            </span>
                                        )}
                                    </Link>
                                </li>
                            ))}
                        </ol>,
                    )}
                {model.resources > 0 &&
                    section(
                        'resources',
                        'paperclip',
                        __('Resources', 'iarf-network'),
                        count(
                            model.resources,
                            sprintf(
                                /* translators: %d: how many files and links the session has. */
                                _n('%d item', '%d items', model.resources, 'iarf-network'),
                                model.resources,
                            ),
                        ),
                    )}
                {activitySource &&
                    activities > 0 &&
                    section(
                        'activities',
                        'clipboard-list',
                        __('Activities', 'iarf-network'),
                        count(
                            activities,
                            sprintf(
                                /* translators: %d: how many quizzes and assignments go with the session. */
                                _n('%d activity', '%d activities', activities, 'iarf-network'),
                                activities,
                            ),
                        ),
                    )}
                {model.about && section('about', 'circle-info', aboutLabel)}
                {model.times &&
                    section('times', 'calendar', __('Time slots', 'iarf-network'), null, timeLinks)}
            </ul>
            {next && (
                <Link to={href(next)} onClick={onNavigate} className="course-unit-contents-next">
                    <span className="course-unit-contents-next-label">{nextLabel}</span>
                    <span className="course-unit-contents-next-title" lang={titleLang?.(next)}>
                        {next.title}
                    </span>
                    <Icon name="chevron-right" />
                </Link>
            )}
        </div>
    );
}

/**
 * Below 1024 px the outline opens as a sheet from "Contents" (lessons plan 6.2): a modal
 * dialog, closed by its button, Escape, a click outside it or choosing a row. It holds what the
 * sidebar holds: the list, or the open unit's contents.
 */
export function CourseOutlineSheet({
    title,
    onClose,
    children,
}: {
    title: string;
    onClose: () => void;
    /** Given the sheet's close, for the rows to call when chosen. */
    children: (close: () => void) => ReactNode;
}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    useDocumentScrollLock();
    useEffect(() => {
        const dialog = dialogRef.current;
        const returnFocus =
            document.activeElement instanceof HTMLElement ? document.activeElement : null;
        dialog?.showModal();
        dialog?.querySelector<HTMLElement>('[aria-current="page"]')?.scrollIntoView({
            block: 'center',
        });
        return () => {
            // React removes the dialog before passive cleanup, so the dialog's own focus
            // restoration can leave focus on the body: return it to "Contents".
            if (dialog?.open) dialog.close();
            if (returnFocus?.isConnected) returnFocus.focus({ preventScroll: true });
        };
    }, []);
    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                className="course-outline-sheet"
                onCancel={(event) => {
                    event.preventDefault();
                    onClose();
                }}
                onClick={(event) => {
                    if (event.target === event.currentTarget) onClose();
                }}
            >
                <div className="course-outline-sheet-header">
                    <h2 id={titleId} className="course-outline-title">
                        {title}
                    </h2>
                    <button
                        type="button"
                        className="course-outline-sheet-close"
                        onClick={onClose}
                        aria-label={__('Close', 'iarf-network')}
                    >
                        <Icon name="xmark" />
                    </button>
                </div>
                <nav aria-labelledby={titleId} className="course-outline-sheet-body">
                    {children(onClose)}
                </nav>
            </dialog>
        </ScopedPortal>
    );
}
