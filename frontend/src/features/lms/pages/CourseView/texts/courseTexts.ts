import type {
    Course,
    CourseMaterial,
    CourseSyllabusItem,
    CourseText,
    CourseTextEntry,
    CourseTextOutlineEntry,
} from '../../../../../types/index.ts';
import { isPlayableRecordingTrack, sessionRecordingTracks } from '../../../utils/recordingPlan.ts';
import { sessionStartMs } from '../../../utils/courseCalendarExport.ts';
import { _n, sprintf } from '../../../../../shared/i18n/wordpress.ts';
import { findTextEntry, parseSeekSeconds, seekStartFromSearch, unitTexts } from './textIndex.ts';

/**
 * The reading side of course texts (lessons plan 6.2 and 6.3): which texts a unit has, how its
 * page shows them, where a recording time leads and what previous and next are. Pure functions
 * over the course read and the page read, so tests run them in Node. Nothing here touches a body.
 */

type StructureCourse = Pick<Course, 'structure'> | null | undefined;

export { findTextEntry, parseSeekSeconds, seekStartFromSearch, unitTexts };

export type TextNeighbour =
    { kind: 'text'; entry: CourseTextEntry } | { kind: 'unit'; unit: CourseSyllabusItem };

/**
 * Previous and next on a reading page. They step through the unit's texts first; before the
 * first text is the unit's own page, and after the last the next unit (6.2).
 */
export const textNeighbours = (
    course: (StructureCourse & Pick<Course, 'syllabus'>) | null | undefined,
    unit: CourseSyllabusItem,
    textId: number | string,
): { previous: TextNeighbour | null; next: TextNeighbour | null } => {
    const texts = unitTexts(course, unit.id);
    const index = texts.findIndex((entry) => String(entry.id) === String(textId));
    if (index < 0) return { previous: { kind: 'unit', unit }, next: null };
    const previous: TextNeighbour =
        index > 0 ? { kind: 'text', entry: texts[index - 1] } : { kind: 'unit', unit };
    if (index < texts.length - 1)
        return { previous, next: { kind: 'text', entry: texts[index + 1] } };
    const units = course?.syllabus ?? [];
    const position = units.findIndex((item) => Number(item.id) === Number(unit.id));
    const following = position >= 0 ? units[position + 1] : undefined;
    return { previous, next: following ? { kind: 'unit', unit: following } : null };
};

const parseItemId = (value: string | null | undefined): number | null =>
    /^[1-9][0-9]{0,18}$/.test(String(value ?? '')) ? Number(value) : null;

const isUpcoming = (item: CourseSyllabusItem, now: number): boolean => {
    if (item.occurrences?.length) return item.occurrences.every((slot) => isUpcoming(slot, now));
    const start = sessionStartMs(item);
    return start !== null && start > now;
};

/** Whether the item's own recording plays in the course player (a Zoom cloud link cannot seek). */
export const hasSeekableRecording = (
    course: Course,
    item: CourseSyllabusItem,
    now: number,
): boolean =>
    !isUpcoming(item, now) && sessionRecordingTracks(course, item).some(isPlayableRecordingTrack);

/**
 * Whose recording a time refers to. A named time slot means that slot's recording and nothing
 * else (another recording has another timeline). Without one: the unit's own recording, or the
 * only one of its time slots that has one; with several, the time stays plain text.
 */
export const recordingOwner = (
    course: Course,
    unit: CourseSyllabusItem,
    slotId: number | null,
    now: number,
): CourseSyllabusItem | null => {
    const slots = unit.occurrences ?? [];
    if (slotId !== null && slotId !== Number(unit.id)) {
        const slot = slots.find((item) => Number(item.id) === slotId);
        return slot && hasSeekableRecording(course, slot, now) ? slot : null;
    }
    if (hasSeekableRecording(course, unit, now)) return unit;
    if (slotId !== null) return null;
    const withRecording = slots.filter((slot) => hasSeekableRecording(course, slot, now));
    return withRecording.length === 1 ? withRecording[0] : null;
};

