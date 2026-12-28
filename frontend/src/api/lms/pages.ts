/**
 * Course texts (LMS "pages"): the typed client for the text editor.
 *
 * Routes live in `IARF_LMS_Page_Controller`; the read is the working copy
 * (`view=working_draft`), and every write is revision-guarded and carries the body
 * hash it replaces. Errors are WP_Error payloads: `code`, `message` and `data`
 * (a wrong `expected_body_hash` answers 409 `page_changed`, a stale course
 * revision 409 `course_revision_conflict`, a publication in progress 409
 * `publication_candidate_active` with `since`).
 */
import axios from 'axios';
import client from '../client.ts';
import type { CourseTextOutlineEntry } from '../../types';

/** The working copy of one text, as `GET /courses/{id}/pages/{page_id}?view=working_draft` shapes it. */
export interface CoursePage {
    id: number;
    syllabus_id: number;
    title: string;
    language: string;
    source_language: string;
    fallback: boolean;
    body: string;
    body_hash: string;
    word_count: number;
    reading_minutes: number;
    /** From the server's own headings; headless and already in reading order. */
    outline: CourseTextOutlineEntry[];
    state: 'draft' | 'published';
    /** `null` when the course has no published snapshot to compare with. */
    differs_from_published: boolean | null;
    updated_at: string;
}

/** One dropped thing, counted: `{ attribute: 'style', count: 3 }`, `{ class: 'MsoNormal', count: 1 }`. */
export type CoursePageRemovedEntry = { count: number; attribute?: string; class?: string };

/** A check that never refuses: `{ code, message, anchor }`. */
export interface PageCheck {
    code: string;
    message: string;
    /** The element's place in the body (`body > p:nth-child(2)`) or a heading id. */
    anchor?: string;
}

/** A write result: the page after the write, plus what the write did. */
export interface CoursePageWrite extends CoursePage {
    content_revision: number;
    removed: CoursePageRemovedEntry[];
    checks: PageCheck[];
    dry_run: boolean;
}

/** One text in the manager's list, beside the syllabus. */
export interface CoursePageListEntry {
    id: number;
    syllabus_id: number;
    title: string;
    sort_order: number;
    reading_minutes: number;
    word_count: number;
}

export interface CoursePageStructure {
    pages: CoursePageListEntry[];
    /** Managers only: texts whose unit is gone. */
    detached_pages?: Array<{ id: number; title: string }>;
}

/** `GET /courses/{id}/pages`: the working texts and the course revision they were read at. */
export interface CoursePageList {
    course_id: number;
    content_revision: number;
    structure: CoursePageStructure;
}

export interface PageSchemaLimits {
    max_bytes: number;
    max_elements: number;
    max_depth: number;
}

export interface PageSchemaAttribute {
    kind: 'url' | 'embed_url' | 'pattern' | 'enum' | 'text' | 'classes' | 'style' | 'heading_id';
    pattern?: string;
    values?: string[];
    patterns?: string[];
}

export interface PageSchemaElement {
    tag: string;
    children: string[];
    match_class?: string;
    attributes?: Record<string, PageSchemaAttribute>;
}

export interface PageVocabulary {
    version: number;
    limits: PageSchemaLimits;
    url_protocols: string[];
    embed_hosts: string[];
    root: { children: string[] };
    groups: Record<string, string[]>;
    elements: Record<string, PageSchemaElement>;
    checks: string[];
}

export interface PageReadingMinutesRule {
    words_per_minute: number;
    characters_per_minute: number;
    character_languages: string[];
    minimum: number;
    empty: number;
    rule: string;
}

/** `GET /courses/{id}/pages/schema`: the text vocabulary, limits, checks and the reading-minutes rule. */
export interface PageSchemaDocument {
    vocabulary: PageVocabulary;
    limits: PageSchemaLimits;
    checks: string[];
    reading_minutes_rule: PageReadingMinutesRule;
}

