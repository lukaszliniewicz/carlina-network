import client from '@/api/client';
import type {
    CourseResourceLibraryCandidate,
    ResourceNavigation,
    ResourceReadingStart,
    ResourceReceipt,
    ResourceUpload,
    ResourceLibraryScope,
} from './courseResources';
export type {
    CourseResourceLibraryCandidate,
    CourseResource,
    ResourceReadingStart,
    ResourceNavigation,
    ResourceNavigationEntry,
    ResourceUpload,
} from './courseResources';
export { readingStartInput } from './courseResources';

const base = (courseId: number) => `iarf-lms/v1/courses/${courseId}/resources`;
export const resourceRequestKey = () => `resource:${crypto.randomUUID()}`;

export const createCourseResource = (courseId: number, data: Record<string, unknown>) =>
    client.post<ResourceReceipt>(base(courseId), data).then((response) => response.data);

export const updateCourseResource = (courseId: number, id: number, data: Record<string, unknown>) =>
    client
        .patch<ResourceReceipt>(`${base(courseId)}/${id}`, data)
        .then((response) => response.data);

export const detachCourseResource = (courseId: number, id: number, revision: number, key: string) =>
    client
        .delete<ResourceReceipt>(`${base(courseId)}/${id}`, {
            data: { expected_revision: revision, idempotency_key: key },
        })
        .then((response) => response.data);

export const searchCourseResourceLibrary = (
    courseId: number,
    search: string,
    scope: ResourceLibraryScope = 'catalogue',
) =>
    client
        .get<{ resources: CourseResourceLibraryCandidate[] }>(`${base(courseId)}/library`, {
            params: { search, per_page: 12, ...(scope === 'private' ? { scope } : {}) },
        })
        .then((response) => {
            const resources = response.data.resources;
            if (
                !Array.isArray(resources) ||
                !resources.every(
                    (resource) =>
                        resource &&
                        Number.isInteger(resource.library_item_id) &&
                        resource.library_item_id > 0 &&
                        typeof resource.title === 'string' &&
                        (scope === 'private'
                            ? resource.content_access === 'private'
                            : ['public', 'members_only'].includes(resource.content_access)) &&
                        Array.isArray(resource.versions) &&
                        resource.versions.length > 0 &&
                        resource.versions.every(
                            (version) => Number.isInteger(version.id) && version.id > 0,
                        ),
                )
            )
                throw new Error('Library search returned an invalid response. Please try again.');
            return resources;
        });

export const getResourceNavigation = (courseId: number, versionId: number, prepare = false) =>
    (prepare
        ? client.post<{ navigation: ResourceNavigation }>(
              `${base(courseId)}/navigation/${versionId}`,
              {},
              { timeout: 120000 },
          )
        : client.get<{ navigation: ResourceNavigation }>(
              `${base(courseId)}/navigation/${versionId}`,
          )
    ).then((response) => {
        const navigation = response.data.navigation;
        if (
            !navigation ||
            navigation.version_id !== versionId ||
            !Array.isArray(navigation.entries) ||
            !['ready', 'needs_preparation', 'empty', 'unavailable'].includes(
                navigation.availability,
            )
        )
            throw new Error('Contents returned an invalid response. Please try again.');
        return navigation;
    });

export const prepareResourceUpload = (courseId: number, data: Record<string, unknown>) =>
    client
        .post<ResourceUpload>(`${base(courseId)}/uploads`, data, { timeout: 120000 })
        .then((response) => response.data);

export const resolveResourceReadingStart = (courseId: number, start: ResourceReadingStart) =>
    client
        .post<{ selection: ResourceReadingStart & { reader_path?: string } }>(
            `${base(courseId)}/navigation/${start.version_id}/resolve`,
            {
                toc_entry_id: start.toc_entry_id,
                toc_revision: start.toc_revision,
                source_fingerprint: start.source_fingerprint,
            },
        )
        .then((response) => response.data.selection);

export const inspectResourceUpload = (courseId: number, operationId: string) =>
    client
        .get<ResourceUpload>(`${base(courseId)}/uploads/${operationId}`)
        .then((response) => response.data);

export const completeResourceUpload = (
    courseId: number,
    operationId: string,
    revision: number,
    key: string,
) =>
    client
        .post<ResourceUpload>(
            `${base(courseId)}/uploads/${operationId}/complete`,
            {
                expected_revision: revision,
                idempotency_key: key,
            },
            { timeout: 600000 },
        )
        .then((response) => response.data);

export const cancelResourceUpload = (
    courseId: number,
    operationId: string,
    revision: number,
    key: string,
) =>
    client
        .post<ResourceUpload>(`${base(courseId)}/uploads/${operationId}/cancel`, {
            expected_revision: revision,
            idempotency_key: key,
        })
        .then((response) => response.data);
