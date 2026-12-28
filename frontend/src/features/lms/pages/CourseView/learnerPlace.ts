import { useCallback, useEffect, useRef, useState, type RefObject } from 'react';
import { LEARNER_PLACE_PREFIX } from '../../../../shared/utils/courseDeviceKeys.ts';

/**
 * Where a learner stopped (lessons plan P10), kept on this device only: the block of a text at
 * the top of the screen, and the time in a recording. Nothing is sent to the server.
 */
const PREFIX = LEARNER_PLACE_PREFIX;
const KEEP_MS = 365 * 24 * 60 * 60 * 1000;

let pruned = false;
const prune = () => {
    if (pruned) return;
    pruned = true;
    try {
        const now = Date.now();
        for (let index = window.localStorage.length - 1; index >= 0; index -= 1) {
            const key = window.localStorage.key(index);
            if (!key?.startsWith(PREFIX)) continue;
            const at = Number(JSON.parse(window.localStorage.getItem(key) || '{}')?.at);
            if (!Number.isFinite(at) || now - at > KEEP_MS) window.localStorage.removeItem(key);
        }
    } catch {
        // Storage may be full or blocked: the place is a convenience.
    }
};

/** A kept place with the block count it was saved against, when that was kept (P11). */
const readPlaceEntry = (key: string): { value: number; of: number | null } | null => {
    try {
        const raw = window.localStorage.getItem(PREFIX + key);
        if (!raw) return null;
        const saved = JSON.parse(raw);
        const value = Number(saved?.value);
        const of = Number(saved?.of);
        return Number.isFinite(value)
            ? { value, of: Number.isFinite(of) && of > 0 ? of : null }
            : null;
    } catch {
        return null;
    }
};

export const readPlace = (key: string): number | null => readPlaceEntry(key)?.value ?? null;

/**
 * `of` is how many blocks the text had when the place was saved, so a list of texts can say how
 * far the learner got without loading the text (P11).
 */
export const writePlace = (key: string, value: number | null, of?: number) => {
    try {
        prune();
        if (value === null) window.localStorage.removeItem(PREFIX + key);
        else
            window.localStorage.setItem(
                PREFIX + key,
                JSON.stringify(of ? { value, of, at: Date.now() } : { value, at: Date.now() }),
            );
    } catch {
        // As above.
    }
};

/** The key of a text's place: the language is the one the text was read in. */
export const textPlaceKey = (
    courseId: number | string,
    textId: number | string,
    language: string,
) => `text:${courseId}:${textId}:${language}`;

/**
 * Where in a text the learner stopped: the first of `languages` with a place, and how far into
 * the text it is, from 0 to 1. A place saved before the count was kept says only that there is
 * one (0).
 */
export const findTextPlace = (
    courseId: number | string,
    textId: number | string,
    languages: readonly (string | null | undefined)[],
): { language: string; progress: number } | null => {
    for (const language of languages) {
        if (!language) continue;
        const saved = readPlaceEntry(textPlaceKey(courseId, textId, language));
        if (!saved) continue;
        const progress = saved.of ? Math.min(1, Math.max(0, saved.value / saved.of)) : 0;
        return { language, progress };
    }
    return null;
};

/** How far into a text the learner stopped, from 0 to 1, or null when no place is kept. */
export const readTextProgress = (
    courseId: number | string,
    textId: number | string,
    languages: readonly (string | null | undefined)[],
): number | null => findTextPlace(courseId, textId, languages)?.progress ?? null;

/** Below the sticky bar a block counts as the one being read. */
const READING_LINE_PX = 96;

const scrollToBlock = (block: HTMLElement) => {
    const top = block.getBoundingClientRect().top + window.scrollY - READING_LINE_PX;
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    window.scrollTo({ top, behavior: reduce ? 'auto' : 'smooth' });
};

/**
 * A text's place: the furthest top-level block of the body that has reached the reading line on
 * this visit, saved as the learner scrolls down; cleared at the end, when the text has been read.
 * Going back up, to re-read or to the top where the way back to the session is, keeps it, and
 * the session's Readings row offers Continue from it (P11). `offer` is true when the text opens
 * at its top with a place further down, and `resume` scrolls there.
 */
