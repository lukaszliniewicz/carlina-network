import type { Course, CourseSyllabusItem } from '../../../types/index.ts';
import { __, sprintf } from '../../../shared/i18n/wordpress.ts';
import { networkName } from '../../../shared/utils/networkIdentity.ts';

/**
 * Client-side "save to calendar" helpers for LMS courses.
 *
 * These helpers only ever use fields already delivered by the authorized
 * course read (the backend projection strips Zoom URLs, passcodes,
 * recordings and session descriptions when the viewer lacks content
 * access). They never fetch Zoom data separately and never add endpoints.
 *
 * Timestamp parsing follows `sessionTimestamp` in
 * `pages/CourseCatalog/catalogueLayout` with one deliberate difference:
 * date-only values are rejected. The backend always stores full datetimes,
 * so a bare date would invent a midnight that was never scheduled.
 * Canonical `start_time` values are RFC3339 UTC instants, legacy
 * `start_date` database datetimes are UTC (never browser-local), and
 * `start_time_local` is display-only metadata that must not be used for
 * export math.
 */

export const DEFAULT_SESSION_DURATION_MINUTES = 60;
export const MAX_SESSION_DURATION_MINUTES = 24 * 60;

export interface CourseCalendarSession {
    sessionId: number;
    parentId?: number;
    title: string;
    description?: string;
    startMs: number;
    endMs: number;
    durationMinutes: number;
    permalink?: string;
    zoomUrl?: string;
    zoomPasscode?: string;
}

export interface CourseCalendarSite {
    origin: string;
    host: string;
}

const INSTANT_PATTERN =
    /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/;

/**
 * Parse one timestamp value: explicit offsets are honoured, values without
 * an offset are UTC. Returns null for missing, malformed or impossible
 * dates (including TBA placeholders and bare dates without a time).
 */
export const parseCourseSessionInstant = (value?: string | null): number | null => {
    if (!value) return null;
    const parts = INSTANT_PATTERN.exec(value);
    if (!parts) return null;
    const calendar = new Date(`${parts[1]}-${parts[2]}-${parts[3]}T00:00:00Z`);
    if (
        calendar.getUTCFullYear() !== Number(parts[1]) ||
        calendar.getUTCMonth() + 1 !== Number(parts[2]) ||
        calendar.getUTCDate() !== Number(parts[3]) ||
        Number(parts[4] || 0) > 23 ||
        Number(parts[5] || 0) > 59 ||
        Number(parts[6] || 0) > 59
    ) {
        return null;
    }
    const normalized = value.replace(' ', 'T');
    const timestamp = Date.parse(
        parts[4] && !/(?:Z|[+-]\d{2}:\d{2})$/.test(normalized) ? `${normalized}Z` : normalized,
    );
    return Number.isFinite(timestamp) ? timestamp : null;
};

/** Canonical `start_time` first, legacy UTC `start_date` as fallback. */
export const sessionStartMs = (
    item: Pick<CourseSyllabusItem, 'start_time' | 'start_date'>,
): number | null =>
    parseCourseSessionInstant(item.start_time) ?? parseCourseSessionInstant(item.start_date);

export const normalizeSessionDuration = (
    item: Pick<CourseSyllabusItem, 'duration_minutes' | 'duration'>,
): number => {
    const raw = Number(item.duration_minutes ?? item.duration ?? DEFAULT_SESSION_DURATION_MINUTES);
    if (!Number.isFinite(raw)) return DEFAULT_SESSION_DURATION_MINUTES;
    const floored = Math.floor(raw);
    if (floored <= 0) return DEFAULT_SESSION_DURATION_MINUTES;
    return Math.min(floored, MAX_SESSION_DURATION_MINUTES);
};

/** Only http(s) URLs ever reach an export; everything else is dropped. */
export const isSafeHttpUrl = (value?: string | null): boolean => {
    if (!value) return false;
    try {
        const url = new URL(String(value).trim());
        return url.protocol === 'http:' || url.protocol === 'https:';
    } catch {
        return false;
    }
};

