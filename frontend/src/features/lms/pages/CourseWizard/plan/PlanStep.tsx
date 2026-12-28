import { useState } from 'react';
import PlanOutline from './PlanOutline';
import { Controller } from 'react-hook-form';
import ResourceDocumentOptionsPanel from '../components/ResourceDocumentOptionsPanel';
import ResourceComposer from '../components/ResourceComposer';
import ResourceInstructionsEditor from '../components/ResourceInstructionsEditor';
import ResourceReadingStartsEditor from '../components/ResourceReadingStartsEditor';
import Icon from '../../../../../shared/components/Icon';
import { HeaderRow } from '@/shared/components/ui';
import { type CourseMaterialFormValue } from '../courseWizardTypes';
import { editorMediaTrack } from '../courseEditorMedia';
import { normalizeDocumentOptions } from '../../../utils/resourceDocumentTranslations';
import { isLinkAttachment } from '../courseWizardShared';
import PlanSession from './PlanSession';
import type { MovedText } from './UnitTexts';
import type { CourseWizardView } from '../courseWizardView';
import { __, sprintf } from '@/shared/i18n/wordpress';

export function PlanStep({ wizard }: { wizard: CourseWizardView }) {
    const {
        acceptCourseRevision,
        toggleSession,
        courseType,
        sourceLanguageValue,
        courseMaterials,
        retainResource,
        removeSavedResource,
        control,
        registerSyllabus,
        submitSyllabus,
        setSyllabusValue,
        fields,
        materialFields,
        removeMaterial,
        createdId,
        courseRevision,
        uploadState,
        pendingStructure,
        planConflict,
        setPlanConflict,
        subtitleBusy,
        setSubtitleBusy,
        outline,
        mediaCourseId,
        mediaQuery,
        mediaTracks,
        selectWizardStep,
        course,
        planSaveBusy,
        handleSyllabusSubmit,
        retrySections,
        unitNoun,
        outlineUnits,
        advanceSyllabusTokenFromWrite,
        reloadPlan,
        planSaveState,
        addUnit,
        deleteUnit,
        duplicateSession,
        syllabusMutation,
        directUploadMutation,
        driveAdoptionMutation,
        openDriveAdoption,
    } = wizard;
    const [movedText, setMovedText] = useState<MovedText | null>(null);
    return (
        <form
            inert={syllabusMutation.isPending}
            onSubmit={(event) => submitSyllabus(handleSyllabusSubmit)(event)}
            className="space-y-6"
        >
            <div className="bg-white p-4 sm:p-8 rounded-xl border border-gray-200 shadow-sm">
                <HeaderRow size="sm" className="mb-4">
                    <div className="min-w-0">
                        <h3 className="text-lg font-bold text-gray-800">
                            {__('Course Materials', 'iarf-network')}
                        </h3>
                        <p className="text-sm text-gray-500">
                            {__(
                                'Resources available throughout the entire course.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                </HeaderRow>
                <ResourceComposer
                    courseId={mediaCourseId}
                    syllabusId={0}
                    revision={courseRevision}
                    accessMode={course?.access_mode || 'members'}
                    sourceLanguage={sourceLanguageValue || course?.source_language || 'en'}
                    disabled={subtitleBusy || syllabusMutation.isPending}
                    onSaved={(resource) => retainResource('course_materials', resource)}
                    onRemoved={(resourceId) => removeSavedResource('course_materials', resourceId)}
                    onRevision={(revision, syllabusRevision) => {
                        advanceSyllabusTokenFromWrite(syllabusRevision);
                        acceptCourseRevision(revision, createdId);
                        void mediaQuery.refetch();
                    }}
                    onBusyChange={setSubtitleBusy}
                />
                {mediaQuery.isError && (
                    <div
                        role="alert"
                        className="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"
                    >
                        {__(
                            'Saved media could not be loaded. Reload it before changing recordings or files.',
                            'iarf-network',
                        )}{' '}
                        <button
                            type="button"
                            onClick={() => void mediaQuery.refetch()}
                            className="font-bold underline"
                        >
                            {__('Retry', 'iarf-network')}
                        </button>
                    </div>
                )}
                {directUploadMutation.isPending && (
                    <div className="p-4 bg-white rounded-lg border border-gray-100 shadow-sm mb-4">
                        <div className="flex justify-between text-sm font-bold text-primary mb-2">
                            <span>{__('Uploading File...', 'iarf-network')}</span>
                            <span>{uploadState.gdrive}%</span>
                        </div>
                        <div className="w-full bg-gray-100 h-2 rounded-full overflow-hidden">
                            <div
                                className="bg-primary h-full transition-all duration-300"
                                style={{ width: `${uploadState.gdrive}%` }}
                            ></div>
                        </div>
                    </div>
                )}
                <div className="space-y-3">
                    {materialFields.map((att, idx) => (
                        <div
                            key={att.fieldId}
                            className="group relative bg-gray-50 border border-gray-200 p-4 rounded-lg flex gap-4 items-start"
                        >
                            <input
                                type="hidden"
                                {...registerSyllabus(`course_materials.${idx}.id`)}
                            />
                            <input
                                type="hidden"
                                {...registerSyllabus(`course_materials.${idx}.library_item_id`)}
                            />
                            <input
                                type="hidden"
                                {...registerSyllabus(`course_materials.${idx}.library_sync_mode`)}
                            />
                            <div className="flex-shrink-0 w-10 h-10 bg-white rounded-lg flex items-center justify-center text-gray-500 border border-gray-100">
                                <Icon
                                    name={isLinkAttachment(att) ? 'link' : 'book'}
                                    className="text-lg"
                                />
                            </div>
                            <div className="flex-1 min-w-0 space-y-2">
                                <input
                                    {...registerSyllabus(`course_materials.${idx}.title`)}
                                    className="w-full bg-transparent border-b border-transparent hover:border-gray-300 focus:border-primary focus:outline-none px-0 py-1 text-sm font-bold text-gray-800"
                                    placeholder={__('Title', 'iarf-network')}
                                />
                                {isLinkAttachment(att) && (
                                    <input
                                        {...registerSyllabus(`course_materials.${idx}.url`)}
                                        className="w-full bg-white border border-gray-300 rounded px-2 py-1 text-xs text-blue-600 font-mono focus:border-primary focus:outline-none"
                                        placeholder={__('https://', 'iarf-network')}
                                    />
                                )}
                                <Controller
                                    control={control}
                                    name={`course_materials.${idx}.description`}
                                    render={({ field }) => (
                                        <ResourceInstructionsEditor
                                            value={field.value || ''}
                                            onChange={field.onChange}
                                            disabled={subtitleBusy}
                                        />
                                    )}
                                />
                                {att.id && !editorMediaTrack(mediaTracks, 'attachment', att.id) && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            openDriveAdoption(
                                                {
                                                    entity_type: 'attachment',
                                                    entity_id: Number(att.id),
                                                    role: 'main',
                                                    language:
                                                        sourceLanguageValue ||
                                                        course?.source_language ||
                                                        'en',
                                                    timeline_group: 'original',
                                                },
                                                __('Course material', 'iarf-network'),
                                            )
                                        }
                                        disabled={
                                            directUploadMutation.isPending ||
                                            subtitleBusy ||
                                            driveAdoptionMutation.isPending
                                        }
                                        className="inline-flex items-center gap-1.5 rounded border border-gray-200 bg-white px-2 py-1 text-xs font-bold text-gray-700 hover:border-primary hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        <Icon name="folder-open" />{' '}
                                        {__('Choose from Google Drive', 'iarf-network')}
                                    </button>
                                )}
                                <ResourceDocumentOptionsPanel
                                    courseId={mediaCourseId}
                                    scope="course"
                                    primaryTitle={String(att.title || '')}
                                    primaryLibraryItemId={Number(att.library_item_id || 0)}
                                    options={normalizeDocumentOptions(
                                        (att as CourseMaterialFormValue).document_options,
                                    )}
                                    onChange={(next) =>
                                        setSyllabusValue(
                                            `course_materials.${idx}.document_options` as never,
                                            next as never,
                                            { shouldDirty: true },
                                        )
                                    }
                                    disabled={syllabusMutation.isPending}
                                />
                                <ResourceReadingStartsEditor
                                    courseId={mediaCourseId}
                                    resourceId={Number(att.id || 0)}
                                    primaryItemId={Number(att.library_item_id || 0)}
                                    options={normalizeDocumentOptions(att.document_options)}
                                    mediaTracks={mediaTracks}
                                    value={courseMaterials[idx]?.reading_starts || []}
                                    onChange={(value) =>
                                        setSyllabusValue(
                                            `course_materials.${idx}.reading_starts`,
                                            value,
                                            { shouldDirty: true },
                                        )
                                    }
                                    disabled={subtitleBusy || syllabusMutation.isPending}
                                />
                            </div>
                            <button
                                type="button"
                                onClick={() => removeMaterial(idx)}
                                aria-label={
                                    att.title
                                        ? sprintf(__('Remove %s', 'iarf-network'), att.title)
                                        : __('Remove this material', 'iarf-network')
                                }
                                className="text-gray-500 hover:text-red-500 p-2"
                            >
                                <Icon name="trash" />
                            </button>
                        </div>
                    ))}
                </div>
            </div>

            <div className="bg-white p-4 sm:p-8 rounded-xl border border-gray-200 shadow-sm">
                <HeaderRow size="sm" className="mb-4">
                    <h3 className="text-lg font-bold text-gray-800">
                        {courseType === 'webinar'
                            ? __('Webinar Session', 'iarf-network')
                            : courseType === 'series'
                              ? __('Series Schedule', 'iarf-network')
                              : courseType === 'event'
                                ? __('Event Programme & Recordings', 'iarf-network')
                                : __('Syllabus / Sessions', 'iarf-network')}
                    </h3>
                </HeaderRow>
                <span role="status" className="sr-only">
                    {movedText?.message}
                </span>
                {pendingStructure && (
                    <div
                        role="status"
                        className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700"
                    >
                        <span>
                            {pendingStructure.state === 'saving'
                                ? __('The plan is saved. Saving its sections…', 'iarf-network')
                                : sprintf(
                                      __(
                                          'The plan is saved, but its sections are not: %s',
                                          'iarf-network',
                                      ),
                                      pendingStructure.message,
                                  )}
                        </span>
                        {pendingStructure.state === 'failed' && (
                            <button
                                type="button"
                                onClick={() => void retrySections()}
                                className="rounded-lg border border-gray-300 px-3 py-1.5 font-bold text-gray-700 hover:bg-white"
                            >
                                {__('Retry', 'iarf-network')}
                            </button>
                        )}
                    </div>
                )}
                <PlanOutline
                    outline={outline}
                    units={outlineUnits}
                    noun={unitNoun}
                    canAddUnit={courseType !== 'webinar' || fields.length === 0}
                    canDuplicate={courseType !== 'webinar'}
                    onToggle={(unit) => toggleSession(unit.key)}
                    onAddUnit={addUnit}
                    onDuplicate={(unit) => duplicateSession(unit.index, unit.key)}
                    onDelete={(unit) => void deleteUnit(unit)}
                    renderUnit={(unit, header) => (
                        <PlanSession
                            wizard={wizard}
                            unit={unit}
                            header={header}
                            movedText={movedText}
                            onTextMoved={setMovedText}
                        />
                    )}
                />
            </div>
            {planConflict && (
                <div role="alert" className="rounded-xl border border-gray-300 bg-gray-50 p-4">
                    <p className="m-0 font-bold text-gray-800">
                        {planConflict === 'sections'
                            ? __('The sections changed while you were editing', 'iarf-network')
                            : __('This plan changed while you were editing', 'iarf-network')}
                    </p>
                    {planConflict === 'sections' ? (
                        <p className="mb-0 mt-1 text-sm text-gray-600">
                            {__(
                                'The plan is saved, but the sections were changed elsewhere after you opened this page (by another author or an agent), so yours were not saved. Retry in the notice above to replace them with yours, or reload to work on them as they are now; the section changes you made here are then lost.',
                                'iarf-network',
                            )}
                        </p>
                    ) : (
                        <p className="mb-0 mt-1 text-sm text-gray-600">
                            {__(
                                'It was saved elsewhere after you opened this page (by another author, an agent, or a publication finishing), so your changes were not saved and nothing was replaced. Reload to work on the plan as it is now; what you changed here is then lost, so copy anything you want to keep first.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    <div className="mt-3 flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={() => void reloadPlan()}
                            className="rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white"
                        >
                            {__('Discard my changes and reload', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={() => setPlanConflict(null)}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700"
                        >
                            {__('Keep editing', 'iarf-network')}
                        </button>
                    </div>
                </div>
            )}
            <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-2 rounded-xl border border-gray-200 bg-white p-3 shadow-sm">
                <p role="status" className="m-0 mr-auto min-w-0 px-1 text-sm text-gray-500">
                    {planSaveState}
                </p>
                <button
                    type="submit"
                    disabled={directUploadMutation.isPending || subtitleBusy || planSaveBusy}
                    className={`bg-primary text-white px-4 sm:px-8 py-3 rounded-lg font-bold hover:opacity-90 flex items-center gap-2 ${directUploadMutation.isPending || subtitleBusy || planSaveBusy ? 'opacity-50 cursor-not-allowed' : ''}`}
                >
                    {(directUploadMutation.isPending || subtitleBusy || planSaveBusy) && (
                        <Icon name="spinner" className="animate-spin" />
                    )}
                    {directUploadMutation.isPending || subtitleBusy
                        ? __('Uploading...', 'iarf-network')
                        : planSaveBusy
                          ? __('Saving...', 'iarf-network')
                          : __('Save plan', 'iarf-network')}
                </button>
                <button
                    type="button"
                    onClick={() => selectWizardStep(3)}
                    disabled={directUploadMutation.isPending || subtitleBusy || planSaveBusy}
                    className={`bg-white border border-primary text-primary px-3 sm:px-6 py-3 rounded-lg font-bold hover:bg-gray-50 ${directUploadMutation.isPending || subtitleBusy || planSaveBusy ? 'opacity-50 cursor-not-allowed' : ''}`}
                >
                    {__('Next: Settings', 'iarf-network')}
                </button>
            </div>
        </form>
    );
}
