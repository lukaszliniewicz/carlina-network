import { confirmDialog } from '@/shared/feedback';
import { type UnitsOpen } from '../../utils/unitProgression';
import RecordingPlanControl from '../../components/RecordingPlanControl';
import { normalizeRecordingPlan } from '../../utils/recordingPlan';
import Icon from '../../../../shared/components/Icon';
import { contentAccessLabels } from './courseWizardShared';
import { __ } from '@/shared/i18n/wordpress';
/** How a self-paced course's lessons open (P10); dates are set per lesson in Plan & sessions. */
const unitsOpenChoices = (): ReadonlyArray<[UnitsOpen, string, string]> => [
    [
        'all',
        __('All at once', 'iarf-network'),
        __('Learners can open any lesson from the start.', 'iarf-network'),
    ],
    [
        'in_order',
        __('In order', 'iarf-network'),
        __('Each lesson opens once the one before it is complete.', 'iarf-network'),
    ],
    [
        'dated',
        __('On dates', 'iarf-network'),
        __('Each lesson opens on the date set for it in Plan & sessions.', 'iarf-network'),
    ],
];

import type { CourseWizardView } from './courseWizardView';

export function SettingsStep({ wizard }: { wizard: CourseWizardView }) {
    const {
        isEdit,
        wasPublished,
        remindersOn,
        courseType,
        unitsOpen,
        accessMode,
        recordingPlan,
        registerBasic,
        submitBasic,
        setBasicValue,
        outline,
        sourceLanguageOptions,
        wizardSurfaces,
        selectWizardStep,
        handleBasicSubmit,
        handleBasicRefused,
        basicMutation,
        updateBasicMutation,
        saveSettingsMutation,
        deleteCourseMutation,
    } = wizard;
    return (
        <form
            inert={
                basicMutation.isPending ||
                updateBasicMutation.isPending ||
                saveSettingsMutation.isPending
            }
            onSubmit={submitBasic(handleBasicSubmit, handleBasicRefused)}
            className="bg-white p-4 sm:p-8 rounded-xl border border-gray-200 shadow-sm space-y-6"
        >
            <h3 className="text-lg font-bold text-gray-800">
                {__('Course Settings', 'iarf-network')}
            </h3>
            <RecordingPlanControl
                value={recordingPlan}
                onChange={(value) =>
                    setBasicValue('recording_plan', normalizeRecordingPlan(value), {
                        shouldDirty: true,
                    })
                }
            />
            <div>
                <label
                    htmlFor="course-access-mode"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Content Access', 'iarf-network')}
                </label>
                <select
                    id="course-access-mode"
                    {...registerBasic('access_mode')}
                    className="w-full p-3 border border-gray-300 rounded-lg bg-white"
                >
                    {Object.entries(contentAccessLabels()).map(([value, label]) => (
                        <option key={value} value={value}>
                            {label}
                        </option>
                    ))}
                </select>
                <p className="text-xs text-gray-500 mt-1">
                    {__(
                        'Published About pages are always public. Lessons, files, recordings, Zoom links, and passcodes inherit this setting. Discussions still require an account.',
                        'iarf-network',
                    )}
                </p>
                {accessMode === 'public' && (
                    <div className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                        <strong>{__('Public exposure:', 'iarf-network')}</strong>{' '}
                        {__(
                            'uploaded files, recordings, Zoom join links, and passcodes will be available without login.',
                            'iarf-network',
                        )}
                    </div>
                )}
            </div>
            <div className="max-w-sm">
                <label
                    htmlFor="course-source-language"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Source Language', 'iarf-network')}
                </label>
                <select
                    id="course-source-language"
                    {...registerBasic('source_language')}
                    className="w-full p-3 border border-gray-300 rounded-lg bg-white"
                >
                    {sourceLanguageOptions.map((language) => (
                        <option key={language.code} value={language.code}>
                            {language.name}
                        </option>
                    ))}
                </select>
                <p className="mt-1 text-xs text-gray-500">
                    {__(
                        'Translations are compared against this canonical version.',
                        'iarf-network',
                    )}
                </p>
            </div>
            <div>
                <p className="mb-1 mt-0 text-sm font-bold text-gray-700">
                    {__('Library Visibility', 'iarf-network')}
                </p>
                <label className="flex items-center gap-2 mt-3 cursor-pointer">
                    <input
                        type="checkbox"
                        {...registerBasic('show_in_library')}
                        className="text-primary rounded"
                    />
                    <span>{__('Show in Library', 'iarf-network')}</span>
                </label>
            </div>
            <div className="rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900">
                <strong>{__('Public About page:', 'iarf-network')}</strong>{' '}
                {__(
                    'once published, this item appears in the public catalogue and its About page is visible without login. Drafts remain private.',
                    'iarf-network',
                )}
            </div>
            {courseType === 'self-paced' && (
                <fieldset>
                    <legend className="block text-sm font-bold text-gray-700 mb-1">
                        {__('Lessons open', 'iarf-network')}
                    </legend>
                    {unitsOpenChoices().map(([value, label, hint]) => (
                        <label key={value} className="flex items-start gap-2 mt-2 cursor-pointer">
                            <input
                                type="radio"
                                value={value}
                                {...registerBasic('units_open')}
                                className="mt-1 text-primary"
                            />
                            <span>
                                <span className="font-medium">{label}</span>
                                <span className="block text-xs text-gray-500">{hint}</span>
                            </span>
                        </label>
                    ))}
                    {unitsOpen === 'dated' && !outline.available && (
                        <p className="mt-2 text-xs text-amber-800">
                            {__(
                                'Dates for each lesson need course texts and sections, which are not on for this course yet. Until they are, every lesson stays open.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </fieldset>
            )}
            <div>
                <p className="block text-sm font-bold text-gray-700 mb-1">
                    {__('Course Completion', 'iarf-network')}
                </p>
                <label className="flex items-center gap-2 mt-3 cursor-pointer">
                    <input
                        type="checkbox"
                        {...registerBasic('is_completed')}
                        className="text-primary rounded"
                    />
                    <span className="font-bold text-green-700">
                        {__('Mark as Completed / Archived', 'iarf-network')}
                    </span>
                </label>
            </div>
            <div>
                <label
                    htmlFor="course-maximum-enrolment"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Maximum enrolment', 'iarf-network')}
                </label>
                <input
                    id="course-maximum-enrolment"
                    type="number"
                    {...registerBasic('max_enrollment')}
                    className="w-full p-3 border border-gray-300 rounded-lg"
                    placeholder={__('0 for unlimited', 'iarf-network')}
                />
                <p className="text-xs text-gray-500 mt-1">
                    {__('Limit participants. Leave blank or 0 for unlimited.', 'iarf-network')}
                </p>
            </div>
            <div>
                <p className="block text-sm font-bold text-gray-700 mb-1">
                    {__('Reminders', 'iarf-network')}
                </p>
                <label className="flex items-center gap-2 mt-3 cursor-pointer">
                    <input
                        type="checkbox"
                        {...registerBasic('enable_reminders')}
                        className="text-primary rounded"
                    />
                    <span className="font-bold text-blue-700">
                        {__('Enable 24h Session Reminders', 'iarf-network')}
                    </span>
                </label>
                <p className="text-xs text-gray-500 mt-1">
                    {__(
                        'Automatically send Email, App Push, and Website notifications to enrolled students 24 hours before each scheduled session. Includes Zoom links if available.',
                        'iarf-network',
                    )}
                </p>

                <label
                    className={`flex items-center gap-2 mt-3 ml-6 ${remindersOn ? 'cursor-pointer' : 'cursor-not-allowed opacity-60'}`}
                >
                    <input
                        type="checkbox"
                        {...registerBasic('hour_before_reminder')}
                        disabled={!remindersOn}
                        className="text-primary rounded"
                    />
                    <span className="font-bold text-blue-700">
                        {__('Also remind them an hour before', 'iarf-network')}
                    </span>
                </label>
                <p className="text-xs text-gray-500 mt-1 ml-6">
                    {__(
                        'A second, short reminder about an hour before each session starts, by the same channels. Sessions offered at more than one time are left out: participants can set a calendar reminder for the time they choose.',
                        'iarf-network',
                    )}
                </p>
            </div>
            <div className="flex justify-between items-center pt-4">
                {isEdit && wasPublished && (
                    <p className="max-w-md text-xs text-gray-500">
                        {__(
                            'A course that has been published cannot be deleted. To take it off the site, choose Return to draft in the publication panel.',
                            'iarf-network',
                        )}
                    </p>
                )}
                {isEdit && !wasPublished && (
                    <button
                        type="button"
                        onClick={async () => {
                            if (
                                await confirmDialog({
                                    title: __('Permanently delete course?', 'iarf-network'),
                                    message: __(
                                        'This course and its content cannot be recovered.',
                                        'iarf-network',
                                    ),
                                    confirmLabel: __('Delete permanently', 'iarf-network'),
                                    tone: 'danger',
                                })
                            )
                                deleteCourseMutation.mutate();
                        }}
                        disabled={deleteCourseMutation.isPending}
                        className="inline-flex items-center gap-1.5 text-red-500 hover:text-red-700 font-bold text-sm px-4 py-2"
                    >
                        <Icon name="trash" /> {__('Delete Course', 'iarf-network')}
                    </button>
                )}
                <div className="flex gap-4 ml-auto">
                    <button
                        type="button"
                        onClick={() => selectWizardStep(2)}
                        className="px-6 py-3 text-gray-600 font-bold hover:bg-gray-100 rounded-lg"
                    >
                        {__('Back', 'iarf-network')}
                    </button>
                    {isEdit && wizardSurfaces.showLanguageStep && (
                        <button
                            type="button"
                            onClick={() => selectWizardStep(4)}
                            className="px-6 py-3 text-primary font-bold border border-primary rounded-lg hover:bg-blue-50"
                        >
                            {__('Languages & translation', 'iarf-network')}
                        </button>
                    )}
                    <button
                        type="submit"
                        disabled={saveSettingsMutation.isPending}
                        className={`inline-flex items-center justify-center gap-2 rounded-lg bg-primary px-8 py-3 font-bold text-white hover:opacity-90 ${saveSettingsMutation.isPending ? 'opacity-50 cursor-not-allowed' : ''}`}
                    >
                        {saveSettingsMutation.isPending ? (
                            <>
                                <Icon name="spinner" className="animate-spin" />{' '}
                                {__('Saving...', 'iarf-network')}
                            </>
                        ) : (
                            __('Save settings', 'iarf-network')
                        )}
                    </button>
                </div>
            </div>
        </form>
    );
}
