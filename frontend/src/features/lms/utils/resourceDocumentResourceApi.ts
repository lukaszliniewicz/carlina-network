import client from '@/api/client';
import {
    buildDocumentResourceParams,
    getDocumentResourcePath,
    normalizePositiveInts,
    type LibraryDocumentDescriptor,
} from './resourceDocumentTranslations';

/**
 * Focused Library document-resource API (network only; pure helpers stay
 * testable). Pins travel as a real `version_ids[]` array and every fetch
 * uses the metadata viewing context so externally owned books do not demand
 * edit authority.
 */
export const getLibraryDocumentResource = (
    itemId: number | string,
    versionIds: number[] = [],
): Promise<LibraryDocumentDescriptor> =>
    client
        .get<LibraryDocumentDescriptor>(getDocumentResourcePath(itemId), {
            params: buildDocumentResourceParams(versionIds),
        })
        .then((response) => response.data);

export const getLibraryDocumentResources = (
    requests: Array<{ item_id: number; version_ids?: number[] }>,
): Promise<LibraryDocumentDescriptor[]> => {
    const unique = new Map<number, number[]>();
    requests.forEach((request) => {
        const id = Math.trunc(Number(request.item_id || 0));
        if (!Number.isFinite(id) || id <= 0 || unique.has(id)) return;
        unique.set(id, normalizePositiveInts(request.version_ids));
    });
    return Promise.all(
        [...unique.entries()].map(([item_id, version_ids]) =>
            getLibraryDocumentResource(item_id, version_ids),
        ),
    );
};
