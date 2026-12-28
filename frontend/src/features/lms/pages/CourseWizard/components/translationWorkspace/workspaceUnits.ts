import { getCourseTranslationWorkspace } from '@/api';
import type { CourseLocalization, CourseTranslationWorkspaceUnit } from '@/types';

/** Whether rendered course text has any visible words, for the completion count. */
const localizedTextPresent = (value: string) =>
    value
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&quot;/gi, '"')
        .replace(/&#0?39;/g, "'")
        .trim() !== '';

/** Every unit of the joined workspace read, page by page (100 at a time). */
export const fetchAllTranslationWorkspaceUnits = async (courseId: number, language: string) => {
    const units: CourseTranslationWorkspaceUnit[] = [];
    let contentRevision = 0;
    let page = 1;
    for (;;) {
        const response = await getCourseTranslationWorkspace(courseId, language, {
            page,
            per_page: 100,
        });
        contentRevision = response.content_revision;
        units.push(...(response.units || []));
        if (!response.total_pages || page >= response.total_pages) break;
        page += 1;
    }
    return { units, content_revision: contentRevision };
};

export const workspaceUnitToLocalization = (
    unit: CourseTranslationWorkspaceUnit,
    language: string,
): CourseLocalization => ({
    entity_type: unit.entity_type,
    entity_id: unit.entity_id,
    language,
    language_code: language,
    title: unit.target.title,
    description: unit.target.description,
    status: unit.target.status === 'missing' ? 'draft' : unit.target.status,
    workflow_status: unit.target.status === 'missing' ? 'draft' : unit.target.status,
    is_stale: unit.target.is_stale,
    source_hash: unit.source_hash,
    revision: unit.target.revision,
    review_notes: unit.target.review_notes,
    provenance:
        unit.target.provenance === 'manual' ||
        unit.target.provenance === 'mcp' ||
        unit.target.provenance === 'import'
            ? unit.target.provenance
            : undefined,
    translator_user_id: unit.target.translator_user_id,
    reviewer_user_id: unit.target.reviewer_user_id,
    translator_name: unit.target.translator_name ?? null,
    reviewer_name: unit.target.reviewer_name ?? null,
    reviewed_via: unit.target.reviewed_via ?? null,
    updated_at: unit.target.updated_at ?? null,
    reviewed_at: unit.target.reviewed_at ?? null,
    published_at: unit.target.published_at ?? null,
});

/**
 * A non-manager's own progress over the units they may read: empty sources
 * skipped, and an item counts as reviewed once it has been handed in
 * (in review, approved or published). Never presented as the course figure.
 */
export const workspaceOwnProgress = (units: CourseTranslationWorkspaceUnit[]) => {
    let total = 0;
    let reviewed = 0;
    for (const unit of units) {
        if (
            !localizedTextPresent(unit.source.title) &&
            !localizedTextPresent(unit.source.description)
        )
            continue;
        total += 1;
        if (
            unit.target.exists &&
            (unit.target.status === 'in_review' ||
                unit.target.status === 'approved' ||
                unit.target.status === 'published')
        )
            reviewed += 1;
    }
    return { reviewed, total };
};