const firstSafeUrl = (candidates: Array<string | undefined>): string | undefined => {
    for (const candidate of candidates) {
        if (candidate && isSafeHttpUrl(candidate)) return candidate.trim();
    }
    return undefined;
};

/**
 * Joining fields come only from the row itself. The backend stores every
 * syllabus row independently, so an occurrence with `zoom_mode: 'none'` or
 * an explicitly empty URL must never revive its parent's Zoom, and an
 * occurrence URL must never be paired with a different parent passcode.
 */
export const resolveSessionZoom = (
    session: Pick<
        CourseSyllabusItem,
        'zoom_mode' | 'zoom_join_url' | 'manual_zoom_url' | 'zoom_passcode' | 'manual_zoom_passcode'
    >,
): { url?: string; passcode?: string } => {
    if (session.zoom_mode === 'none') return {};
    const url = firstSafeUrl(
        [session.zoom_join_url, session.manual_zoom_url].map((value) =>
            value ? String(value).trim() : '',
        ),
    );
    if (!url) return {};
    const passcode = [session.zoom_passcode, session.manual_zoom_passcode]
        .map((value) => (value ? String(value).trim() : ''))
        .find((value) => value !== '');
    return passcode ? { url, passcode } : { url };
};

type SyllabusCarrier = Pick<Course, 'id' | 'syllabus'>;

const toCalendarSession = (
    item: CourseSyllabusItem,
    parent: CourseSyllabusItem | undefined,
    startMs: number,
    nowMs: number,
): CourseCalendarSession | null => {
    const sessionId = Number(item.id);
    if (!Number.isFinite(sessionId) || sessionId <= 0) return null;
    const durationMinutes = normalizeSessionDuration(item);
    const endMs = startMs + durationMinutes * 60000;
    if (!(endMs > nowMs)) return null;
    // The parent contributes only the display title fallback. Descriptions
    // stay exactly as the row carries them (an intentionally empty
    // description stays blank), and joining fields are never inherited.
    const zoom = resolveSessionZoom(item);
    return {
        sessionId,
        parentId: parent ? Number(parent.id) : undefined,
        title: item.title || parent?.title || __('Course session', 'iarf-network'),
        description: item.description || undefined,
        startMs,
        endMs,
        durationMinutes,
        permalink: item.permalink || undefined,
        zoomUrl: zoom.url,
        zoomPasscode: zoom.passcode,
    };
};

/**
 * Flatten every real upcoming parent/occurrence row. Parents that own
 * occurrences contribute only their occurrences (never a duplicate parent
 * row); rows that are past, invalid, TBA or undated are excluded; duplicate
 * canonical session IDs are emitted once. Occurrence-specific timing,
 * descriptions and Zoom credentials are never overwritten by the parent.
 */
export const flattenUpcomingCourseSessions = (
    course: SyllabusCarrier,
    nowMs: number = Date.now(),
): CourseCalendarSession[] => {
    const syllabus = course?.syllabus || [];
    const sessions: CourseCalendarSession[] = [];
    const seen = new Set<number>();
    const emit = (entry: CourseCalendarSession | null) => {
        if (!entry || seen.has(entry.sessionId)) return;
        seen.add(entry.sessionId);
        sessions.push(entry);
    };
    for (const item of syllabus) {
        const occurrences = item.occurrences || [];
        if (occurrences.length > 0) {
            for (const occurrence of occurrences) {
                const startMs = sessionStartMs(occurrence);
                if (startMs === null) continue;
                emit(toCalendarSession(occurrence, item, startMs, nowMs));
            }
            continue;
        }
        const startMs = sessionStartMs(item);
        if (startMs === null) continue;
        emit(toCalendarSession(item, undefined, startMs, nowMs));
    }
    sessions.sort(
        (first, second) => first.startMs - second.startMs || first.sessionId - second.sessionId,
    );
    return sessions;
};

/** Cheap visibility check for header/card buttons; the dialog recomputes precisely at open. */
export const courseHasUpcomingSessions = (
    course: SyllabusCarrier,
    nowMs: number = Date.now(),
): boolean => flattenUpcomingCourseSessions(course, nowMs).length > 0;

