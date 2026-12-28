import type { CourseMediaTrack } from '@/types';

export const normalizeMediaLanguage = (language: string | undefined) =>
    String(language || '')
        .trim()
        .replace(/_/g, '-')
        .toLowerCase();

/** Accept canonical records and the language alias used by older snapshots. */
export const mediaTrackLanguage = (track: CourseMediaTrack, fallback = 'und') =>
    normalizeMediaLanguage(track.language_code || track.language || fallback) || 'und';

export function defaultSpokenTrackIndex(
    tracks: CourseMediaTrack[],
    requestedLanguage: string,
    sourceLanguage = 'und',
): number {
    const requested = normalizeMediaLanguage(requestedLanguage);
    const source = normalizeMediaLanguage(sourceLanguage);
    for (const language of [requested, requested.split('-')[0]]) {
        if (!language || language === 'und') continue;
        const exact = tracks.findIndex((track) => mediaTrackLanguage(track) === language);
        if (exact >= 0) return exact;
    }
    for (const language of [source, source.split('-')[0]]) {
        if (!language || language === 'und') continue;
        const original = tracks.findIndex(
            (track) => track.role === 'main' && mediaTrackLanguage(track, source) === language,
        );
        if (original >= 0) return original;
    }
    const markedOriginal = tracks.findIndex((track) => track.role === 'main' && track.is_default);
    if (markedOriginal >= 0) return markedOriginal;
    const original = tracks.findIndex((track) => track.role === 'main');
    if (original >= 0) return original;
    const marked = tracks.findIndex((track) => Boolean(track.is_default));
    return marked >= 0 ? marked : tracks.length ? 0 : -1;
}
