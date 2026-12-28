import {
    getCourseTranslationWorkspace,
    updateCourseLocalization,
    updateCourseTranslationSource,
} from '@/api';
import type { CourseLocalizationEntityType } from '@/types';
import type { Text } from './translationDraft';

export type DraftKind = 'sources' | 'targets';
type Item = {
    courseId: number;
    entity: { type: CourseLocalizationEntityType; id: number };
    language: string;
};

/**
 * One item as the server holds it now, with the course revision of that reading. A write made
 * with this revision can only succeed while what was read is still what is stored.
 */
export async function readItem({ courseId, entity, language }: Item) {
    const response = await getCourseTranslationWorkspace(courseId, language, {
        entity_type: entity.type,
        entity_id: entity.id,
    });
    const unit = response.units?.[0];
    if (!unit) throw new Error('translation_unit_missing');
    return {
        revision: Number(response.content_revision),
        sourceHash: unit.source_hash,
        sources: {
            title: unit.source.title,
            description: unit.source.description,
            reviewNotes: '',
        } satisfies Text,
        targets: {
            title: unit.target.title,
            description: unit.target.description,
            reviewNotes: unit.target.review_notes ?? '',
        } satisfies Text,
    };
}

/** Saves one draft against `revision`; answers with what the server then holds. */
export async function writeDraft(
    kind: DraftKind,
    { courseId, entity, language }: Item,
    text: Text,
    revision: number,
    sourceHash: string,
) {
    if (kind === 'targets') {
        const response = await updateCourseLocalization(
            courseId,
            entity.type,
            entity.id,
            language,
            {
                title: text.title,
                description: text.description,
                source_hash: sourceHash,
                expected_revision: revision,
                provenance: 'manual',
                review_notes: text.reviewNotes,
            },
        );
        return {
            held: {
                title: response.localization?.title ?? text.title,
                description: response.localization?.description ?? text.description,
                reviewNotes: response.localization?.review_notes ?? text.reviewNotes,
            },
            revision: Number(response.content_revision || response.revision || 0),
            sourceHash: undefined,
            status: response.localization?.status ?? null,
            localRevision: response.localization?.revision ?? null,
        };
    }
    const response = await updateCourseTranslationSource(courseId, entity.type, entity.id, {
        title: text.title,
        description: text.description,
        expected_revision: revision,
    });
    return {
        held: {
            title: response.title,
            description: response.description,
            reviewNotes: text.reviewNotes,
        },
        revision: response.content_revision,
        sourceHash: response.source_hash,
        status: null,
        localRevision: null,
    };
}