type ThinCatalogueDates = Pick<
    Course,
    'next_session_time' | 'next_session_date' | 'first_session_time' | 'first_session_date'
>;

/**
 * Catalogue cards only carry thin date summaries, so card visibility uses
 * those (canonical instant first, legacy UTC fallback). Full syllabus
 * filtering still happens after the lazy `getCourse` fetch at open.
 */
export const cardHasFutureDate = (
    course: ThinCatalogueDates,
    nowMs: number = Date.now(),
): boolean => {
    // Canonical instants take precedence per slot: a stale future legacy
    // value must not override a valid past canonical one.
    const slots = [
        parseCourseSessionInstant(course.next_session_time) ??
            parseCourseSessionInstant(course.next_session_date),
        parseCourseSessionInstant(course.first_session_time) ??
            parseCourseSessionInstant(course.first_session_date),
    ];
    return slots.some((timestamp) => timestamp !== null && timestamp > nowMs);
};

const decodeHtmlEntities = (value: string): string =>
    value
        .replace(/&#x([0-9a-f]+);/gi, (_match, hex) => {
            try {
                return String.fromCodePoint(parseInt(String(hex), 16));
            } catch {
                return '';
            }
        })
        .replace(/&#(\d+);/g, (_match, digits) => {
            try {
                return String.fromCodePoint(Number(digits));
            } catch {
                return '';
            }
        })
        .replace(/&nbsp;/g, ' ')
        .replace(/&amp;/g, '&')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"')
        .replace(/&#39;|&apos;/g, "'");

/** Strip ASCII control characters, including NUL, from exported text. */
export const stripControlCharacters = (value: string): string =>
    String(value).replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/g, '');

/**
 * Course/session titles are display strings that may still carry HTML
 * entities or stray markup. Decode them to plain text before they reach
 * SUMMARY lines and provider subjects.
 */
export const plainTextTitle = (title?: string | null): string =>
    stripControlCharacters(decodeHtmlEntities(String(title || '').replace(/<[^>]+>/g, ' ')))
        .replace(/\s+/g, ' ')
        .trim();

/**
 * Session/course descriptions are stored as HTML. Export plain text that
 * preserves paragraphs and links (`label (https://…)`), dropping unsafe
 * URLs instead of leaking them.
 */
export const htmlToCalendarText = (html?: string | null): string => {
    if (!html) return '';
    let text = String(html)
        .replace(/<(script|style)[^>]*>[\s\S]*?<\/\1>/gi, ' ')
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/(p|div|li|h[1-6]|tr|blockquote)>/gi, '\n\n')
        .replace(/<li[^>]*>/gi, '• ');
    text = text.replace(
        /<a\s+[^>]*href=(["'])(.*?)\1[^>]*>([\s\S]*?)<\/a>/gi,
        (_match, _quote, href: string, label: string) => {
            const clean = String(label)
                .replace(/<[^>]+>/g, ' ')
                .replace(/\s+/g, ' ')
                .trim();
            const url = String(href).trim();
            if (!isSafeHttpUrl(url)) return clean;
            if (!clean || clean === url) return url;
            return `${clean} (${url})`;
        },
    );
    text = text.replace(/<[^>]+>/g, ' ');
    text = decodeHtmlEntities(text);
    text = text
        .split('\n')
        .map((line) => line.replace(/[ \t\u200B]+/g, ' ').trim())
        .join('\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
    return stripControlCharacters(text);
};

/** Combine course + session titles without needless duplication. */
export const buildCourseSessionSummary = (courseTitle: string, sessionTitle: string): string => {
    const course = (courseTitle || '').trim();
    const session = (sessionTitle || '').trim();
    if (!course) return session || __('Course session', 'iarf-network');
    if (!session) return course;
    const lowerCourse = course.toLowerCase();
    const lowerSession = session.toLowerCase();
    if (lowerSession.includes(lowerCourse)) return session;
    if (lowerCourse.includes(lowerSession)) return course;
    return `${course}: ${session}`;
};

export interface DescribedCourseSession {
    uid: string;
    summary: string;
    description: string;
    /** The description for a link: the texts cut short, the links to the session whole. */
    linkDescription: string;
    url?: string;
    location?: string;
    dtstart: string;
    dtend: string;
    startMs: number;
    endMs: number;
}

const sanitizeUidHost = (host?: string): string => {
    const clean = String(host || '')
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9.-]/g, '-')
        .replace(/^-+|-+$/g, '');
    return clean.includes('.') ? clean : 'local';
};

