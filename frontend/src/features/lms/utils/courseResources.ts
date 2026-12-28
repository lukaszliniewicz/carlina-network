import type { ResourceDocumentOption } from './resourceDocumentTranslations';

export interface ResourceReadingStart {
    version_id: number;
    toc_entry_id: string;
    toc_revision: string;
    source_fingerprint: string;
    label?: string;
    // EPUB archive paths remain Library-owned; writes use only the opaque TOC identity.
    target?: { type: 'pdf'; page: number; page_label?: string } | { type: 'epub'; href?: string };
    source_kind?: string;
}

export interface CourseResource {
    id: number;
    syllabus_id: number;
    title: string;
    description: string;
    library_item_id: number;
    library_sync_mode: 'owned' | 'linked';
    url?: string;
    document_options: ResourceDocumentOption[];
    reading_starts?: ResourceReadingStart[];
}

export interface ResourceReceipt {
    resource: CourseResource | null;
    resource_id: number;
    content_revision: number;
    effective_access_mode: string;
    /** Syllabus token from just before this write (inside its transaction). */
    syllabus_revision_before?: string;
    /** Syllabus token from just after this write. */
    syllabus_revision_after?: string;
}

/** Manager search projection, rather than a full Library document descriptor. */
export interface CourseResourceLibraryCandidate {
    library_item_id: number;
    title: string;
    description: string;
    language_code: string;
    content_access: 'public' | 'members_only' | 'private';
    versions: Array<{
        id: number;
        file_type?: string;
        version_role?: string;
        language_code?: string;
        readiness_status?: string;
    }>;
}

export type ResourceLibraryScope = 'catalogue' | 'private';

export const RESOURCE_LIBRARY_ACCESS_LABELS = {
    public: 'Public access',
    members_only: 'Library members only',
    private: 'Your private work',
} as const;

export interface ResourceUpload {
    operation_id: string;
    phase: string;
    /** What the server allows from this phase; an action is offered only when it says so. */
    can_retry?: boolean;
    can_cancel?: boolean;
    resource_id?: number;
    library_version_id?: number;
    content_revision?: number;
    /** Syllabus token pair of the resource creation (or detach on cancel). */
    syllabus_revision_before?: string;
    syllabus_revision_after?: string;
    upload_url?: string;
    next_action?: string;
    reconciliation_reason?: string;
    resource?: CourseResource | null;
    file_name?: string;
    file_type?: string;
    file_size?: number;
    expected_sha256?: string;
}

export interface ResourceNavigationEntry {
    id: string;
    label: string;
    target?: ResourceReadingStart['target'] | null;
    children?: ResourceNavigationEntry[];
}

export interface ResourceNavigation {
    version_id: number;
    source_fingerprint: string;
    toc_revision: string;
    source_kind: string;
    entries: ResourceNavigationEntry[];
    availability: 'ready' | 'needs_preparation' | 'empty' | 'unavailable';
    reason?: string;
    reader_path?: string;
}

/** Only the reviewed version and canonical TOC identity are submitted. */
export const readingStartInput = (start: ResourceReadingStart): ResourceReadingStart => ({
    version_id: start.version_id,
    toc_entry_id: start.toc_entry_id,
    toc_revision: start.toc_revision,
    source_fingerprint: start.source_fingerprint,
});
