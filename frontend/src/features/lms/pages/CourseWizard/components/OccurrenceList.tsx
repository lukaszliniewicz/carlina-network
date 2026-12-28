import React, { useState } from 'react';
import { confirmDialog, toast } from '@/shared/feedback';
import {
    useFieldArray,
    Controller,
    type Control,
    type UseFormRegister,
    type UseFormSetValue,
} from 'react-hook-form';
import { useQueryClient, type UseMutationResult } from '@tanstack/react-query';
import Icon from '../../../../../shared/components/Icon';
import SessionContributorSelector from './SessionContributorSelector';
import SessionSubtitles from './SessionSubtitles';
import type {
    CourseContributorFormValue,
    CourseDirectUploadInput,
    CourseDirectUploadResult,
    CourseMaterialFormValue,
    CourseOccurrenceFormItem,
    CourseSyllabusFormValues,
    CourseUploadState,
    RemoveTypedCourseMedia,
} from '../courseWizardTypes';
import type { CourseMediaUploadContext, CourseMediaTrack } from '@/types';
import { editorMediaTrack, readyEditorSource } from '../courseEditorMedia';
import YouTubeMetadataFields from './YouTubeMetadataFields';
import YoutubeUploadNotice from './youtubeUploadNotice';
import ResourceDocumentOptionsPanel from './ResourceDocumentOptionsPanel';
import ResourceComposer from './ResourceComposer';
import ResourceInstructionsEditor from './ResourceInstructionsEditor';
import ResourceReadingStartsEditor from './ResourceReadingStartsEditor';
import { normalizeDocumentOptions } from '../../../utils/resourceDocumentTranslations';
import { normalizeYouTubeTitle, youtubeDescriptionDefault } from './youtubeMetadata';
import RecordingPlanControl from '../../../components/RecordingPlanControl';
import { inputIsPast } from '@/shared/utils/timezone';
import StartTimeField from './StartTimeField';
import type { RecordingPlan } from '@/types';
import type { SyllabusRevisionPair } from '../plan/syllabusToken';
import { __, sprintf, _n } from '@/shared/i18n/wordpress';

type CourseMediaAdoptionContext = Omit<CourseMediaUploadContext, 'expected_revision'>;

interface OccurrenceListProps {
    parentRecordingPlan: RecordingPlan;
    courseId: number;
    expectedRevision: number;
    onRevision: (revision: number, syllabusRevision?: SyllabusRevisionPair) => void;
    /** A resource of a time slot was written, with its syllabus token pair. */
    onResourceWrite?: (syllabusRevision?: SyllabusRevisionPair) => void;
    onSubtitleBusyChange: (busy: boolean) => void;
    subtitleBusy: boolean;
    subtitleLanguages: Array<{ code: string; name: string }>;
    nestIndex: number;
    control: Control<CourseSyllabusFormValues>;
    register: UseFormRegister<CourseSyllabusFormValues>;
    setValue: UseFormSetValue<CourseSyllabusFormValues>;
    occurrences?: CourseOccurrenceFormItem[];
    directUploadMutation: UseMutationResult<
        CourseDirectUploadResult,
        Error,
        CourseDirectUploadInput,
        unknown
    >;
    removeTypedMedia: RemoveTypedCourseMedia;
    mediaTracks: CourseMediaTrack[];
    uploadState: CourseUploadState;
    stopDirectUpload: () => void;
    roster?: CourseContributorFormValue[];
    sourceLanguage?: string;
    accessMode: string;
    /** The course's time zone, in which every start time here is typed. */
    timezone: string;
    onChangeTimezone: () => void;
    sessionTitle?: string;
    sessionDescription?: string;
    onAdoptDrive: (context: CourseMediaAdoptionContext, targetLabel: string) => void;
    adoptionPending?: boolean;
}

