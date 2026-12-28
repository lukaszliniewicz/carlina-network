import { z } from 'zod';
import type {
    CourseContributor,
    CourseMediaUploadContext,
    CourseMediaUploadResponse,
} from '@/types';

import type { CourseCreateResponse } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
// The same roles as IARF_LMS_Contributor_Service::public_roles(): a role missing here keeps a course from being saved.
export const PUBLIC_COURSE_CONTRIBUTOR_ROLES = [
    'instructor',
    'speaker',
    'host',
    'assistant',
    'leader',
    'facilitator',
    'moderator',
    'guest',
    'author',
    'editor',
    'translator',
    'translation_editor',
    'compiler',
    'contributor',
    'corporate_author',
    'illustrator',
] as const satisfies ReadonlyArray<Exclude<CourseContributor['role'], 'organiser'>>;

const optionalFormNumber = z.coerce.number<number>().optional();

const contributorSchema = z.object({
    library_author_id: z.coerce.number<number>().min(1),
    role: z.enum(PUBLIC_COURSE_CONTRIBUTOR_ROLES),
    name: z.string().optional(),
    photo_url: z.string().optional(),
    author_type: z.string().optional(),
    entity_type: z.string().optional(),
    network_user_id: optionalFormNumber,
    display_name: z.string().optional(),
    sort_order: optionalFormNumber,
    grant_access: z.boolean().optional(),
    receive_notifications: z.boolean().optional(),
});

const organiserSchema = contributorSchema.extend({
    role: z.literal('organiser'),
});

export const courseBasicSchema = z.object({
    title: z.string().min(1, { error: () => __('Title is required', 'iarf-network') }),
    description: z.string().optional(),
    type: z.enum(['live', 'cohort', 'self-paced', 'webinar', 'series', 'event']),
    status: z.enum(['draft', 'published', 'archived']),
    image_url: z.string().optional(),
    cover_mode: z.enum(['fixed', 'schedule']).optional(),
    header_layout: z.enum(['immersive', 'split']).optional(),
    header_image_fit: z.enum(['contain', 'cover']).optional(),
    image_position: z
        .object({ x: z.number().min(0).max(100), y: z.number().min(0).max(100) })
        .optional(),
    image_attachment_id: optionalFormNumber,
    image_thumbnail_path: z.string().optional(),
    catalogue_image_url: z.string().optional(),
    catalogue_image_position: z
        .object({ x: z.number().min(0).max(100), y: z.number().min(0).max(100) })
        .optional(),
    catalogue_image_attachment_id: optionalFormNumber,
    catalogue_image_thumbnail_path: z.string().optional(),
    access_mode: z.enum(['enrollment', 'members', 'public']),
    show_in_library: z.boolean().optional(),
    public_preview: z.boolean().optional(),
    units_open: z.enum(['all', 'in_order', 'dated']).optional(),
    is_completed: z.boolean().optional(),
    max_enrollment: z.coerce.number<number>().min(0).optional(),
    notify_participants: z.boolean().optional(),
    enable_reminders: z.boolean().optional(),
    hour_before_reminder: z.boolean().optional(),
    recording_plan: z.enum(['unspecified', 'planned', 'not_planned']).optional(),
    timezone: z.string().min(1, { error: () => __('Timezone is required', 'iarf-network') }),
    source_language: z
        .string()
        .min(1, { error: () => __('Source language is required', 'iarf-network') }),
    manager_user_id: optionalFormNumber,
    // Deprecated compatibility fields remain writable for one migration cycle.
    instructor_id: z.union([z.coerce.number<number>(), z.string()]).optional(),
    instructor_name_override: z.string().optional(),
    instructor_bio_override: z.string().optional(),
    instructor_image_override: z.string().optional(),
    instructor_image_attachment_id: optionalFormNumber,
    instructor_photo_path: z.string().optional(),
    contributors: z.array(contributorSchema),
    organisers: z.array(organiserSchema),
});

export type CourseBasicFormValues = z.output<typeof courseBasicSchema>;
export type CourseContributorFormValue = CourseBasicFormValues['contributors'][number];
export type CourseOrganiserFormValue = CourseBasicFormValues['organisers'][number];