export const formatIcsUtc = (timestampMs: number): string =>
    new Date(timestampMs)
        .toISOString()
        .replace(/[-:]/g, '')
        .replace(/\.\d{3}Z$/, 'Z');

/**
 * Google and Outlook take a link of limited length. It is measured as it is encoded there: a
 * Japanese or Devanagari letter takes nine characters of address. The calendar file keeps the
 * whole text.
 */
const LINK_TEXT_ENCODED_LIMIT = 1500;

/** The longest beginning of the text that fits the limit, cut between code points. */
const shortenForLink = (text: string): string => {
    if (encodeURIComponent(text).length <= LINK_TEXT_ENCODED_LIMIT) return text;
    let kept = '';
    let keptLength = 0;
    for (const character of text) {
        const length = encodeURIComponent(character).length;
        if (keptLength + length > LINK_TEXT_ENCODED_LIMIT) break;
        kept += character;
        keptLength += length;
    }
    return `${kept.trimEnd()}…`;
};

export const describeCourseSession = (
    course: Pick<Course, 'id' | 'title' | 'description' | 'permalink'>,
    session: CourseCalendarSession,
    site: CourseCalendarSite,
    sessionPath?: string,
): DescribedCourseSession => {
    const summary = buildCourseSessionSummary(
        plainTextTitle(course.title),
        plainTextTitle(session.title),
    );
    const sessionText = htmlToCalendarText(session.description);
    const courseText = htmlToCalendarText(course.description);
    const texts: string[] = [];
    if (sessionText) texts.push(sessionText);
    if (courseText && courseText !== sessionText) {
        texts.push(
            sessionText ? `${__('About this course:', 'iarf-network')}\n${courseText}` : courseText,
        );
    }
    const url = firstSafeUrl([
        session.permalink,
        sessionPath ? `${site.origin}${sessionPath}` : undefined,
        course.permalink,
    ]);
    const links: string[] = [];
    if (url) links.push(sprintf(__('More info: %s', 'iarf-network'), url));
    if (session.zoomUrl)
        links.push(sprintf(__('Join online: %s', 'iarf-network'), session.zoomUrl));
    if (session.zoomPasscode)
        links.push(sprintf(__('Passcode: %s', 'iarf-network'), session.zoomPasscode));
    return {
        uid: `lms-course-${Number(course.id)}-session-${Number(session.sessionId)}@${sanitizeUidHost(site.host)}`,
        summary,
        description: [...texts, ...links].join('\n\n'),
        linkDescription: [shortenForLink(texts.join('\n\n')), ...links]
            .filter(Boolean)
            .join('\n\n'),
        url,
        location: session.zoomUrl,
        dtstart: formatIcsUtc(session.startMs),
        dtend: formatIcsUtc(session.endMs),
        startMs: session.startMs,
        endMs: session.endMs,
    };
};

const textEncoder = new TextEncoder();

/** Escape ICS text values: backslashes, newlines, semicolons, commas. */
export const escapeIcsText = (value: string): string =>
    String(value)
        .replace(/\\/g, '\\\\')
        .replace(/\r\n|\r|\n/g, '\\n')
        .replace(/;/g, '\\;')
        .replace(/,/g, '\\,');

/** Fold a content line to 75 octets without splitting a UTF-8 character. */
export const foldIcsLine = (line: string): string[] => {
    if (textEncoder.encode(line).length <= 75) return [line];
    const parts: string[] = [];
    let current = '';
    let currentBytes = 0;
    let limit = 75;
    for (const character of Array.from(line)) {
        const size = textEncoder.encode(character).length;
        if (currentBytes + size > limit) {
            parts.push(current);
            current = ' ';
            currentBytes = 1;
            limit = 75;
        }
        current += character;
        currentBytes += size;
    }
    if (current) parts.push(current);
    return parts;
};

