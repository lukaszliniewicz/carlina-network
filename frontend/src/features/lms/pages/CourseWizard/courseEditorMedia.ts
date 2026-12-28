import type { CourseMaterial, CourseMediaSource, CourseMediaTrack } from '@/types';

const positiveId = (value: unknown): number => {
    if (typeof value !== 'number' && (typeof value !== 'string' || !/^[1-9][0-9]*$/.test(value)))
        return 0;
    const id = Number(value);
    return Number.isSafeInteger(id) && id > 0 ? id : 0;
};

export const readyEditorSource = (track: CourseMediaTrack): CourseMediaSource | undefined => {
    if (track.readiness_status !== 'ready') return undefined;
    const sources = (track.sources || []).filter(
        (source) =>
            source.readiness_status === 'ready' &&
            (source.provider === 'youtube'
                ? /^[A-Za-z0-9_-]{11}$/.test(source.provider_ref || '')
                : positiveId(source.library_version_id) > 0),
    );
    return sources.find((source) => Boolean(source.is_default)) || sources[0];
};

export const editorMediaTrack = (
    tracks: CourseMediaTrack[],
    entityType: 'syllabus' | 'attachment',
    entityId: unknown,
): CourseMediaTrack | undefined => {
    const id = positiveId(entityId);
    if (!id) return undefined;
    return tracks.find(
        (track) =>
            positiveId(track.id) > 0 &&
            track.entity_type === entityType &&
            positiveId(track.entity_id) === id &&
            (track.role === 'main' ||
                (entityType === 'syllabus' &&
                    track.role === 'dub' &&
                    track.dub_mode === 'separate_video')) &&
            Boolean(readyEditorSource(track)),
    );
};

// Delivery proxies belong to the response, while independent links remain
// editable metadata. A nonce-bearing proxy must not enter a later draft save.
export const editableMaterialUrl = (material: CourseMaterial): string => {
    const url = material.url || '';
    if (material.context === 'link') return url;
    return material.download_url && url.split('?')[0] === material.download_url.split('?')[0]
        ? ''
        : url;
};