export function useTextPlace(
    key: string | null,
    bodyRef: RefObject<HTMLElement | null>,
    ready: boolean,
    /** Opened from "Continue" on the unit's page: go to the place instead of offering it. */
    resumeOnOpen = false,
    /**
     * Where Continue found the place when it is not this key's: the same text read in another
     * language, before a translation was ready or under another language choice. Its block is
     * scaled to this text's length, as a translation keeps its original's blocks.
     */
    fallbackKey: string | null = null,
) {
    // The offer belongs to one text: a new key starts without one.
    const [held, setHeld] = useState<{ key: string | null; offer: number | null }>({
        key,
        offer: null,
    });
    if (held.key !== key) setHeld({ key, offer: null });
    const offer = held.key === key ? held.offer : null;
    const setOffer = useCallback(
        (next: number | null | ((current: number | null) => number | null)) =>
            setHeld((current) => ({
                key: current.key,
                offer: typeof next === 'function' ? next(current.offer) : next,
            })),
        [],
    );

    useEffect(() => {
        if (!key || !ready) return;
        const own = readPlaceEntry(key);
        const other = own || !fallbackKey ? null : readPlaceEntry(fallbackKey);
        // Something else (a link's own place on Back) may move the page first: offer only when
        // the text is still at its top a moment later.
        const timer = window.setTimeout(() => {
            const blocks = bodyRef.current?.children.length ?? 0;
            const saved = own
                ? own.value
                : other?.of
                  ? Math.round((other.value / other.of) * blocks)
                  : null;
            if (saved === null || saved < 2 || saved >= blocks || window.scrollY >= 200) return;
            const block = resumeOnOpen ? bodyRef.current?.children[saved] : null;
            if (block instanceof HTMLElement) scrollToBlock(block);
            else setOffer(saved);
        }, 600);
        return () => window.clearTimeout(timer);
    }, [bodyRef, fallbackKey, key, ready, resumeOnOpen, setOffer]);

    useEffect(() => {
        if (!key || !ready) return;
        let frame = 0;
        // Blocks 0 and 1 are the top: a place starts at 2.
        let furthest = 1;
        const measure = () => {
            frame = 0;
            const body = bodyRef.current;
            if (!body) return;
            const blocks = Array.from(body.children);
            if (blocks.length < 3) return;
            const index = blocks.findIndex(
                (block) => block.getBoundingClientRect().bottom > READING_LINE_PX,
            );
            const last = blocks[blocks.length - 1].getBoundingClientRect();
            const atEnd = last.bottom <= window.innerHeight;
            if (atEnd) {
                writePlace(key, null);
            } else if (index > furthest) {
                // At most one write for each block reached: no need to throttle.
                furthest = index;
                writePlace(key, index, blocks.length);
            }
            setOffer((current) => (current !== null && index >= current - 1 ? null : current));
        };
        const onScroll = () => {
            if (!frame) frame = window.requestAnimationFrame(measure);
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => {
            window.removeEventListener('scroll', onScroll);
            if (frame) window.cancelAnimationFrame(frame);
        };
    }, [bodyRef, key, ready, setOffer]);

    const resume = useCallback(() => {
        const block = offer !== null ? bodyRef.current?.children[offer] : null;
        setOffer(null);
        if (block instanceof HTMLElement) scrollToBlock(block);
    }, [bodyRef, offer, setOffer]);

    return { offer: offer !== null, resume };
}

/**
 * A recording's place: the time, saved every few seconds of playback from 30 s in and
 * cleared in the last 30 s. `offer` is the saved time while the learner has not passed it.
 */
export function useMediaPlace(key: string | null) {
    const offerFor = (forKey: string | null) => {
        const saved = forKey ? readPlace(forKey) : null;
        return saved !== null && saved >= 30 ? saved : null;
    };
    // Read once per recording: a new key takes its own saved place.
    const [held, setHeld] = useState(() => ({ key, offer: offerFor(key) }));
    if (held.key !== key) setHeld({ key, offer: offerFor(key) });
    const offer = held.key === key ? held.offer : null;
    const savedAtRef = useRef(0);

    const onProgress = useCallback(
        (seconds: number, duration: number) => {
            if (!key || !Number.isFinite(seconds)) return;
            setHeld((current) =>
                current.offer !== null && seconds >= current.offer - 5
                    ? { ...current, offer: null }
                    : current,
            );
            if (Number.isFinite(duration) && duration > 0 && seconds > duration - 30) {
                writePlace(key, null);
                return;
            }
            const now = Date.now();
            if (seconds < 30 || now - savedAtRef.current < 5000) return;
            savedAtRef.current = now;
            writePlace(key, Math.floor(seconds));
        },
        [key],
    );

    return {
        offer,
        onProgress,
        dismiss: () => setHeld((current) => ({ ...current, offer: null })),
    };
}

/** "12:34", or "1:02:03" past an hour. */
export const formatPlaceTime = (seconds: number): string => {
    const whole = Math.max(0, Math.floor(seconds));
    const hours = Math.floor(whole / 3600);
    const minutes = Math.floor((whole % 3600) / 60);
    const rest = String(whole % 60).padStart(2, '0');
    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}`
        : `${minutes}:${rest}`;
};
