/**
 * Course sections (lessons plan 6.9, P7): the heading translations of the translation
 * workspace, and the managers' structure read and save of the plan outline.
 * Routes live in `IARF_LMS_Structure_Controller`. Every write is
 * revision-guarded; errors are WP_Error payloads read with `pageApiError` (a stale course
 * revision answers 409 `course_revision_conflict`, a publication in progress 409
 * `publication_candidate_active` with `since`).
 */
import client from '../client.ts';

/** One section in one language: its source, and its translation where there is one. */
export interface SectionHeadingTranslation {
    id: number;
    source: { title: string; description: string };
    /** `null` while the section has no translation in this language. */
    title: string | null;
    description: string | null;
    status: 'draft' | 'ready' | null;
    updated_at: string | null;
}

export interface SectionTextStatus {
    page_id: number;
    status: 'draft' | 'in_review' | 'ready';
    stale: boolean;
}

export interface SectionHeadingTranslations {
    /** Each text named in the request: its status in the language. A text with no row is absent. */
    texts?: SectionTextStatus[];
    course_id: number;
    content_revision: number;
    language: string;
    /** Every section of the course, those with no units included. */
    sections: SectionHeadingTranslation[];
}

export interface SectionHeadingTranslationsWriteInput {
    /** Only the sections listed change; `title: null` removes that translation. */
    sections: Array<{
        id: number;
        title: string | null;
        description?: string;
        status?: 'draft' | 'ready';
    }>;
    expected_revision: number;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

/** One filled section of the managers' structure read: its units in course order. */
export interface CourseStructureSection {
    id: number;
    title: string;
    description: string;
    unit_ids: number[];
    /** A reorder left the section in two runs, so its heading shows twice. */
    split: boolean;
}

/** One section with no units, as the managers' structure read lists it. */
export interface CourseEmptySection {
    id: number;
    title: string;
    description: string;
}

/** The working structure block: sections, the "no live meeting" set, and the empty sections. */
export interface CourseWorkingStructure {
    sections: CourseStructureSection[];
    no_meeting: number[];
    empty_sections: CourseEmptySection[];
}

/** `GET /courses/{id}/structure`: the working sections at the revision they were read at. */
export interface CourseStructureRead {
    course_id: number;
    content_revision: number;
    structure: CourseWorkingStructure;
    /** The sections token of this read; send it back to fence the save. */
    structure_revision?: string | null;
}

/** One entry of a structure save: with `id` it updates that section, without one it creates it. */
export interface CourseStructureSectionWrite {
    id?: number;
    title: string;
    description: string;
    unit_ids: number[];
}

export interface CourseStructureSaveInput {
    /** The complete section list; a section left out is deleted with its heading translations. */
    sections: CourseStructureSectionWrite[];
    /** Replaces the whole "no live meeting" list; omit to keep it. */
    no_meeting?: number[];
    /** Release dates of units (P10): replaces the whole list; omit to keep it. */
    available_at?: Array<{ syllabus_id: number; at: string | null }>;
    expected_revision: number;
    /** The structure token the save was built on; a stale one is refused 409. */
    expected_structure_revision?: string;
    dry_run?: boolean;
    supersede_candidate?: boolean;
}

/** A check that never refuses a save: a split section, by its server id (0 for a new one). */
export interface CourseStructureCheck {
    code: string;
    section_id: number;
}

/** `PUT /courses/{id}/structure`: the structure after the save, beside what it reported. */
export interface CourseStructureSaveResponse {
    structure: CourseWorkingStructure;
    content_revision: number;
    checks: CourseStructureCheck[];
    dry_run: boolean;
    /** The sections token this save left behind. */
    structure_revision?: string | null;
}

const structurePath = (courseId: string | number) =>
    `iarf-lms/v1/courses/${encodeURIComponent(String(courseId))}/structure`;

const headingsPath = (courseId: string | number) => `${structurePath(courseId)}/translations`;

export const getSectionHeadingTranslations = (
    courseId: string | number,
    language: string,
    pageIds: readonly number[] = [],
): Promise<SectionHeadingTranslations> =>
    client
        .get<SectionHeadingTranslations>(headingsPath(courseId), {
            params: pageIds.length ? { language, page_ids: pageIds.join(',') } : { language },
        })
        .then((res) => res.data);

export const saveSectionHeadingTranslations = (
    courseId: string | number,
    language: string,
    input: SectionHeadingTranslationsWriteInput,
): Promise<SectionHeadingTranslations & { dry_run?: boolean }> =>
    client
        .put<SectionHeadingTranslations & { dry_run?: boolean }>(
            `${headingsPath(courseId)}/${encodeURIComponent(language)}`,
            input,
        )
        .then((res) => res.data);

export const getCourseStructure = (courseId: string | number): Promise<CourseStructureRead> =>
    client.get<CourseStructureRead>(structurePath(courseId)).then((res) => res.data);

export const saveCourseStructure = (
    courseId: string | number,
    input: CourseStructureSaveInput,
): Promise<CourseStructureSaveResponse> =>
    client.put<CourseStructureSaveResponse>(structurePath(courseId), input).then((res) => res.data);
