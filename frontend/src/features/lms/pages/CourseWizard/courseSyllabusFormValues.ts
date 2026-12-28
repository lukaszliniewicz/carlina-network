import type { Course } from '@/types';
import { normalizeCoverPosition } from '@/shared/media/coverPosition';
import { formatForInput } from '@/shared/utils/timezone';
import {
    cloneDocumentOptions,
    normalizeDocumentOptions,
} from '../../utils/resourceDocumentTranslations';
import { editableMaterialUrl } from './courseEditorMedia';
import { storedCalendarListing } from './courseAuthoringPayloads';
import type {
    CourseMaterialFormValue,
    CourseOccurrenceFormItem,
    CourseSyllabusFormItem,
    CourseSyllabusFormValues,
} from './courseWizardTypes';

/**
 * The plan form as the editor builds it from a course read: sessions, their occurrences
 * and materials, and the course materials. The save sends what this returns through
 * `syllabusReplacementPayload`, so a field the form holds but the server refuses must be
 * left out there, not here.
 */
export function syllabusFormValuesFromCourse(course: Course): CourseSyllabusFormValues {
    const items: CourseSyllabusFormItem[] =
        course.syllabus?.map((s) => ({
            id: s.id,
            outline_key: `id:${s.id}`,
            recording_plan: s.recording_plan || 'inherit',
            title: s.title,
            image_attachment_id: Number(s.image_attachment_id || 0),
            image_url: s.image_url || '',
            image_position: normalizeCoverPosition(s.image_position),
            image_fit: s.image_fit ?? null,
            header_layout: s.header_layout ?? null,
            description: s.description,

            library_sync_mode: s.library_sync_mode || 'owned',

            start_time:
                s.start_time || s.start_date
                    ? formatForInput(s.start_time || s.start_date, course.timezone)
                    : '',
            duration: s.duration_minutes || 60,
            generate_zoom: !!s.zoom_meeting_id,
            zoom_meeting_id: s.zoom_meeting_id || '',
            manual_zoom_url: !s.zoom_meeting_id ? s.zoom_join_url || '' : '',
            manual_zoom_passcode: !s.zoom_meeting_id ? s.zoom_passcode || '' : '',
            publish_to_calendar: storedCalendarListing(s),

            contributors: (s.contributors || []).map((contributor) => ({
                library_author_id: Number(contributor.library_author_id),
                role: contributor.role === 'organiser' ? 'instructor' : contributor.role,
                display_name: contributor.display_name || '',
                name: contributor.name,
                photo_url: contributor.photo_url,
            })),
            is_repeated: s.occurrences && s.occurrences.length > 0,
            attachments:
                s.attachments?.map((a) => ({
                    id: Number(a.id || 0) || undefined,
                    library_item_id: Number(a.library_item_id || 0),
                    url: editableMaterialUrl(a),
                    context: a.context,
                    title: a.title,
                    description: a.description,

                    library_sync_mode: a.library_sync_mode || 'owned',
                    document_options: normalizeDocumentOptions(a.document_options),
                    reading_starts: a.reading_starts || [],
                })) || [],
            occurrences:
                s.occurrences?.map((o) => ({
                    id: o.id,
                    recording_plan: o.recording_plan || 'inherit',
                    title: o.title,
                    description: o.description || '',
                    start_time:
                        o.start_time || o.start_date
                            ? formatForInput(o.start_time || o.start_date, course.timezone)
                            : '',
                    duration: o.duration_minutes || 60,
                    generate_zoom: Boolean(o.generate_zoom || o.zoom_meeting_id),
                    zoom_meeting_id: o.zoom_meeting_id || '',
                    manual_zoom_url: !o.zoom_meeting_id
                        ? o.manual_zoom_url || o.zoom_join_url || ''
                        : '',
                    manual_zoom_passcode: !o.zoom_meeting_id
                        ? o.manual_zoom_passcode || o.zoom_passcode || ''
                        : '',
                    publish_to_calendar: storedCalendarListing(o),
                    notify_changes: Boolean(o.notify_changes),

                    library_sync_mode: o.library_sync_mode || 'owned',

                    attachments:
                        o.attachments?.map((a) => ({
                            id: Number(a.id || 0) || undefined,
                            library_item_id: Number(a.library_item_id || 0),
                            url: editableMaterialUrl(a),
                            context: a.context,
                            title: a.title || '',
                            description: a.description || '',

                            library_sync_mode: a.library_sync_mode || 'owned',
                            document_options: normalizeDocumentOptions(a.document_options),
                            reading_starts: a.reading_starts || [],
                        })) || [],
                    contributors: (o.contributors || []).map((contributor) => ({
                        library_author_id: Number(contributor.library_author_id),
                        role: contributor.role === 'organiser' ? 'instructor' : contributor.role,
                        display_name: contributor.display_name || '',
                        name: contributor.name,
                        photo_url: contributor.photo_url,
                    })),
                })) || [],
        })) || [];
    const course_materials =
        course.course_materials?.map((a) => ({
            id: Number(a.id || 0) || undefined,
            library_item_id: Number(a.library_item_id || 0),
            url: editableMaterialUrl(a),
            context: a.context,
            title: a.title,
            description: a.description,

            library_sync_mode: a.library_sync_mode || 'owned',
            document_options: normalizeDocumentOptions(a.document_options),
            reading_starts: a.reading_starts || [],
        })) || [];
    return { items, course_materials };
}