const OccurrenceList = ({
    parentRecordingPlan,
    courseId,
    expectedRevision,
    onRevision,
    onResourceWrite,
    onSubtitleBusyChange,
    subtitleBusy,
    subtitleLanguages,
    nestIndex,
    control,
    register,
    setValue,
    occurrences = [],
    directUploadMutation,
    stopDirectUpload,
    removeTypedMedia,
    mediaTracks,
    uploadState,
    roster = [],
    sourceLanguage = 'en',
    accessMode,
    timezone,
    onChangeTimezone,
    sessionTitle = '',
    sessionDescription = '',
    onAdoptDrive,
    adoptionPending = false,
}: OccurrenceListProps) => {
    const queryClient = useQueryClient();
    const { fields, append, remove } = useFieldArray({
        control,
        name: `items.${nestIndex}.occurrences`,
        keyName: 'fieldId',
    });

    const [uploadingIndex, setUploadingIndex] = useState<number | null>(null);
    const [youtubeMetadataDrafts, setYoutubeMetadataDrafts] = useState<
        Record<string, { title: string; description: string }>
    >({});
    const [recordingAnnouncementDrafts, setRecordingAnnouncementDrafts] = useState<
        Record<string, boolean>
    >({});

    const getOccurrence = (occurrenceIndex: number): CourseOccurrenceFormItem =>
        occurrences[occurrenceIndex] || fields[occurrenceIndex] || {};
    const attachmentPath = (
        occurrenceIndex: number,
    ): `items.${number}.occurrences.${number}.attachments` =>
        `items.${nestIndex}.occurrences.${occurrenceIndex}.attachments`;
    const getAttachments = (occurrenceIndex: number): CourseMaterialFormValue[] =>
        getOccurrence(occurrenceIndex).attachments || [];
    const setAttachments = (occurrenceIndex: number, attachments: CourseMaterialFormValue[]) =>
        setValue(attachmentPath(occurrenceIndex), attachments, { shouldDirty: true });

    return (
        <div className="mt-6 border-t border-gray-100 pt-6">
            <div className="flex justify-between items-center mb-4">
                <h5 className="font-bold text-gray-700 text-xs uppercase flex items-center gap-2">
                    <Icon name="clock" /> {__('Times of this session', 'iarf-network')}
                </h5>
                <button
                    type="button"
                    onClick={() =>
                        append({
                            title: __('New time', 'iarf-network'),
                            description: '',
                            start_time: '',
                            duration: 60,
                            generate_zoom: false,
                            zoom_meeting_id: '',
                            publish_to_calendar: false,
                            notify_changes: false,

                            library_sync_mode: 'owned',
                            contributors: [],
                            attachments: [],
                        })
                    }
                    className="text-xs bg-primary text-white px-2 py-1 rounded font-bold"
                >
                    {__('Add a time', 'iarf-network')}
                </button>
            </div>

            <div className="space-y-4">
                {fields.map((item, k) => {
                    const occurrence = getOccurrence(k);
                    const isPast = inputIsPast(occurrence.start_time, timezone);
                    const metadataKey = `occurrence:${item.fieldId}`;
                    const defaultYoutubeTitle = normalizeYouTubeTitle(
                        [sessionTitle, occurrence.title].filter(Boolean).join(' — '),
                        __('Course recording', 'iarf-network'),
                    );
                    const defaultYoutubeDescription = youtubeDescriptionDefault(
                        occurrence.description || sessionDescription,
                    );
                    const youtubeMetadata = youtubeMetadataDrafts[metadataKey] || {
                        title: defaultYoutubeTitle,
                        description: defaultYoutubeDescription,
                    };
                    const announceRecording = recordingAnnouncementDrafts[item.fieldId] ?? true;
                    const updateYoutubeMetadata = (
                        field: 'title' | 'description',
                        value: string,
                    ) => {
                        setYoutubeMetadataDrafts((current) => ({
                            ...current,
                            [metadataKey]: {
                                ...(current[metadataKey] || {
                                    title: defaultYoutubeTitle,
                                    description: defaultYoutubeDescription,
                                }),
                                [field]: value,
                            },
                        }));
                    };
                    return (
                        <div
                            key={item.fieldId}
                            className="bg-gray-50 border border-gray-200 rounded p-4"
                        >
                            <input
                                type="hidden"
                                {...register(`items.${nestIndex}.occurrences.${k}.id`)}
                            />
                            <input
                                type="hidden"
                                {...register(
                                    `items.${nestIndex}.occurrences.${k}.library_sync_mode`,
                                )}
                            />
                            <input
                                type="hidden"
                                {...register(`items.${nestIndex}.occurrences.${k}.zoom_meeting_id`)}
                            />
                            <input
                                type="hidden"
                                {...register(`items.${nestIndex}.occurrences.${k}.notify_changes`)}
                            />

                            <div className="flex justify-between items-center mb-2">
                                <input
                                    {...register(`items.${nestIndex}.occurrences.${k}.title`)}
                                    className="bg-transparent border-b border-gray-300 focus:border-primary text-sm font-bold text-gray-700 w-full mr-4"
                                    aria-label={sprintf(
                                        __('Name of time %d', 'iarf-network'),
                                        k + 1,
                                    )}
                                    placeholder={__(
                                        'Name, such as Morning session',
                                        'iarf-network',
                                    )}
                                />
                                <button
                                    type="button"
                                    onClick={async () => {
                                        // A saved time takes its recording, materials and credits with it on the next save.
                                        if (
                                            occurrence.id &&
                                            !(await confirmDialog({
                                                title: sprintf(
                                                    __('Remove time %d?', 'iarf-network'),
                                                    k + 1,
                                                ),
                                                message: __(
                                                    'Its recording, materials and credits go with it when you save the plan.',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: _n(
                                                    'Remove time',
                                                    'Remove times',
                                                    1,
                                                    'iarf-network',
                                                ),
                                                tone: 'danger',
                                            }))
                                        )
                                            return;
                                        remove(k);
                                    }}
                                    aria-label={sprintf(
                                        __('Remove time %d', 'iarf-network'),
                                        k + 1,
                                    )}
                                    className="text-gray-500 hover:text-red-500"
                                >
                                    <Icon name="times" />
                                </button>
                            </div>
                            <RecordingPlanControl
                                value={occurrence.recording_plan || 'inherit'}
                                parentPlan={parentRecordingPlan}
                                parentLabel="session"
                                onChange={(value) =>
                                    setValue(
                                        `items.${nestIndex}.occurrences.${k}.recording_plan`,
                                        value === 'unspecified' ? 'inherit' : value,
                                        { shouldDirty: true },
                                    )
                                }
                            />
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <StartTimeField
                                    registration={register(
                                        `items.${nestIndex}.occurrences.${k}.start_time`,
                                    )}
                                    value={occurrence.start_time}
                                    zone={timezone}
                                    onChangeZone={onChangeTimezone}
                                />
                                <div>
                                    <label
                                        htmlFor={`duration-${item.fieldId}`}
                                        className="mb-1 block text-xs font-bold text-gray-600"
                                    >
                                        {__('Duration (minutes)', 'iarf-network')}
                                    </label>
                                    <input
                                        id={`duration-${item.fieldId}`}
                                        type="number"
                                        {...register(
                                            `items.${nestIndex}.occurrences.${k}.duration`,
                                        )}
                                        className="w-full rounded border border-gray-300 p-2 text-sm"
                                        placeholder="60"
                                    />
                                </div>
                            </div>
                            <div className="mb-3">
                                <label
                                    htmlFor={`about-${item.fieldId}`}
                                    className="block text-xs font-bold text-gray-500 mb-1"
                                >
                                    {__('About this time', 'iarf-network')}
                                </label>
                                <textarea
                                    id={`about-${item.fieldId}`}
                                    {...register(`items.${nestIndex}.occurrences.${k}.description`)}
                                    rows={2}
                                    className="w-full p-2 border border-gray-300 rounded text-xs"
                                    placeholder={__(
                                        'Anything that is different at this time',
                                        'iarf-network',
                                    )}
                                />
                            </div>

                            <div className="mt-3">
                                <SessionContributorSelector
                                    name={`items.${nestIndex}.occurrences.${k}.contributors`}
                                    roster={roster}
                                    assigned={occurrence.contributors || []}
                                    register={register}
                                    setValue={setValue}
                                    compact
                                />
                            </div>

                            <div className="mt-3">
                                <div className="flex flex-wrap gap-4 items-center">
                                    <label
                                        className={`flex items-center gap-2 ${isPast ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'}`}
                                    >
                                        <input
                                            type="checkbox"
                                            {...register(
                                                `items.${nestIndex}.occurrences.${k}.generate_zoom`,
                                            )}
                                            disabled={isPast}
                                        />
                                        <span className="text-xs text-gray-600">
                                            {__('Auto-create Zoom', 'iarf-network')}
                                        </span>
                                    </label>
                                    {occurrence.generate_zoom &&
                                        (occurrence.manual_zoom_url ||
                                            occurrence.manual_zoom_passcode) && (
                                            <p className="w-full text-xs text-gray-500">
                                                {__(
                                                    'A pasted meeting link is replaced by the Zoom meeting created when you save.',
                                                    'iarf-network',
                                                )}
                                            </p>
                                        )}
                                    <label
                                        className={`flex items-center gap-2 ${isPast ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'}`}
                                    >
                                        <input
                                            type="checkbox"
                                            {...register(
                                                `items.${nestIndex}.occurrences.${k}.publish_to_calendar`,
                                            )}
                                            disabled={isPast}
                                        />
                                        <span className="text-xs text-gray-600">
                                            {__('Publish to calendar', 'iarf-network')}
                                        </span>
                                    </label>
                                    {isPast && (
                                        <div className="text-xs text-red-400">
                                            {__('Cannot schedule for past dates', 'iarf-network')}
                                        </div>
                                    )}
                                </div>
                            </div>

                            {!occurrence.generate_zoom && (
                                <div className="mt-3 pt-3 border-t border-gray-100 grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label
                                            htmlFor={`link-${item.fieldId}`}
                                            className="block text-xs font-bold text-gray-500 mb-1"
                                        >
                                            {__('Manual Meeting Link', 'iarf-network')}
                                        </label>
                                        <input
                                            id={`link-${item.fieldId}`}
                                            type="text"
                                            {...register(
                                                `items.${nestIndex}.occurrences.${k}.manual_zoom_url`,
                                            )}
                                            className="w-full p-1.5 border border-gray-300 rounded text-xs"
                                            placeholder={__(
                                                'https://zoom.us/j/...',
                                                'iarf-network',
                                            )}
                                        />
                                    </div>
                                    <div>
                                        <label
                                            htmlFor={`passcode-${item.fieldId}`}
                                            className="block text-xs font-bold text-gray-500 mb-1"
                                        >
                                            {__('Passcode', 'iarf-network')}
                                        </label>
                                        <input
                                            id={`passcode-${item.fieldId}`}
                                            type="text"
                                            {...register(
                                                `items.${nestIndex}.occurrences.${k}.manual_zoom_passcode`,
                                            )}
                                            className="w-full p-1.5 border border-gray-300 rounded text-xs"
                                            placeholder={__('Optional', 'iarf-network')}
                                        />
                                    </div>
                                </div>
                            )}

                            <div className="mt-3 pt-3 border-t border-gray-100">
                                {(() => {
                                    const recording = editorMediaTrack(
                                        mediaTracks,
                                        'syllabus',
                                        occurrence.id,
                                    );
                                    const source = recording && readyEditorSource(recording);
                                    if (recording) {
                                        return (
                                            <div className="flex items-center gap-2 text-xs text-green-700 bg-white border border-green-200 rounded p-2">
                                                <Icon name="video" />
                                                <span className="truncate flex-1">
                                                    {source?.name ||
                                                        recording.label ||
                                                        __('Recording ready', 'iarf-network')}
                                                </span>
                                                {source?.provider === 'youtube' && (
                                                    <span
                                                        className="text-xs bg-red-100 text-red-700 px-1.5 py-0.5 rounded border border-red-200"
                                                        title={__('YouTube Ready', 'iarf-network')}
                                                    >
                                                        <Icon name="youtube" />{' '}
                                                        {__('YT', 'iarf-network')}
                                                    </span>
                                                )}
                                                <button
                                                    type="button"
                                                    aria-label={__(
                                                        'Remove recording from draft',
                                                        'iarf-network',
                                                    )}
                                                    onClick={async () => {
                                                        const entityId = Number(occurrence.id || 0);
                                                        await removeTypedMedia(
                                                            entityId,
                                                            Number(recording.id),
                                                            'recording',
                                                        );
                                                    }}
                                                    className="text-red-500 hover:text-red-700"
                                                >
                                                    <Icon name="times" />
                                                </button>
                                            </div>
                                        );
                                    }

                                    return (
                                        <div className="relative">
                                            {uploadingIndex === k &&
                                            directUploadMutation.isPending ? (
                                                <div className="p-2 bg-white border border-gray-200 rounded space-y-2">
                                                    <div>
                                                        <div className="flex justify-between text-xs font-bold text-gray-500 mb-1">
                                                            <span>
                                                                {__(
                                                                    'Storage Upload',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                            <span>{uploadState.gdrive}%</span>
                                                        </div>
                                                        <div className="w-full bg-gray-100 h-1 rounded-full overflow-hidden">
                                                            <div
                                                                className="bg-blue-500 h-full transition-all duration-300"
                                                                style={{
                                                                    width: `${uploadState.gdrive}%`,
                                                                }}
                                                            ></div>
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <div className="flex justify-between text-xs font-bold text-red-500 mb-1">
                                                            <span>
                                                                {__(
                                                                    'YouTube Upload',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                            <span>{uploadState.youtube}%</span>
                                                        </div>
                                                        <div className="w-full bg-gray-100 h-1 rounded-full overflow-hidden">
                                                            <div
                                                                className="bg-red-500 h-full transition-all duration-300"
                                                                style={{
                                                                    width: `${uploadState.youtube}%`,
                                                                }}
                                                            ></div>
                                                        </div>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={stopDirectUpload}
                                                        className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                                    >
                                                        {__('Stop upload', 'iarf-network')}
                                                    </button>
                                                </div>
                                            ) : (
                                                <div className="space-y-3">
                                                    <YouTubeMetadataFields
                                                        title={youtubeMetadata.title}
                                                        description={youtubeMetadata.description}
                                                        onTitleChange={(value) =>
                                                            updateYoutubeMetadata('title', value)
                                                        }
                                                        onDescriptionChange={(value) =>
                                                            updateYoutubeMetadata(
                                                                'description',
                                                                value,
                                                            )
                                                        }
                                                        disabled={
                                                            directUploadMutation.isPending ||
                                                            subtitleBusy ||
                                                            adoptionPending
                                                        }
                                                        compact
                                                    />
                                                    <label className="flex cursor-pointer items-start gap-2 rounded border border-gray-200 bg-white p-2">
                                                        <input
                                                            type="checkbox"
                                                            checked={announceRecording}
                                                            onChange={(event) =>
                                                                setRecordingAnnouncementDrafts(
                                                                    (current) => ({
                                                                        ...current,
                                                                        [item.fieldId]:
                                                                            event.target.checked,
                                                                    }),
                                                                )
                                                            }
                                                            disabled={
                                                                directUploadMutation.isPending ||
                                                                subtitleBusy ||
                                                                adoptionPending
                                                            }
                                                            className="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary focus:ring-primary"
                                                        />
                                                        <span>
                                                            <span className="block text-xs font-bold text-gray-700">
                                                                {__(
                                                                    'Post to the course feed and notify participants',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                            <span className="block text-xs text-gray-500">
                                                                {__(
                                                                    'Sent when this recording is published.',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                        </span>
                                                    </label>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <label
                                                            className={`flex items-center gap-2 cursor-pointer text-xs text-primary font-bold hover:bg-white p-2 rounded border border-transparent hover:border-gray-200 transition-colors focus-within:ring-2 focus-within:ring-primary ${directUploadMutation.isPending || subtitleBusy || adoptionPending ? 'opacity-50 pointer-events-none' : ''}`}
                                                        >
                                                            <Icon name="cloud-arrow-up" />{' '}
                                                            {__('Upload Recording', 'iarf-network')}
                                                            <input
                                                                type="file"
                                                                className="sr-only"
                                                                accept="video/*"
                                                                onChange={async (e) => {
                                                                    const file =
                                                                        e.target.files?.[0];
                                                                    if (!file) return;
                                                                    setUploadingIndex(k);
                                                                    try {
                                                                        const entityId = Number(
                                                                            occurrence.id || 0,
                                                                        );
                                                                        if (!entityId) {
                                                                            toast.warning(
                                                                                __(
                                                                                    'Save this time before uploading its recording.',
                                                                                    'iarf-network',
                                                                                ),
                                                                            );
                                                                            e.currentTarget.value =
                                                                                '';
                                                                            return;
                                                                        }
                                                                        await directUploadMutation.mutateAsync(
                                                                            {
                                                                                file,
                                                                                isVideo: true,
                                                                                entityType:
                                                                                    'syllabus',
                                                                                entityId,
                                                                                role: 'main',
                                                                                language:
                                                                                    sourceLanguage,
                                                                                announceOnPublish:
                                                                                    announceRecording,
                                                                                youtubeTitle:
                                                                                    youtubeMetadata.title,
                                                                                youtubeDescription:
                                                                                    youtubeMetadata.description,
                                                                            },
                                                                        );
                                                                    } finally {
                                                                        setUploadingIndex(null);
                                                                    }
                                                                }}
                                                            />
                                                        </label>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                onAdoptDrive(
                                                                    {
                                                                        entity_type: 'syllabus',
                                                                        entity_id: Number(
                                                                            occurrence.id || 0,
                                                                        ),
                                                                        role: 'main',
                                                                        language: sourceLanguage,
                                                                        timeline_group: 'original',
                                                                        announce_on_publish:
                                                                            announceRecording,
                                                                    },
                                                                    __(
                                                                        'Recording of this time',
                                                                        'iarf-network',
                                                                    ),
                                                                )
                                                            }
                                                            disabled={
                                                                directUploadMutation.isPending ||
                                                                subtitleBusy ||
                                                                adoptionPending ||
                                                                !occurrence.id
                                                            }
                                                            className="inline-flex items-center gap-2 rounded border border-gray-200 bg-white p-2 text-xs font-bold text-gray-700 hover:border-primary hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                                                        >
                                                            <Icon name="folder-open" />{' '}
                                                            {__(
                                                                'Choose from Google Drive',
                                                                'iarf-network',
                                                            )}
                                                        </button>
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })()}
                                {/* Also beside a stored recording: the file is ready before YouTube is. */}
                                <YoutubeUploadNotice
                                    courseId={courseId}
                                    entityType="syllabus"
                                    entityId={Number(occurrence.id || 0)}
                                    onLinked={(response) => {
                                        onRevision(Number(response.content_revision));
                                        void queryClient.invalidateQueries({
                                            queryKey: ['lms-course-media-tracks'],
                                        });
                                        void queryClient.invalidateQueries({
                                            queryKey: ['lms-course'],
                                        });
                                    }}
                                />
                            </div>

                            <div className="mt-3">
                                <SessionSubtitles
                                    key={Number(occurrence.id || 0)}
                                    courseId={courseId}
                                    entityId={Number(occurrence.id || 0)}
                                    sourceLanguage={sourceLanguage}
                                    languages={subtitleLanguages}
                                    expectedRevision={expectedRevision}
                                    onRevision={onRevision}
                                    onBusyChange={onSubtitleBusyChange}
                                    disabled={directUploadMutation.isPending || subtitleBusy}
                                />
                            </div>

                            <div className="mt-3 border-t border-gray-100 pt-3">
                                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                    <div className="text-xs font-bold uppercase text-gray-600">
                                        <Icon name="folder-open" className="mr-1 text-yellow-500" />
                                        {__('Materials for this time', 'iarf-network')}
                                    </div>
                                </div>
                                <ResourceComposer
                                    courseId={courseId}
                                    syllabusId={Number(occurrence.id || 0) || null}
                                    revision={expectedRevision}
                                    accessMode={accessMode}
                                    sourceLanguage={sourceLanguage}
                                    disabled={subtitleBusy}
                                    onSaved={(resource) => {
                                        const current = getAttachments(k);
                                        if (
                                            !current.some((item) => Number(item.id) === resource.id)
                                        )
                                            setAttachments(k, [
                                                ...current,
                                                {
                                                    ...resource,
                                                    context: resource.url ? 'link' : 'resource',
                                                },
                                            ]);
                                    }}
                                    onRemoved={(id) =>
                                        setAttachments(
                                            k,
                                            getAttachments(k).filter(
                                                (item) => Number(item.id) !== id,
                                            ),
                                        )
                                    }
                                    onRevision={(revision, syllabusRevision) => {
                                        onRevision(revision, syllabusRevision);
                                        onResourceWrite?.(syllabusRevision);
                                    }}
                                    onBusyChange={onSubtitleBusyChange}
                                />
                                <div className="space-y-2">
                                    {getAttachments(k).length ? (
                                        getAttachments(k).map((attachment, attachmentIndex) => {
                                            const base: `items.${number}.occurrences.${number}.attachments.${number}` = `${attachmentPath(k)}.${attachmentIndex}`;
                                            const isLink = attachment.context === 'link';
                                            return (
                                                <div
                                                    key={
                                                        attachment.id ||
                                                        attachment._client_key ||
                                                        attachment.url ||
                                                        attachment.title
                                                    }
                                                    className="rounded border border-gray-200 bg-white p-3"
                                                >
                                                    <input
                                                        type="hidden"
                                                        {...register(`${base}.id`)}
                                                    />
                                                    <input
                                                        type="hidden"
                                                        {...register(`${base}.library_item_id`)}
                                                    />
                                                    <input
                                                        type="hidden"
                                                        {...register(`${base}.library_sync_mode`)}
                                                    />
                                                    <div className="flex items-start gap-2">
                                                        <Icon
                                                            name={isLink ? 'link' : 'file'}
                                                            className="mt-2 text-gray-400"
                                                        />
                                                        <div className="min-w-0 flex-1 space-y-2">
                                                            <input
                                                                {...register(`${base}.title`)}
                                                                className="w-full rounded border border-gray-200 bg-gray-50 p-1.5 text-xs font-bold"
                                                                placeholder={__(
                                                                    'Material title',
                                                                    'iarf-network',
                                                                )}
                                                            />
                                                            {isLink && (
                                                                <input
                                                                    {...register(`${base}.url`)}
                                                                    className="w-full rounded border border-gray-300 p-1.5 text-xs text-blue-600"
                                                                    placeholder={__(
                                                                        'https://',
                                                                        'iarf-network',
                                                                    )}
                                                                />
                                                            )}
                                                            <Controller
                                                                control={control}
                                                                name={`${base}.description`}
                                                                render={({ field }) => (
                                                                    <ResourceInstructionsEditor
                                                                        value={field.value || ''}
                                                                        onChange={field.onChange}
                                                                        disabled={subtitleBusy}
                                                                    />
                                                                )}
                                                            />
                                                            {attachment.id &&
                                                                !editorMediaTrack(
                                                                    mediaTracks,
                                                                    'attachment',
                                                                    attachment.id,
                                                                ) && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            onAdoptDrive(
                                                                                {
                                                                                    entity_type:
                                                                                        'attachment',
                                                                                    entity_id:
                                                                                        Number(
                                                                                            attachment.id,
                                                                                        ),
                                                                                    role: 'main',
                                                                                    language:
                                                                                        sourceLanguage,
                                                                                    timeline_group:
                                                                                        'original',
                                                                                },
                                                                                __(
                                                                                    'Material for this time',
                                                                                    'iarf-network',
                                                                                ),
                                                                            )
                                                                        }
                                                                        disabled={
                                                                            directUploadMutation.isPending ||
                                                                            subtitleBusy ||
                                                                            adoptionPending
                                                                        }
                                                                        className="inline-flex items-center gap-1.5 rounded border border-gray-200 bg-white px-2 py-1 text-xs font-bold text-gray-700 hover:border-primary hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                                                                    >
                                                                        <Icon name="folder-open" />{' '}
                                                                        {__(
                                                                            'Choose from Google Drive',
                                                                            'iarf-network',
                                                                        )}
                                                                    </button>
                                                                )}
                                                            <ResourceDocumentOptionsPanel
                                                                courseId={courseId}
                                                                scope="occurrence"
                                                                primaryTitle={String(
                                                                    attachment.title || '',
                                                                )}
                                                                primaryLibraryItemId={Number(
                                                                    attachment.library_item_id || 0,
                                                                )}
                                                                options={normalizeDocumentOptions(
                                                                    attachment.document_options,
                                                                )}
                                                                onChange={(next) => {
                                                                    const current =
                                                                        getAttachments(k);
                                                                    const updated = [...current];
                                                                    updated[attachmentIndex] = {
                                                                        ...updated[attachmentIndex],
                                                                        document_options: next,
                                                                    };
                                                                    setAttachments(k, updated);
                                                                }}
                                                                disabled={
                                                                    directUploadMutation.isPending ||
                                                                    subtitleBusy ||
                                                                    adoptionPending
                                                                }
                                                            />
                                                            <ResourceReadingStartsEditor
                                                                courseId={courseId}
                                                                resourceId={Number(
                                                                    attachment.id || 0,
                                                                )}
                                                                primaryItemId={Number(
                                                                    attachment.library_item_id || 0,
                                                                )}
                                                                options={normalizeDocumentOptions(
                                                                    attachment.document_options,
                                                                )}
                                                                mediaTracks={mediaTracks}
                                                                value={
                                                                    attachment.reading_starts || []
                                                                }
                                                                onChange={(value) =>
                                                                    setValue(
                                                                        `${base}.reading_starts`,
                                                                        value,
                                                                        { shouldDirty: true },
                                                                    )
                                                                }
                                                                disabled={subtitleBusy}
                                                            />
                                                        </div>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setAttachments(
                                                                    k,
                                                                    getAttachments(k).filter(
                                                                        (_, index) =>
                                                                            index !==
                                                                            attachmentIndex,
                                                                    ),
                                                                )
                                                            }
                                                            className="p-1 text-gray-500 hover:text-red-500"
                                                            aria-label={__(
                                                                'Remove material of this time',
                                                                'iarf-network',
                                                            )}
                                                        >
                                                            <Icon name="trash" />
                                                        </button>
                                                    </div>
                                                </div>
                                            );
                                        })
                                    ) : (
                                        <div className="rounded border border-dashed border-gray-200 p-3 text-center text-xs text-gray-500">
                                            {__('No materials for this time.', 'iarf-network')}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
};

export default OccurrenceList;