export interface CourseManagerSummary {
    id: number;
    name?: string;
    avatar?: string;
}

export interface CourseMaterialFormValue {
    _client_key?: string;
    fieldId?: string;
    id?: number | null;
    library_item_id?: number;
    title?: string;
    description?: string;
    url?: string;
    context?: string;
    library_sync_mode?: 'owned' | 'linked';
    document_options?: import('../../utils/resourceDocumentTranslations').ResourceDocumentOption[];
    reading_starts?: import('../../utils/courseResourcesApi').ResourceReadingStart[];
}

export interface CourseSessionContributorFormValue {
    library_author_id: number;
    role: Exclude<CourseContributor['role'], 'organiser'>;
    display_name?: string;
    name?: string;
    photo_url?: string;
    sort_order?: number;
}

export interface CourseSessionFormValue {
    id?: number | null;
    recording_plan?: 'inherit' | 'planned' | 'not_planned';
    title?: string;
    image_attachment_id?: number;
    image_url?: string;
    image_position?: { x: number; y: number };
    image_fit?: 'contain' | 'cover' | null;
    header_layout?: 'immersive' | 'split' | null;
    description?: string;
    start_time?: string;
    duration?: number | string;
    generate_zoom?: boolean;
    zoom_meeting_id?: string | number;
    manual_zoom_url?: string;
    manual_zoom_passcode?: string;
    publish_to_calendar?: boolean;
    notify_changes?: boolean;
    calendar_event_id?: number | string;
    library_sync_mode?: 'owned' | 'linked';
    contributors?: CourseSessionContributorFormValue[];
    attachments?: CourseMaterialFormValue[];
}

export type CourseOccurrenceFormItem = Omit<
    CourseSessionFormValue,
    'image_attachment_id' | 'image_url' | 'image_position' | 'image_fit' | 'header_layout'
>;

export interface CourseSyllabusFormItem extends CourseSessionFormValue {
    /** The outline's key for this unit: `id:<n>` once saved. Never sent to the server. */
    outline_key?: string;
    is_repeated?: boolean;
    occurrences?: CourseOccurrenceFormItem[];
}

export interface CourseSyllabusFormValues {
    items: CourseSyllabusFormItem[];
    course_materials: CourseMaterialFormValue[];
}

export interface CourseDirectUploadInput {
    file: File;
    isVideo: boolean;
    entityType: CourseMediaUploadContext['entity_type'];
    entityId: number;
    role?: CourseMediaUploadContext['role'];
    language?: string;
    timelineGroup?: string;
    trackId?: number;
    announceOnPublish?: boolean;
    youtubeTitle?: string;
    youtubeDescription?: string;
    /** Also upload a video to YouTube. False when the site is known to have no YouTube upload connection. */
    publishToYoutube?: boolean;
}

export type CourseDirectUploadResult = CourseMediaUploadResponse;

export interface CourseUploadState {
    gdrive: number;
    youtube: number;
}

export type RemoveTypedCourseMedia = (
    entityId: number,
    trackId: number,
    label: 'recording',
) => Promise<boolean>;

export type MaterialFieldPath = 'course_materials' | `items.${number}.attachments`;

export type CourseMediaAdoptionContext = Omit<CourseMediaUploadContext, 'expected_revision'>;

export interface CourseMediaAdoptionTarget
    extends CourseMediaAdoptionContext, Pick<CourseMediaUploadContext, 'expected_revision'> {
    targetLabel: string;
}

export interface CourseWizardProps {
    initialStep?: 1 | 2 | 3 | 4;
    minimumRevision?: number;
    onEmbeddedStepChange?: (step: 1 | 2 | 3 | 4) => void;
    onRevision?: (revision: number) => void;
    onCreated?: (course: CourseCreateResponse) => void;
    onDirtyChange?: (dirty: boolean) => void;
    /** Whether a file is being sent: the page that holds the editor then asks once, for both. */
    onUploadingChange?: (uploading: boolean) => void;
}

export type CourseWizardPageProps = Required<
    Pick<CourseWizardProps, 'initialStep' | 'minimumRevision'>
> &
    Omit<CourseWizardProps, 'initialStep' | 'minimumRevision'>;
