import type {
    CourseSyllabusAttachmentWriteInput,
    CourseSyllabusItemWriteInput,
    CourseSyllabusReplacementInput,
    CourseWriteInput,
} from '@/api';
import type {
    CourseBasicFormValues,
    CourseMaterialFormValue,
    CourseSyllabusFormItem,
    CourseSyllabusFormValues,
} from './courseWizardTypes';
import { inputToUTC } from '@/shared/utils/timezone';
import { normalizeDocumentOptions } from '../../utils/resourceDocumentTranslations';
import { readingStartInput, type ResourceReadingStart } from '../../utils/courseResources';

const nonNegativeInteger = (value: unknown): number => {
    const number = Number(value || 0);
    return Number.isFinite(number) && number > 0 ? Math.trunc(number) : 0;
};

/**
 * Whether a stored session or time slot is listed on the calendar: it already has an event, or its
 * flag is on. The course response sends both as strings ("0", "1"), and "0" is truthy in JavaScript.
 */
export const storedCalendarListing = (
    row: { calendar_event_id?: unknown; publish_to_calendar?: unknown } | null | undefined,
): boolean => {
    const flag = row?.publish_to_calendar;
    return (
        nonNegativeInteger(row?.calendar_event_id) > 0 ||
        flag === true ||
        flag === 1 ||
        flag === '1'
    );
};

export const normalizeAttachmentForWrite = (
    attachment: CourseMaterialFormValue,
): CourseSyllabusAttachmentWriteInput => {
    const id = nonNegativeInteger(attachment?.id);
    return {
        ...(id ? { id } : {}),
        library_item_id: nonNegativeInteger(attachment?.library_item_id),
        library_sync_mode: attachment?.library_sync_mode === 'linked' ? 'linked' : 'owned',
        url: String(attachment?.url || ''),
        title: String(attachment?.title || ''),
        description: String(attachment?.description || ''),
        document_options: normalizeDocumentOptions(attachment?.document_options),
        ...(attachment.reading_starts
            ? { reading_starts: attachment.reading_starts.map(readingStartInput) }
            : {}),
    };
};

export const normalizeSyllabusItemForWrite = (
    item: CourseSyllabusFormItem,
    timezone: string,
    isOccurrence = false,
): CourseSyllabusItemWriteInput => {
    const id = nonNegativeInteger(item?.id);
    const normalized: CourseSyllabusItemWriteInput = {
        recording_plan: item.recording_plan || 'inherit',
        title: String(item?.title || '').trim(),
        description: String(item?.description || ''),
        start_time: inputToUTC(item?.start_time, timezone) || null,
        duration: Math.max(1, nonNegativeInteger(item?.duration) || 60),
        generate_zoom: Boolean(item?.generate_zoom),
        zoom_meeting_id: String(item?.zoom_meeting_id || ''),
        // A meeting created on save takes the place of a pasted one, and the server refuses both.
        manual_zoom_url: item?.generate_zoom ? '' : String(item?.manual_zoom_url || ''),
        manual_zoom_passcode: item?.generate_zoom ? '' : String(item?.manual_zoom_passcode || ''),
        publish_to_calendar: Boolean(item?.publish_to_calendar),
        notify_changes: Boolean(item?.notify_changes),
        library_sync_mode: item?.library_sync_mode === 'linked' ? 'linked' : 'owned',
    };
    if (!isOccurrence && item.image_attachment_id !== undefined) {
        normalized.image_attachment_id = nonNegativeInteger(item.image_attachment_id);
    }
    if (!isOccurrence && item.image_position !== undefined) {
        normalized.image_position = item.image_position;
    }
    if (!isOccurrence && item.image_fit !== undefined) {
        normalized.image_fit = item.image_fit;
    }
    // A session's own header layout (868): sent as stored, null for the course's. Time slots
    // follow their session and never carry one.
    if (!isOccurrence && item.header_layout !== undefined) {
        normalized.header_layout =
            item.header_layout === 'immersive' || item.header_layout === 'split'
                ? item.header_layout
                : null;
    }
    if (id) normalized.id = id;
    if (Array.isArray(item?.attachments)) {
        normalized.attachments = item.attachments.map(normalizeAttachmentForWrite);
    }
    if (Array.isArray(item?.contributors)) {
        normalized.contributors = item.contributors.map((contributor) => ({
            library_author_id: nonNegativeInteger(contributor?.library_author_id),
            role: String(contributor?.role || 'instructor'),
            display_name: String(contributor?.display_name || ''),
        }));
    }
    if (Array.isArray(item?.occurrences)) {
        // Only a repeated session sends its times: one that is not repeated sends none, even if
        // the form still holds some.
        const sendsTimes = isOccurrence || Boolean(item.is_repeated);
        normalized.occurrences = sendsTimes
            ? item.occurrences.map((occurrence) =>
                  normalizeSyllabusItemForWrite(occurrence, timezone, true),
              )
            : [];
    }
    return normalized;
};

export const prepareDraftCoursePayload = (
    data: CourseBasicFormValues,
): CourseWriteInput & { title: string } => {
    const payload: CourseWriteInput & { title: string } = { ...data };
    // `published` represents the last promoted revision. Draft edits must not
    // attempt to republish through the ordinary course update route.
    if (payload.status === 'published') delete payload.status;
    return payload;
};

export interface ResourceCreateDraft {
    title: string;
    description: string;
    syllabusId: number;
    expectedRevision: number;
    idempotencyKey: string;
    source: 'upload' | 'library' | 'link';
    libraryItemId: number;
    versionId: number;
    privateCopy: boolean;
    url: string;
    readingStart: ResourceReadingStart | null;
}

/** The body of one resource create. Each source sends only the fields its route accepts for it. */
export const resourceCreatePayload = (draft: ResourceCreateDraft): Record<string, unknown> => {
    const fromLibrary = draft.source === 'library' && !draft.privateCopy;
    return {
        title: draft.title,
        description: draft.description,
        syllabus_id: draft.syllabusId,
        expected_revision: draft.expectedRevision,
        idempotency_key: draft.idempotencyKey,
        library_item_id: fromLibrary ? draft.libraryItemId : 0,
        library_sync_mode: fromLibrary ? 'linked' : 'owned',
        ...(draft.source === 'library' ? { library_version_id: draft.versionId } : {}),
        ...(draft.privateCopy ? { private_library_item_id: draft.libraryItemId } : {}),
        ...(draft.source === 'link' ? { url: draft.url } : {}),
        ...(draft.readingStart ? { reading_starts: [readingStartInput(draft.readingStart)] } : {}),
    };
};

/** The plan save body: every session, occurrence and material of the form, as the write contract takes them. */
export const syllabusReplacementPayload = (
    values: CourseSyllabusFormValues,
    timezone: string,
): CourseSyllabusReplacementInput => ({
    items: values.items.map((item) => normalizeSyllabusItemForWrite(item, timezone)),
    course_materials: values.course_materials.map(normalizeAttachmentForWrite),
});