export interface CoursePageCreateInput {
    title: string;
    body?: string;
    expected_revision: number;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

export interface CoursePageUpdateInput {
    title?: string;
    /** A string, so the body is replaced; omit to keep it. `expected_body_hash` goes with it. */
    body?: string;
    syllabus_id?: number;
    expected_revision: number;
    /** `body_hash` from the latest read; `null` when the text has no body yet. */
    expected_body_hash?: string | null;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

export interface CoursePageDeleteInput {
    expected_revision: number;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

export interface CoursePageDeleteResult {
    deleted: boolean;
    id: number;
    content_revision: number;
    dry_run?: boolean;
}

export interface CoursePageReorderInput {
    page_ids: number[];
    expected_revision: number;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

export interface CoursePageReorderResult {
    syllabus_id: number;
    pages: CoursePageListEntry[];
    content_revision: number;
    dry_run: boolean;
}

/** The shape of an axios error's WP_Error body, as the page routes answer it. */
export interface PageApiError {
    status?: number;
    code?: string;
    message?: string;
    data?: Record<string, unknown>;
}

const coursePath = (courseId: string | number) =>
    `iarf-lms/v1/courses/${encodeURIComponent(String(courseId))}`;

const pagePath = (courseId: string | number, pageId: string | number) =>
    `${coursePath(courseId)}/pages/${encodeURIComponent(String(pageId))}`;

const unitPath = (courseId: string | number, syllabusId: string | number) =>
    `${coursePath(courseId)}/syllabus/${encodeURIComponent(String(syllabusId))}/pages`;

export const listCoursePages = (
    courseId: string | number,
    syllabusId?: number,
): Promise<CoursePageList> =>
    client
        .get<CoursePageList>(`${coursePath(courseId)}/pages`, {
            params: syllabusId ? { syllabus_id: syllabusId } : undefined,
        })
        .then((res) => res.data);

/** The working copy: what the editor loads and saves against. */
export const getCoursePageDraft = (
    courseId: string | number,
    pageId: string | number,
): Promise<CoursePage> =>
    client
        .get<CoursePage>(pagePath(courseId, pageId), { params: { view: 'working_draft' } })
        .then((res) => res.data);

export const getCoursePageSchema = (courseId: string | number): Promise<PageSchemaDocument> =>
    client.get<PageSchemaDocument>(`${coursePath(courseId)}/pages/schema`).then((res) => res.data);

export const createCoursePage = (
    courseId: string | number,
    syllabusId: string | number,
    input: CoursePageCreateInput,
): Promise<CoursePageWrite> =>
    client.post<CoursePageWrite>(unitPath(courseId, syllabusId), input).then((res) => res.data);

export const updateCoursePage = (
    courseId: string | number,
    pageId: string | number,
    input: CoursePageUpdateInput,
): Promise<CoursePageWrite> => {
    // The hash belongs to a body write: without a body the server keeps the stored one.
    // `null` is what a text with no body yet expects.
    const { expected_body_hash: expectedBodyHash, ...rest } = input;
    const payload =
        rest.body === undefined ? rest : { ...rest, expected_body_hash: expectedBodyHash ?? null };
    return client.put<CoursePageWrite>(pagePath(courseId, pageId), payload).then((res) => res.data);
};

export const deleteCoursePage = (
    courseId: string | number,
    pageId: string | number,
    input: CoursePageDeleteInput,
): Promise<CoursePageDeleteResult> =>
    client
        .delete<CoursePageDeleteResult>(pagePath(courseId, pageId), { data: input })
        .then((res) => res.data);

export const reorderCoursePages = (
    courseId: string | number,
    syllabusId: string | number,
    input: CoursePageReorderInput,
): Promise<CoursePageReorderResult> =>
    client
        .post<CoursePageReorderResult>(`${unitPath(courseId, syllabusId)}/order`, input)
        .then((res) => res.data);

/* ------------------------------------------------------------------ */
/* Translations of one text                                            */
/* ------------------------------------------------------------------ */

/** One language's row, as the list route shapes it. */
export interface PageTranslationSummary {
    language: string;
    title: string;
    status: 'draft' | 'in_review' | 'ready';
    /** The caller may send this text for review in this language. */
    can_submit: boolean;
    /** The caller may mark this text ready (and change a ready text) in this language. */
    can_approve: boolean;
    word_count: number;
    reading_minutes: number;
    /** The source moved on since `source_body_hash`; reported, never refused. */
    stale: boolean;
    source_body_hash: string;
    updated_at: string | null;
    updated_by: number;
}

/** The current source text, under `source`. */
export interface PageTranslationSource {
    title: string;
    body: string;
    body_hash: string;
}

/** `GET /courses/{id}/pages/{page_id}/translations`: the rows beside the source hash. */
export interface PageTranslationList {
    page_id: number;
    source: { title: string; body_hash: string };
    translations: PageTranslationSummary[];
}

/** One translation, with its body and the source text it was made from. */
export interface PageTranslation extends PageTranslationSummary {
    body: string;
    body_hash: string;
    outline: CourseTextOutlineEntry[];
    source: PageTranslationSource;
}

/** A save result: the row after the write, plus what the write did. */
export interface PageTranslationWrite extends PageTranslation {
    content_revision: number;
    removed: CoursePageRemovedEntry[];
    checks: PageCheck[];
    dry_run: boolean;
}

/** A translation write, exactly as the route takes it. */
export interface PageTranslationWriteInput {
    title?: string;
    body?: string;
    /** The translation's current body_hash; null while it has no body yet (a title-only row counts as empty). */
    expected_body_hash?: string | null;
    /** The source page body_hash this translation was made from. */
    source_body_hash?: string;
    expected_revision: number;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

export interface PageTranslationStatusInput {
    /**
     * `ready` needs approve rights for this language (otherwise 403
     * `page_translation_approval_required`) and a non-empty body (an empty
     * translation answers 422 `page_translation_empty`); `in_review` needs
     * submit rights; back to `draft` is approvers always, submitters only
     * from `in_review`.
     */
    status: 'draft' | 'in_review' | 'ready';
    expected_revision: number;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

export interface PageTranslationDeleteResult {
    deleted: boolean;
    page_id: number;
    language: string;
    content_revision: number;
    dry_run?: boolean;
}

const pageTranslationsPath = (courseId: string | number, pageId: string | number) =>
    `${pagePath(courseId, pageId)}/translations`;

const pageTranslationPath = (
    courseId: string | number,
    pageId: string | number,
    language: string,
) => `${pageTranslationsPath(courseId, pageId)}/${encodeURIComponent(language)}`;

/** Every translation of one text. */
export const listPageTranslations = (
    courseId: string | number,
    pageId: string | number,
): Promise<PageTranslationList> =>
    client.get<PageTranslationList>(pageTranslationsPath(courseId, pageId)).then((res) => res.data);

/** One language's translation; a missing row is 404 `page_translation_not_found`. */
export const getPageTranslation = (
    courseId: string | number,
    pageId: string | number,
    language: string,
): Promise<PageTranslation> =>
    client
        .get<PageTranslation>(pageTranslationPath(courseId, pageId, language))
        .then((res) => res.data);

/** Create or save one translation. A save by someone without approve rights sends a ready translation back to `in_review` (a `translation_sent_for_review` check in the response); an approver's save keeps the status. */
export const savePageTranslation = (
    courseId: string | number,
    pageId: string | number,
    language: string,
    input: PageTranslationWriteInput,
): Promise<PageTranslationWrite> =>
    client
        .put<PageTranslationWrite>(pageTranslationPath(courseId, pageId, language), input)
        .then((res) => res.data);

/** Move one translation between draft, in_review and ready. */
export const setPageTranslationStatus = (
    courseId: string | number,
    pageId: string | number,
    language: string,
    input: PageTranslationStatusInput,
): Promise<PageTranslationWrite> =>
    client
        .post<PageTranslationWrite>(
            `${pageTranslationPath(courseId, pageId, language)}/status`,
            input,
        )
        .then((res) => res.data);

/** Delete one translation; published versions stay. */
export const deletePageTranslation = (
    courseId: string | number,
    pageId: string | number,
    language: string,
    input: CoursePageDeleteInput,
): Promise<PageTranslationDeleteResult> =>
    client
        .delete<PageTranslationDeleteResult>(pageTranslationPath(courseId, pageId, language), {
            data: input,
        })
        .then((res) => res.data);

/** A page route's WP_Error, or null for anything that is not an axios error. */
/**
 * Figures (lessons plan P6). An image or SVG diagram for a text is uploaded in three steps: a
 * ticket for the course text (`language` for a translation's own figure), the bytes PUT to the
 * ticket's address with its headers, and the completion, which makes it a figure this course
 * holds. The editor inserts the figure itself, so it never passes `place`; the MCP action does.
 * The receipt's preview addresses are signed for the uploader and expire: they are for showing
 * the image in the editor, never for storing.
 */
export const FIGURE_FILE_TYPES = [
    'image/jpeg',
    'image/png',
    'image/gif',
    'image/webp',
    'image/avif',
    'image/svg+xml',
] as const;
export type FigureFileType = (typeof FIGURE_FILE_TYPES)[number];
export type FigureWidth = 'text' | 'wide' | 'small';

export interface FigureUploadStartInput {
    file_name: string;
    file_type: FigureFileType;
    file_size: number;
    idempotency_key: string;
    checksum_sha256?: string;
    language?: string | null;
}

export interface FigureUploadTicket {
    upload_id: string;
    upload_url: string;
    method: 'PUT';
    headers: Record<string, string>;
    expires_at: string | number;
}

export interface FigureUploadReceipt {
    attachment_id: number;
    media_kind: 'image' | 'diagram';
    width: number | null;
    height: number | null;
    preview: { src: string; full_src: string };
    placed: null | {
        language: string | null;
        page_id: number;
        content_revision: number;
        body_hash: string;
    };
}

const figureUploadsPath = (courseId: string | number, pageId: number) =>
    `${pagePath(courseId, pageId)}/figures/uploads`;

export const startFigureUpload = (
    courseId: string | number,
    pageId: number,
    input: FigureUploadStartInput,
): Promise<FigureUploadTicket> =>
    client
        .post<FigureUploadTicket>(figureUploadsPath(courseId, pageId), input)
        .then((res) => res.data);

/** The bytes go to the ticket's own address: its token is the authority, not the session. */
export const putFigureBytes = async (
    ticket: FigureUploadTicket,
    file: Blob,
    progress?: (percent: number) => void,
): Promise<void> => {
    await axios.put(ticket.upload_url, file, {
        headers: ticket.headers,
        onUploadProgress: (event) => {
            if (progress && event.total) progress(Math.round((event.loaded * 100) / event.total));
        },
    });
};

export const completeFigureUpload = (
    courseId: string | number,
    pageId: number,
    uploadId: string,
): Promise<FigureUploadReceipt> =>
    client
        .post<FigureUploadReceipt>(`${figureUploadsPath(courseId, pageId)}/complete`, {
            upload_id: uploadId,
        })
        .then((res) => res.data);

export const pageApiError = (error: unknown): PageApiError | null => {
    if (!axios.isAxiosError(error)) return null;
    const status = error.response?.status;
    const payload: unknown = error.response?.data;
    if (!payload || typeof payload !== 'object') {
        return status === undefined ? null : { status };
    }
    const body = payload as { code?: unknown; message?: unknown; data?: unknown };
    return {
        ...(status === undefined ? {} : { status }),
        ...(typeof body.code === 'string' ? { code: body.code } : {}),
        ...(typeof body.message === 'string' ? { message: body.message } : {}),
        ...(body.data && typeof body.data === 'object'
            ? { data: body.data as Record<string, unknown> }
            : {}),
    };
};