/**
 * A copy of a session and its occurrences for the form. A linked material keeps its Library
 * reference. An owned material keeps only an address of its own, and an uploaded file has none
 * on the form: its delivery address is blanked on load, and the server cannot copy the file to a
 * new row. Such a material is left out and counted in `omitted`.
 */
export function duplicateSyllabusItem(
    source: CourseSyllabusFormItem,
    outlineKey: string,
): { item: CourseSyllabusFormItem; omitted: number } {
    let omitted = 0;
    let copiedMaterials = 0;
    // A copied material is shown by its own key while its title or link is typed in; without one,
    // the row would be shown again, and its field would lose the cursor, after each letter.
    const withClientKeys = (attachments: CourseMaterialFormValue[]): CourseMaterialFormValue[] =>
        attachments.map((attachment) => ({
            ...attachment,
            _client_key: `${outlineKey}:material:${(copiedMaterials += 1)}`,
        }));
    const duplicateAttachments = (
        attachments: CourseMaterialFormValue[] | undefined,
    ): CourseMaterialFormValue[] =>
        (attachments ?? []).flatMap((attachment): CourseMaterialFormValue[] => {
            const preservedOptions = cloneDocumentOptions(attachment?.document_options) ?? [];
            if (attachment?.library_sync_mode === 'linked') {
                return [{ ...attachment, id: null, document_options: preservedOptions }];
            }
            if (!attachment?.url) {
                omitted += 1;
                return [];
            }
            return [
                {
                    ...attachment,
                    id: null,
                    library_item_id: 0,
                    library_sync_mode: 'owned',
                    document_options: preservedOptions,
                },
            ];
        });
    const item: CourseSyllabusFormItem = {
        ...source,
        id: null,
        outline_key: outlineKey,
        title: `${source.title} (Copy)`,
        generate_zoom: false,
        publish_to_calendar: false,
        zoom_meeting_id: '',
        calendar_event_id: '',
        library_sync_mode: 'owned',
        occurrences:
            source.occurrences?.map((occurrence): CourseOccurrenceFormItem => ({
                ...occurrence,
                id: null,
                generate_zoom: false,
                publish_to_calendar: false,
                zoom_meeting_id: '',
                calendar_event_id: '',
                attachments: withClientKeys(duplicateAttachments(occurrence.attachments)),
            })) || [],
        attachments: withClientKeys(duplicateAttachments(source.attachments)),
    };
    return { item, omitted };
}
