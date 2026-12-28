import { useQueryClient } from '@tanstack/react-query';
import Zone from './Zone';
import RecordingPlanControl from '../../../components/RecordingPlanControl';
import SessionSubtitles from '../components/SessionSubtitles';
import YouTubeMetadataFields from '../components/YouTubeMetadataFields';
import YoutubeUploadNotice from '../components/youtubeUploadNotice';
import Icon from '../../../../../shared/components/Icon';
import type { CourseWizardView } from '../courseWizardView';
import type { PlanSessionFrame } from './planSessionFrame';
import type { OutlineUnitView } from './PlanOutline';
import { __ } from '@/shared/i18n/wordpress';

export function PlanSessionRecording({
    wizard,
    frame,
}: {
    wizard: CourseWizardView;
    frame: PlanSessionFrame;
    unit: OutlineUnitView;
}) {
    const queryClient = useQueryClient();
    const {
        acceptCourseRevision,
        updateYoutubeMetadataDraft,
        courseType,
        recordingPlan,
        sourceLanguageValue,
        syllabusItems,
        registerSyllabus,
        setSyllabusValue,
        createdId,
        courseRevision,
        uploadState,
        setRecordingAnnouncementDrafts,
        subtitleBusy,
        setSubtitleBusy,
        sourceLanguageOptions,
        course,
        syllabusMutation,
        directUploadMutation,
        stopDirectUpload,
        driveAdoptionMutation,
        openDriveAdoption,
        removeTypedMedia,
        handleFileUpload,
    } = wizard;
    const {
        index,
        fieldKey,
        syllabusItem,
        recording,
        recordingSource,
        isRepeated,
        youtubeMetadataKey,
        youtubeMetadataDefaults,
        youtubeMetadata,
        announceRecording,
        zoneOpen,
        toggleZone,
        recordingSummary,
    } = frame;
    return (
        <>
            <Zone
                id={`zone-${fieldKey}-recording`}
                title={
                    courseType === 'self-paced'
                        ? __('Lesson video', 'iarf-network')
                        : __('Recording', 'iarf-network')
                }
                summary={recordingSummary}
                open={zoneOpen('recording')}
                onToggle={() => toggleZone('recording')}
            >
                <RecordingPlanControl
                    value={syllabusItem.recording_plan || 'inherit'}
                    parentPlan={recordingPlan}
                    onChange={(value) =>
                        setSyllabusValue(
                            `items.${index}.recording_plan`,
                            value === 'unspecified' ? 'inherit' : value,
                            { shouldDirty: true },
                        )
                    }
                />
                {!isRepeated && (
                    <div className="flex flex-col">
                        <input
                            type="hidden"
                            {...registerSyllabus(`items.${index}.library_sync_mode`)}
                        />
                        <div className="mt-auto">
                            {recording ? (
                                <div className="bg-white border border-green-200 rounded-lg p-4 shadow-sm">
                                    <div className="flex items-center gap-3 text-sm text-green-700 font-bold mb-2">
                                        <Icon name="check-circle" className="text-lg" />{' '}
                                        {__('Recording added', 'iarf-network')}
                                    </div>
                                    {recordingSource?.provider === 'youtube' && (
                                        <div className="flex items-center gap-2 mb-2 text-xs font-bold text-red-600 bg-red-50 p-1.5 rounded w-fit border border-red-100">
                                            <Icon name="youtube" />{' '}
                                            {__('YouTube recording', 'iarf-network')}
                                        </div>
                                    )}
                                    <div className="text-xs text-gray-600 truncate mb-4 bg-gray-50 p-2 rounded border border-gray-100">
                                        {recordingSource?.name ||
                                            recording?.label ||
                                            __('Recording ready', 'iarf-network')}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={async () => {
                                            const removed = await removeTypedMedia(
                                                Number(syllabusItems?.[index]?.id || 0),
                                                Number(recording.id),
                                                'recording',
                                            );
                                            if (!removed) return;
                                        }}
                                        className="flex w-full items-center justify-center gap-1.5 rounded border border-red-200 bg-white px-3 py-2 text-xs font-bold text-red-500 transition-colors hover:bg-red-50"
                                    >
                                        <Icon name="trash" />{' '}
                                        {__('Remove from draft', 'iarf-network')}
                                    </button>
                                </div>
                            ) : (
                                <div className="space-y-3">
                                    <YouTubeMetadataFields
                                        title={youtubeMetadata.title}
                                        description={youtubeMetadata.description}
                                        onTitleChange={(value) =>
                                            updateYoutubeMetadataDraft(
                                                youtubeMetadataKey,
                                                'title',
                                                value,
                                                youtubeMetadataDefaults,
                                            )
                                        }
                                        onDescriptionChange={(value) =>
                                            updateYoutubeMetadataDraft(
                                                youtubeMetadataKey,
                                                'description',
                                                value,
                                                youtubeMetadataDefaults,
                                            )
                                        }
                                        disabled={directUploadMutation.isPending || subtitleBusy}
                                    />
                                    <label className="flex cursor-pointer items-start gap-2 rounded-lg border border-gray-200 bg-white p-3 text-left">
                                        <input
                                            type="checkbox"
                                            checked={announceRecording}
                                            onChange={(event) =>
                                                setRecordingAnnouncementDrafts((current) => ({
                                                    ...current,
                                                    [fieldKey]: event.target.checked,
                                                }))
                                            }
                                            disabled={
                                                directUploadMutation.isPending ||
                                                subtitleBusy ||
                                                driveAdoptionMutation.isPending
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
                                                    'Sent when this recording is published. Turn this off for a silent recording update.',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        </span>
                                    </label>
                                    <div className="border-2 border-dashed border-gray-300 rounded-xl p-8 text-center hover:border-primary hover:bg-white transition-all bg-gray-100 group">
                                        {directUploadMutation.isPending ? (
                                            <div className="space-y-4">
                                                <div className="text-sm font-bold text-gray-700">
                                                    {__('Uploading...', 'iarf-network')}
                                                </div>
                                                <div>
                                                    <div className="flex justify-between text-xs text-blue-600 font-bold mb-1">
                                                        <span>
                                                            {__('Google Drive', 'iarf-network')}
                                                        </span>
                                                        <span>{uploadState.gdrive}%</span>
                                                    </div>
                                                    <div className="w-full bg-gray-200 h-1.5 rounded-full overflow-hidden">
                                                        <div
                                                            className="bg-blue-500 h-full transition-all duration-300"
                                                            style={{
                                                                width: `${uploadState.gdrive}%`,
                                                            }}
                                                        ></div>
                                                    </div>
                                                </div>
                                                <div>
                                                    <div className="flex justify-between text-xs text-red-600 font-bold mb-1">
                                                        <span>{__('YouTube', 'iarf-network')}</span>
                                                        <span>{uploadState.youtube}%</span>
                                                    </div>
                                                    <div className="w-full bg-gray-200 h-1.5 rounded-full overflow-hidden">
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
                                            <div className="flex flex-wrap items-center justify-center gap-2">
                                                <label className="cursor-pointer block rounded-lg p-2 hover:bg-white focus-within:ring-2 focus-within:ring-primary">
                                                    <Icon
                                                        name="cloud-arrow-up"
                                                        className="text-4xl text-gray-400 mb-3 group-hover:text-primary transition-colors"
                                                    />
                                                    <div className="font-bold text-gray-700 text-base group-hover:text-primary">
                                                        {__('Upload Video', 'iarf-network')}
                                                    </div>
                                                    <input
                                                        type="file"
                                                        className="sr-only"
                                                        accept="video/*"
                                                        onChange={(e) =>
                                                            handleFileUpload(
                                                                e,
                                                                index,
                                                                announceRecording,
                                                            )
                                                        }
                                                        disabled={
                                                            driveAdoptionMutation.isPending ||
                                                            subtitleBusy
                                                        }
                                                    />
                                                </label>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        openDriveAdoption(
                                                            {
                                                                entity_type: 'syllabus',
                                                                entity_id: Number(
                                                                    syllabusItems?.[index]?.id || 0,
                                                                ),
                                                                role: 'main',
                                                                language:
                                                                    sourceLanguageValue ||
                                                                    course?.source_language ||
                                                                    'en',
                                                                timeline_group: 'original',
                                                                announce_on_publish:
                                                                    announceRecording,
                                                            },
                                                            courseType === 'self-paced'
                                                                ? __('Lesson video', 'iarf-network')
                                                                : __(
                                                                      'Session recording',
                                                                      'iarf-network',
                                                                  ),
                                                        )
                                                    }
                                                    disabled={
                                                        directUploadMutation.isPending ||
                                                        subtitleBusy ||
                                                        driveAdoptionMutation.isPending ||
                                                        !syllabusItems?.[index]?.id
                                                    }
                                                    className="inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs font-bold text-gray-700 hover:border-primary hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                                                >
                                                    <Icon name="folder-open" />{' '}
                                                    {__('Choose from Google Drive', 'iarf-network')}
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>
                )}
                {!isRepeated && (
                    <SessionSubtitles
                        key={Number(syllabusItem?.id || 0)}
                        courseId={Number(createdId || course?.id || 0)}
                        entityId={Number(syllabusItem?.id || 0)}
                        languages={sourceLanguageOptions}
                        sourceLanguage={sourceLanguageValue || course?.source_language || 'en'}
                        expectedRevision={courseRevision}
                        onRevision={(revision) => acceptCourseRevision(revision, createdId)}
                        onBusyChange={setSubtitleBusy}
                        disabled={
                            directUploadMutation.isPending ||
                            syllabusMutation.isPending ||
                            subtitleBusy
                        }
                    />
                )}
            </Zone>
            {/* Outside the fold: it is seen, and checks by itself, while the recording part is closed. */}
            {!isRepeated && (
                <YoutubeUploadNotice
                    courseId={Number(createdId || course?.id || 0)}
                    entityType="syllabus"
                    entityId={Number(syllabusItem?.id || 0)}
                    onLinked={(response) => {
                        acceptCourseRevision(Number(response.content_revision), createdId);
                        void queryClient.invalidateQueries({
                            queryKey: ['lms-course-media-tracks'],
                        });
                        void queryClient.invalidateQueries({ queryKey: ['lms-course'] });
                    }}
                />
            )}
        </>
    );
}
