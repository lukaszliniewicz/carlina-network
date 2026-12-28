import type { ChangeEvent } from 'react';
import { confirmDialog } from '@/shared/feedback';
import { formatForInput, inputIsPast, inputToUTC } from '@/shared/utils/timezone';
import { inheritRecordingPlan } from '../../../utils/recordingPlan';
import OccurrenceList from '../components/OccurrenceList';
import StartTimeField from '../components/StartTimeField';
import Icon from '../../../../../shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { useLmsConnections } from '@/features/lms/useLmsConnections';
import type { CourseWizardView } from '../courseWizardView';
import type { PlanSessionFrame } from './planSessionFrame';
import type { OutlineUnitView } from './PlanOutline';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

export function PlanSessionFields({
    wizard,
    frame,
    unit,
}: {
    wizard: CourseWizardView;
    frame: PlanSessionFrame;
    unit: OutlineUnitView;
}) {
    // Zoom meetings are created by the server only where Zoom is configured; without it the option is not offered.
    const zoomConnected = useLmsConnections().zoom;
    const {
        acceptCourseRevision,
        courseType,
        unitsOpen,
        recordingPlan,
        sourceLanguageValue,
        basicContributors,
        syllabusItems,
        control,
        registerSyllabus,
        setSyllabusValue,
        createdId,
        courseRevision,
        uploadState,
        subtitleBusy,
        setSubtitleBusy,
        courseZone,
        outline,
        sourceLanguageOptions,
        mediaQuery,
        mediaTracks,
        selectWizardStep,
        course,
        advanceSyllabusTokenFromWrite,
        directUploadMutation,
        stopDirectUpload,
        driveAdoptionMutation,
        openDriveAdoption,
        removeTypedMedia,
    } = wizard;
    const { index, fieldKey, syllabusItem, isRepeated } = frame;
    const repeated = registerSyllabus(`items.${index}.is_repeated`);
    const timesCount = syllabusItem?.occurrences?.length ?? 0;
    // Unticking a repeated session takes its times away, so the answer is asked first; a no keeps them.
    const answerRepeatedChange = async (event: ChangeEvent<HTMLInputElement>) => {
        if (!event.target.checked && timesCount > 0) {
            const ok = await confirmDialog({
                title: sprintf(
                    _n('Remove %d time?', 'Remove %d times?', timesCount, 'iarf-network'),
                    timesCount,
                ),
                message: __(
                    "Each time's recording and materials go with it when you save the plan.",
                    'iarf-network',
                ),
                confirmLabel: _n('Remove time', 'Remove times', timesCount, 'iarf-network'),
                tone: 'danger',
            });
            if (!ok) {
                event.target.checked = true;
                return;
            }
            setSyllabusValue(`items.${index}.occurrences`, []);
        }
        void repeated.onChange(event);
    };
    return (
        <div className="space-y-6">
            <div className="mb-4">
                <label
                    htmlFor={`unit-title-${fieldKey}`}
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Session Title', 'iarf-network')}
                </label>
                <input
                    id={`unit-title-${fieldKey}`}
                    {...registerSyllabus(`items.${index}.title`)}
                    aria-invalid={frame.titleNotice ? true : undefined}
                    className="w-full p-2 border border-gray-300 rounded text-lg font-bold"
                    placeholder={__('Session Title', 'iarf-network')}
                />
                {frame.titleNotice && (
                    <p role="alert" className="mt-1 text-sm font-bold text-red-600">
                        {frame.titleNotice}
                    </p>
                )}
            </div>
            <div className="flex items-center gap-2 bg-blue-50 border border-blue-100 p-3 rounded-lg">
                <input
                    type="checkbox"
                    {...repeated}
                    onChange={(event) => void answerRepeatedChange(event)}
                    className="w-4 h-4 text-primary rounded focus:ring-primary"
                    id={`repeated-${index}`}
                />
                <label
                    htmlFor={`repeated-${index}`}
                    className="text-sm font-bold text-blue-900 cursor-pointer select-none"
                >
                    {__('Offer this session at more than one time', 'iarf-network')}
                </label>
            </div>
            {isRepeated && (
                <div className="mt-3 pl-3">
                    <label className="flex items-center gap-2 cursor-pointer w-fit">
                        <input
                            type="checkbox"
                            {...registerSyllabus(`items.${index}.publish_to_calendar`)}
                            className="w-4 h-4 text-primary rounded focus:ring-primary border-gray-300"
                        />
                        <span className="text-sm font-bold text-gray-600">
                            {__('Publish to Calendar (includes all times)', 'iarf-network')}
                        </span>
                    </label>
                </div>
            )}
            {courseType === 'self-paced' && unitsOpen === 'dated' && outline.available && (
                <div className="mb-4 bg-white p-4 rounded-lg border border-gray-200">
                    <label
                        htmlFor={`opens-${fieldKey}`}
                        className="block text-xs font-bold text-gray-500 mb-1"
                    >
                        {__('Opens on', 'iarf-network')}
                    </label>
                    <input
                        id={`opens-${fieldKey}`}
                        type="datetime-local"
                        value={formatForInput(outline.releaseOf(unit.key), courseZone)}
                        onChange={(event) =>
                            outline.setRelease(
                                unit.key,
                                event.target.value
                                    ? inputToUTC(event.target.value, courseZone) || null
                                    : null,
                            )
                        }
                        className="w-full max-w-xs p-2 border border-gray-300 rounded text-sm"
                    />
                    <p className="text-xs text-gray-500 mt-1">
                        {__(
                            'Learners can open this lesson from then. Left empty, it is open from the start. Saved with the plan.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            )}
            {!isRepeated && (
                <div className="bg-white p-4 rounded-lg border border-gray-200 grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <Heading
                            as="h5"
                            size="caption"
                            weight="bold"
                            className="font-bold text-gray-700 text-xs uppercase mb-3 flex items-center gap-2"
                        >
                            <Icon name="calendar" /> {__('Scheduling', 'iarf-network')}
                        </Heading>
                        <div className="grid grid-cols-2 gap-4">
                            <StartTimeField
                                registration={registerSyllabus(`items.${index}.start_time`)}
                                value={syllabusItems?.[index]?.start_time}
                                zone={courseZone}
                                onChangeZone={() => void selectWizardStep(1)}
                                onClear={() =>
                                    setSyllabusValue(`items.${index}.start_time`, '', {
                                        shouldDirty: true,
                                    })
                                }
                            />
                            <div>
                                <label
                                    htmlFor={`duration-${fieldKey}`}
                                    className="mb-1 block text-xs font-bold text-gray-600"
                                >
                                    {__('Duration (minutes)', 'iarf-network')}
                                </label>
                                <input
                                    id={`duration-${fieldKey}`}
                                    type="number"
                                    {...registerSyllabus(`items.${index}.duration`)}
                                    className="w-full p-2 border border-gray-300 rounded text-sm"
                                    placeholder="60"
                                />
                            </div>
                        </div>
                    </div>
                    <div className="border-t md:border-t-0 md:border-l border-gray-100 pt-4 md:pt-0 md:pl-6">
                        <h5 className="font-bold text-gray-700 text-xs uppercase mb-3 flex items-center gap-2">
                            <Icon name="video" /> {__('Options', 'iarf-network')}
                        </h5>
                        <div className="space-y-3">
                            {(() => {
                                const isPast = inputIsPast(syllabusItem?.start_time, courseZone);
                                const existingZoomId = syllabusItem?.zoom_meeting_id;
                                return (
                                    <>
                                        {existingZoomId ? (
                                            <div className="bg-blue-50 border border-blue-200 rounded p-2">
                                                <div className="flex items-center gap-2 mb-1">
                                                    <Icon name="video" className="text-blue-500" />
                                                    <span className="text-xs font-bold text-blue-900">
                                                        {__('Meeting Created', 'iarf-network')}
                                                    </span>
                                                </div>
                                                <div className="text-xs text-blue-700 font-mono mb-2">
                                                    {sprintf(
                                                        __('ID: %s', 'iarf-network'),
                                                        existingZoomId,
                                                    )}
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setSyllabusValue(
                                                            `items.${index}.zoom_meeting_id`,
                                                            '',
                                                            {
                                                                shouldDirty: true,
                                                            },
                                                        );
                                                        setSyllabusValue(
                                                            `items.${index}.generate_zoom`,
                                                            false,
                                                            {
                                                                shouldDirty: true,
                                                            },
                                                        );
                                                    }}
                                                    className="flex w-full items-center justify-center gap-1.5 rounded border border-red-200 bg-white px-2 py-1 text-xs text-red-500 hover:bg-red-50"
                                                >
                                                    <Icon name="trash" />{' '}
                                                    {__('Disconnect / Create New', 'iarf-network')}
                                                </button>
                                            </div>
                                        ) : (
                                            zoomConnected && (
                                                <label
                                                    className={`flex items-center gap-2 group ${isPast ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'}`}
                                                >
                                                    <div className="relative flex items-center">
                                                        <input
                                                            type="checkbox"
                                                            {...registerSyllabus(
                                                                `items.${index}.generate_zoom`,
                                                            )}
                                                            className="peer h-4 w-4 text-primary border-gray-300 rounded focus:ring-primary"
                                                            disabled={isPast}
                                                        />
                                                    </div>
                                                    <span className="text-sm text-gray-600 group-hover:text-gray-900">
                                                        {__(
                                                            'Auto-create Zoom Meeting',
                                                            'iarf-network',
                                                        )}
                                                    </span>
                                                </label>
                                            )
                                        )}
                                        {!existingZoomId &&
                                            syllabusItem?.generate_zoom &&
                                            (syllabusItem?.manual_zoom_url ||
                                                syllabusItem?.manual_zoom_passcode) && (
                                                <p className="text-xs text-gray-500">
                                                    {__(
                                                        'A pasted meeting link is replaced by the Zoom meeting created when you save.',
                                                        'iarf-network',
                                                    )}
                                                </p>
                                            )}
                                        <label
                                            className={`flex items-center gap-2 group ${isPast ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'}`}
                                        >
                                            <div className="relative flex items-center">
                                                <input
                                                    type="checkbox"
                                                    {...registerSyllabus(
                                                        `items.${index}.publish_to_calendar`,
                                                    )}
                                                    className="peer h-4 w-4 text-primary border-gray-300 rounded focus:ring-primary"
                                                    disabled={isPast}
                                                />
                                            </div>
                                            <span className="text-sm text-gray-600 group-hover:text-gray-900">
                                                {__('Publish to Calendar', 'iarf-network')}
                                            </span>
                                        </label>
                                        {isPast && (
                                            <div className="text-xs text-red-400">
                                                {__(
                                                    'Cannot schedule for past dates',
                                                    'iarf-network',
                                                )}
                                            </div>
                                        )}
                                    </>
                                );
                            })()}
                        </div>
                        {!syllabusItem?.generate_zoom && !syllabusItem?.zoom_meeting_id && (
                            <div className="mt-4 pt-4 border-t border-gray-100">
                                <div className="mb-2">
                                    <label
                                        htmlFor={`unit-link-${fieldKey}`}
                                        className="block text-xs font-bold text-gray-500 mb-1"
                                    >
                                        {__('Manual Meeting Link', 'iarf-network')}
                                    </label>
                                    <input
                                        id={`unit-link-${fieldKey}`}
                                        type="text"
                                        {...registerSyllabus(`items.${index}.manual_zoom_url`)}
                                        className="w-full p-2 border border-gray-300 rounded text-sm"
                                        placeholder={__('https://zoom.us/j/...', 'iarf-network')}
                                    />
                                </div>
                                <div>
                                    <label
                                        htmlFor={`unit-passcode-${fieldKey}`}
                                        className="block text-xs font-bold text-gray-500 mb-1"
                                    >
                                        {__('Passcode', 'iarf-network')}
                                    </label>
                                    <input
                                        id={`unit-passcode-${fieldKey}`}
                                        type="text"
                                        {...registerSyllabus(`items.${index}.manual_zoom_passcode`)}
                                        className="w-full p-2 border border-gray-300 rounded text-sm"
                                        placeholder={__('Optional', 'iarf-network')}
                                    />
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            )}
            {isRepeated && (
                <div className="mt-6">
                    <div className="bg-yellow-50 border border-yellow-100 p-4 rounded mb-4 text-sm text-yellow-800">
                        <Icon name="info-circle" className="mr-2" />{' '}
                        {__(
                            'Add each time below. They share the session’s cover image and position.',
                            'iarf-network',
                        )}
                    </div>
                    <OccurrenceList
                        onResourceWrite={advanceSyllabusTokenFromWrite}
                        timezone={courseZone}
                        onChangeTimezone={() => void selectWizardStep(1)}
                        parentRecordingPlan={inheritRecordingPlan(
                            syllabusItem.recording_plan,
                            recordingPlan,
                        )}
                        nestIndex={index}
                        control={control}
                        register={registerSyllabus}
                        setValue={setSyllabusValue}
                        occurrences={syllabusItem?.occurrences || []}
                        directUploadMutation={directUploadMutation}
                        removeTypedMedia={removeTypedMedia}
                        mediaTracks={mediaTracks}
                        uploadState={uploadState}
                        stopDirectUpload={stopDirectUpload}
                        roster={basicContributors}
                        sourceLanguage={sourceLanguageValue || course?.source_language || 'en'}
                        sessionTitle={syllabusItem?.title || course?.title || ''}
                        sessionDescription={syllabusItem?.description || course?.description || ''}
                        onAdoptDrive={openDriveAdoption}
                        adoptionPending={driveAdoptionMutation.isPending}
                        accessMode={course?.access_mode || 'members'}
                        courseId={Number(createdId || course?.id || 0)}
                        expectedRevision={courseRevision}
                        onRevision={(revision) => {
                            acceptCourseRevision(revision, createdId);
                            void mediaQuery.refetch();
                        }}
                        onSubtitleBusyChange={setSubtitleBusy}
                        subtitleBusy={subtitleBusy || mediaQuery.isError}
                        subtitleLanguages={sourceLanguageOptions}
                    />
                </div>
            )}
        </div>
    );
}