/**
 * Build a static `.ics` payload: stable per-site/per-session UIDs, UTC
 * instants (correct across DST because every instant is absolute), no
 * invitations/attendees/organizer and no METHOD:REQUEST. Saved files are
 * snapshots and never update automatically.
 */
export const buildCourseIcsCalendar = (
    calendarName: string,
    events: DescribedCourseSession[],
    dtstampMs: number = Date.now(),
): string => {
    const lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        `PRODID:-//${networkName().replace(/\/{2,}/g, ' ')}//LMS Course//EN`,
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        `X-WR-CALNAME:${escapeIcsText(calendarName || __('Course sessions', 'iarf-network'))}`,
        'X-WR-TIMEZONE:UTC',
    ];
    const stamp = formatIcsUtc(dtstampMs);
    for (const event of events) {
        lines.push('BEGIN:VEVENT');
        lines.push(`UID:${event.uid}`);
        lines.push(`DTSTAMP:${stamp}`);
        lines.push('SEQUENCE:0');
        lines.push(`DTSTART:${event.dtstart}`);
        lines.push(`DTEND:${event.dtend}`);
        lines.push(`SUMMARY:${escapeIcsText(event.summary)}`);
        if (event.description) lines.push(`DESCRIPTION:${escapeIcsText(event.description)}`);
        if (event.location) lines.push(`LOCATION:${escapeIcsText(event.location)}`);
        if (event.url) lines.push(`URL:${event.url.replace(/[\r\n]/g, '')}`);
        lines.push('STATUS:CONFIRMED');
        lines.push('TRANSP:OPAQUE');
        lines.push('END:VEVENT');
    }
    lines.push('END:VCALENDAR');
    return lines.flatMap((line) => foldIcsLine(line)).join('\r\n') + '\r\n';
};

/** One-click Google template for exactly one session (batch import uses the .ics file). */
export const googleCalendarUrlForSession = (event: DescribedCourseSession): string => {
    const params = new URLSearchParams();
    params.set('action', 'TEMPLATE');
    params.set('text', event.summary);
    params.set('dates', `${event.dtstart}/${event.dtend}`);
    if (event.linkDescription) params.set('details', event.linkDescription);
    if (event.location) params.set('location', event.location);
    return `https://calendar.google.com/calendar/render?${params.toString()}`;
};

const toOutlookInstant = (timestampMs: number): string =>
    new Date(timestampMs).toISOString().replace(/\.\d{3}Z$/, 'Z');

const outlookComposeUrl = (host: string, event: DescribedCourseSession): string => {
    const params = new URLSearchParams();
    params.set('path', '/calendar/action/compose');
    params.set('rru', 'addevent');
    params.set('subject', event.summary);
    params.set('startdt', toOutlookInstant(event.startMs));
    params.set('enddt', toOutlookInstant(event.endMs));
    if (event.linkDescription) params.set('body', event.linkDescription);
    if (event.location) params.set('location', event.location);
    return `https://${host}/calendar/0/deeplink/compose?${params.toString()}`;
};

/** Explicit personal + work endpoints; opened only on direct user action. */
export const outlookCalendarUrlsForSession = (
    event: DescribedCourseSession,
): { personal: string; work: string } => ({
    personal: outlookComposeUrl('outlook.live.com', event),
    work: outlookComposeUrl('outlook.office.com', event),
});

const sanitizeFilenameSegment = (value: string, fallback: string): string => {
    const clean = String(value || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60);
    return clean || fallback;
};

export const courseIcsFilename = (
    course: Pick<Course, 'id' | 'slug'>,
    scope: 'all' | 'single',
    sessionId?: number,
): string => {
    const base = sanitizeFilenameSegment(
        course.slug || '',
        `course-${Number(course.id) || 'sessions'}`,
    );
    return scope === 'single' && sessionId !== undefined
        ? `${base}-session-${Number(sessionId)}.ics`
        : `${base}-sessions.ics`;
};
