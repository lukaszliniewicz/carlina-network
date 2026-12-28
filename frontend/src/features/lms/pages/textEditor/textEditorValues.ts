/**
 * Small pure helpers of the text editor (lessons plan 6.7): recording times, embed addresses and
 * the outline. No React and no DOM, so tests load them in Node.
 */
/** The schema's limit for `data-iarf-seek`: six digits of seconds. */
const MAX_SEEK_SECONDS = 999_999;

/**
 * A recording time as authors type it: `9:42`, `09:42`, `1:18:02` or plain seconds (`582`).
 * Minutes and seconds after the first part are two digits below 60. Null when it is not one.
 */
export const parseRecordingTime = (input: string): number | null => {
    const value = input.trim();
    if (/^[0-9]{1,6}$/.test(value)) {
        const seconds = Number(value);
        return seconds <= MAX_SEEK_SECONDS ? seconds : null;
    }
    const parts = value.split(':');
    if (parts.length < 2 || parts.length > 3) return null;
    if (!/^[0-9]{1,3}$/.test(parts[0]) || parts.slice(1).some((part) => !/^[0-5][0-9]$/.test(part)))
        return null;
    const numbers = parts.map(Number);
    const seconds =
        numbers.length === 3
            ? numbers[0] * 3600 + numbers[1] * 60 + numbers[2]
            : numbers[0] * 60 + numbers[1];
    return seconds <= MAX_SEEK_SECONDS ? seconds : null;
};

/** `582` -> `9:42`, `4682` -> `1:18:02`: how a recording time reads in a text. */
export const formatRecordingTime = (seconds: number): string => {
    const whole = Math.max(0, Math.floor(seconds));
    const hours = Math.floor(whole / 3600);
    const minutes = Math.floor((whole % 3600) / 60);
    const rest = String(whole % 60).padStart(2, '0');
    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}`
        : `${minutes}:${rest}`;
};

const YOUTUBE_ID = /^[A-Za-z0-9_-]{6,20}$/;

/**
 * What an author pastes as an embed, turned into the address of its player: a YouTube watch,
 * short or Shorts link becomes its youtube-nocookie player, a Vimeo page its player, a shared
 * Google file its preview. Null when it is not an https address or names no video. Whether the
 * result is allowed is the page vocabulary's call (`isPageEmbedUrl`).
 */
export const pageEmbedCandidate = (input: string): string | null => {
    const value = input.trim();
    let url: URL;
    try {
        url = new URL(value);
    } catch {
        return null;
    }
    if (url.protocol !== 'https:') return null;
    const host = url.hostname
        .toLowerCase()
        .replace(/^www\./, '')
        .replace(/^m\./, '');
    let address = value;
    if (host === 'youtube.com' || host === 'youtu.be' || host === 'youtube-nocookie.com') {
        const path = url.pathname.split('/').filter(Boolean);
        const id =
            host === 'youtu.be'
                ? path[0]
                : path[0] === 'watch'
                  ? url.searchParams.get('v')
                  : ['embed', 'shorts', 'live'].includes(path[0] ?? '')
                    ? path[1]
                    : null;
        if (!id || !YOUTUBE_ID.test(id)) return null;
        // `t=90` and `t=90s` carry over; `t=1m30s` and the like are left for the author.
        const at = (url.searchParams.get('t') || url.searchParams.get('start') || '').match(
            /^([0-9]{1,6})s?$/,
        );
        const start = at ? Number(at[1]) : 0;
        address = `https://www.youtube-nocookie.com/embed/${id}${start > 0 ? `?start=${start}` : ''}`;
    } else if (host === 'vimeo.com') {
        const id = url.pathname.split('/').filter(Boolean)[0];
        if (!id || !/^[0-9]{3,12}$/.test(id)) return null;
        address = `https://player.vimeo.com/video/${id}`;
    } else if (host === 'drive.google.com' || host === 'docs.google.com') {
        // A shared file's own page refuses to be framed; its `/preview` is the embeddable view.
        const match = url.pathname.match(
            /^\/(file|document|spreadsheets|presentation)\/d\/([A-Za-z0-9_-]{10,})(?:\/|$)/,
        );
        if (match) address = `https://${url.hostname}/${match[1]}/d/${match[2]}/preview`;
    }
    return address;
};

export interface EditorOutlineEntry {
    /** Position of the heading in the document, for jumping to it. */
    pos: number;
    level: number;
    text: string;
    /** The level before it, when this heading skips one (h4 straight after h2). */
    skippedFrom: number | null;
}

/**
 * The outline of the text being written, with skipped levels flagged as the server's
 * `heading_level_skipped` check does (the text starts at level 1, its title).
 */
export const editorOutline = (
    headings: Array<{ pos: number; level: number; text: string }>,
): EditorOutlineEntry[] => {
    let previous = 1;
    return headings.map((heading) => {
        const entry = {
            ...heading,
            text: heading.text.trim(),
            skippedFrom: heading.level > previous + 1 ? previous : null,
        };
        previous = heading.level;
        return entry;
    });
};