export type SeekPlan =
    | { kind: 'plain' }
    | { kind: 'here'; seconds: number }
    | { kind: 'open'; item: CourseSyllabusItem; seconds: number };

/**
 * What a recording time does. Read in place on the unit's page, a time in the unit's own
 * recording seeks the player there; anywhere else it opens the recording's page at that time.
 * Without a recording it is plain text.
 */
export const planSeek = ({
    course,
    unit,
    seconds,
    slot,
    inPlace,
    now,
}: {
    course: Course;
    unit: CourseSyllabusItem;
    seconds: string | null | undefined;
    slot: string | null | undefined;
    inPlace: boolean;
    now: number;
}): SeekPlan => {
    const at = parseSeekSeconds(seconds);
    if (at === null) return { kind: 'plain' };
    const owner = recordingOwner(course, unit, parseItemId(slot), now);
    if (!owner) return { kind: 'plain' };
    if (inPlace && Number(owner.id) === Number(unit.id)) return { kind: 'here', seconds: at };
    return { kind: 'open', item: owner, seconds: at };
};

/** `path` with `?t=` set to the time (other parameters kept). */
export const withSeekTime = (path: string, seconds: number): string => {
    const [beforeHash, hash = ''] = path.split('#', 2);
    const [pathname, search = ''] = beforeHash.split('?', 2);
    const params = new URLSearchParams(search);
    params.set('t', String(seconds));
    return `${pathname}?${params.toString()}${hash ? `#${hash}` : ''}`;
};

/** A teaser: the reader may see the title and reading time, not the text (6.6). */
export const isTeaser = (text: Pick<CourseText, 'body'>): boolean => text.body === null;

/**
 * The material a reference names: the unit's own, then the course's. A time slot's page reads its
 * session's texts, so the session's materials are the unit's here.
 */
export const referencedMaterial = (
    course: Pick<Course, 'course_materials'>,
    unit: Pick<CourseSyllabusItem, 'attachments'>,
    resourceId: string | null | undefined,
): CourseMaterial | null => {
    const id = parseItemId(resourceId);
    if (id === null) return null;
    // Plain concat: the pinned WP-CLI cannot parse a spread of `??` and would skip this file.
    const materials = (unit.attachments ?? []).concat(course.course_materials ?? []);
    return materials.find((material) => Number(material.id) === id) ?? null;
};

/**
 * A Library reader address opened at a PDF page. The Library takes `reader_page` (WordPress
 * reserves `page`); an EPUB has no pages, so its address is left as it is.
 */
export const readerAddressAtPage = (
    url: string,
    format: string | null | undefined,
    page: string | null | undefined,
): string => {
    const number = /^[1-9][0-9]{0,6}$/.test(String(page ?? '')) ? Number(page) : null;
    if (number === null || format !== 'pdf' || !/\/reader\/[1-9]\d*\/?(?:[?#]|$)/.test(url))
        return url;
    try {
        const address = new URL(url);
        address.searchParams.set('reader_page', String(number));
        return address.toString();
    } catch {
        return url;
    }
};

/**
 * The heading an address's `#…` names, or '' when there is none or it cannot be decoded (an
 * address ending in "#%" must not take the page down).
 */
export const headingIdFromHash = (hash: string): string => {
    const raw = hash.startsWith('#') ? hash.slice(1) : hash;
    if (!raw) return '';
    try {
        return decodeURIComponent(raw);
    } catch {
        return '';
    }
};

/** The outline entries a reader can go to: one without an id has nowhere to lead. */
export const navigableOutline = (
    outline: readonly CourseTextOutlineEntry[],
): CourseTextOutlineEntry[] => outline.filter((entry) => entry.id.trim() !== '');

/** Decision 18: beyond its title, a text is only ever "6 min read" to a learner. */
export const readingTimeLabel = (minutes: number): string =>
    minutes > 0
        ? sprintf(
              /* translators: %d: minutes it takes to read a course text, e.g. "6 min read". */
              _n('%d min read', '%d min read', minutes, 'iarf-network'),
              minutes,
          )
        : '';
