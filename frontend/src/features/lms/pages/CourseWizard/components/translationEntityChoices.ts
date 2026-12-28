import type { Course, CourseContributor, CourseLocalizationEntityType } from '@/types';
import { __ } from '@/shared/i18n/wordpress';

export type TranslationEntityChoice = {
    key: string;
    type: CourseLocalizationEntityType;
    id: number;
    title: string;
    description: string;
    depth: number;
    kind: string;
    downloadUrl?: string;
    startTime?: string;
    endTime?: string;
    duration?: number;
    timezone?: string;
    contributors?: CourseContributor[];
    libraryItemId?: number;
    librarySyncMode?: string;
};

const entityContributors = (entity: {
    contributors?: CourseContributor[];
    organisers?: CourseContributor[];
}) => [
    ...(Array.isArray(entity?.contributors) ? entity.contributors : []),
    ...(Array.isArray(entity?.organisers) ? entity.organisers : []),
];
export const buildTranslationEntityChoices = (course: Course): TranslationEntityChoice[] => {
    const choices: TranslationEntityChoice[] = [
        {
            key: `course:${course.id}`,
            type: 'course',
            id: Number(course.id),
            title: course.title,
            description: course.description || '',
            depth: 0,
            kind: __('Course overview', 'iarf-network'),
            timezone: course.timezone || '',
            contributors: entityContributors(course),
            libraryItemId: Number(course.library_item_id || 0),
            librarySyncMode: course.library_sync_mode || '',
        },
    ];
    (course.course_materials || []).forEach((material) =>
        choices.push({
            key: `attachment:${material.id}`,
            type: 'attachment',
            id: Number(material.id),
            title:
                material.title ||
                material.original_filename ||
                __('Course material', 'iarf-network'),
            description: material.description || '',
            depth: 1,
            kind: __('Course material', 'iarf-network'),
            downloadUrl: material.download_url || '',
            contributors: entityContributors(material),
            libraryItemId: Number(material.library_item_id || 0),
            librarySyncMode: material.library_sync_mode || '',
        }),
    );
    (course.syllabus || []).forEach((session) => {
        choices.push({
            key: `syllabus:${session.id}`,
            type: 'syllabus',
            id: Number(session.id),
            title: session.title || __('Untitled session', 'iarf-network'),
            description: session.description || '',
            depth: 0,
            kind: session.occurrences?.length
                ? __('Session series', 'iarf-network')
                : __('Session', 'iarf-network'),
            startTime: session.start_time || session.start_date || '',
            endTime: session.end_time || '',
            duration: Number(session.duration || 0),
            timezone: course.timezone || '',
            contributors: entityContributors(session),
            libraryItemId: Number(session.library_item_id || 0),
            librarySyncMode: session.library_sync_mode || '',
        });
        (session.occurrences || []).forEach((occurrence) => {
            choices.push({
                key: `syllabus:${occurrence.id}`,
                type: 'syllabus',
                id: Number(occurrence.id),
                title:
                    occurrence.title || session.title || __('Untitled occurrence', 'iarf-network'),
                description: occurrence.description || '',
                depth: 1,
                kind: __('Occurrence', 'iarf-network'),
                startTime: occurrence.start_time || occurrence.start_date || '',
                endTime: occurrence.end_time || '',
                duration: Number(occurrence.duration || 0),
                timezone: course.timezone || '',
                contributors: entityContributors(occurrence),
                libraryItemId: Number(occurrence.library_item_id || 0),
                librarySyncMode: occurrence.library_sync_mode || '',
            });
            (occurrence.attachments || []).forEach((material) =>
                choices.push({
                    key: `attachment:${material.id}`,
                    type: 'attachment',
                    id: Number(material.id),
                    title:
                        material.title ||
                        material.original_filename ||
                        __('Occurrence material', 'iarf-network'),
                    description: material.description || '',
                    depth: 2,
                    kind: __('Occurrence material', 'iarf-network'),
                    downloadUrl: material.download_url || '',
                    contributors: entityContributors(material),
                    libraryItemId: Number(material.library_item_id || 0),
                    librarySyncMode: material.library_sync_mode || '',
                }),
            );
        });
        (session.attachments || []).forEach((material) =>
            choices.push({
                key: `attachment:${material.id}`,
                type: 'attachment',
                id: Number(material.id),
                title:
                    material.title ||
                    material.original_filename ||
                    __('Session material', 'iarf-network'),
                description: material.description || '',
                depth: 1,
                kind: __('Session material', 'iarf-network'),
                downloadUrl: material.download_url || '',
                contributors: entityContributors(material),
                libraryItemId: Number(material.library_item_id || 0),
                librarySyncMode: material.library_sync_mode || '',
            }),
        );
    });
    return choices.filter((choice) => choice.id > 0);
};

/**
 * What a translator may work on: the items their own read holds, the texts of those sessions,
 * and the course's section headings only when the course itself is theirs.
 */
export const readableChoices = <Row extends { syllabusId: number }>(
    course: Course,
    entities: TranslationEntityChoice[],
    texts: Row[],
    readable: Set<string> | null,
) => {
    if (!readable) return { entities, texts, headings: true };
    const sessions = new Set(
        (course.syllabus || [])
            .filter((session) =>
                [session, ...(session.occurrences || [])].some((unit) =>
                    readable.has(`syllabus:${unit.id}`),
                ),
            )
            .map((session) => Number(session.id)),
    );
    return {
        entities: entities.filter((entity) => readable.has(entity.key)),
        texts: texts.filter((text) => sessions.has(text.syllabusId)),
        headings: readable.has(`course:${course.id}`),
    };
};
