import Zone from './Zone';
import ResourceDocumentOptionsPanel from '../components/ResourceDocumentOptionsPanel';
import ResourceComposer from '../components/ResourceComposer';
import ResourceInstructionsEditor from '../components/ResourceInstructionsEditor';
import ResourceReadingStartsEditor from '../components/ResourceReadingStartsEditor';
import Icon from '../../../../../shared/components/Icon';
import { editorMediaTrack } from '../courseEditorMedia';
import { normalizeDocumentOptions } from '../../../utils/resourceDocumentTranslations';
import { isLinkAttachment } from '../courseWizardShared';
import type { CourseWizardView } from '../courseWizardView';
import type { PlanSessionFrame } from './planSessionFrame';
import type { OutlineUnitView } from './PlanOutline';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

export function PlanSessionMaterials({
    wizard,
    frame,
}: {
    wizard: CourseWizardView;
    frame: PlanSessionFrame;
    unit: OutlineUnitView;
}) {
    const {
        acceptCourseRevision,
        sourceLanguageValue,
        retainResource,
        removeSavedResource,
        registerSyllabus,
        setSyllabusValue,
        createdId,
        courseRevision,
        subtitleBusy,
        setSubtitleBusy,
        mediaCourseId,
        mediaQuery,
        mediaTracks,
        course,
        advanceSyllabusTokenFromWrite,
        syllabusMutation,
        directUploadMutation,
        driveAdoptionMutation,
        openDriveAdoption,
        getYoutubeId,
    } = wizard;
    const { index, fieldKey, syllabusItem, attachments, zoneOpen, toggleZone } = frame;
    return (
        <Zone
            id={`zone-${fieldKey}-materials`}
            title={__('Materials', 'iarf-network')}
            summary={
                attachments.length
                    ? sprintf(
                          _n('%d material', '%d materials', attachments.length, 'iarf-network'),
                          attachments.length,
                      )
                    : __('none yet', 'iarf-network')
            }
            open={zoneOpen('materials')}
            onToggle={() => toggleZone('materials')}
        >
            <div className="flex flex-col">
                <ResourceComposer
                    courseId={mediaCourseId}
                    syllabusId={Number(syllabusItem.id || 0) || null}
                    revision={courseRevision}
                    accessMode={course?.access_mode || 'members'}
                    sourceLanguage={sourceLanguageValue || course?.source_language || 'en'}
                    disabled={subtitleBusy || syllabusMutation.isPending}
                    onSaved={(resource) => retainResource(`items.${index}.attachments`, resource)}
                    onRemoved={(resourceId) =>
                        removeSavedResource(`items.${index}.attachments`, resourceId)
                    }
                    onRevision={(revision, syllabusRevision) => {
                        acceptCourseRevision(revision, createdId);
                        void mediaQuery.refetch();
                        advanceSyllabusTokenFromWrite(syllabusRevision);
                    }}
                    onBusyChange={setSubtitleBusy}
                />
                <div className="space-y-3 flex-1 min-h-[100px]">
                    {attachments.length > 0 ? (
                        attachments.map((att, attIdx) => {
                            const isLink = isLinkAttachment(att);
                            const ytId = getYoutubeId(att.url);
                            return (
                                <div
                                    key={att.id || att._client_key || att.url || att.title}
                                    className="group relative bg-white border border-gray-200 p-4 rounded-lg shadow-sm hover:shadow-md transition-all"
                                >
                                    <input
                                        type="hidden"
                                        {...registerSyllabus(
                                            `items.${index}.attachments.${attIdx}.id`,
                                        )}
                                    />
                                    <input
                                        type="hidden"
                                        {...registerSyllabus(
                                            `items.${index}.attachments.${attIdx}.library_item_id`,
                                        )}
                                    />
                                    <input
                                        type="hidden"
                                        {...registerSyllabus(
                                            `items.${index}.attachments.${attIdx}.library_sync_mode`,
                                        )}
                                    />
                                    <div className="flex gap-4 items-start">
                                        <div className="flex-shrink-0 w-10 h-10 bg-gray-50 rounded-lg flex items-center justify-center border border-gray-100">
                                            <Icon
                                                name={isLink ? 'link' : ytId ? 'youtube' : 'file'}
                                                className={`text-lg ${isLink ? 'text-blue-400' : ytId ? 'text-red-500' : 'text-gray-400'}`}
                                            />
                                        </div>
                                        <div className="flex-1 min-w-0 space-y-2">
                                            <input
                                                value={att.title || ''}
                                                onChange={(e) => {
                                                    const newAtts = [...attachments];
                                                    newAtts[attIdx] = {
                                                        ...newAtts[attIdx],
                                                        title: e.target.value,
                                                    };
                                                    setSyllabusValue(
                                                        `items.${index}.attachments`,
                                                        newAtts,
                                                        {
                                                            shouldDirty: true,
                                                        },
                                                    );
                                                }}
                                                className="w-full bg-gray-50 border border-gray-200 rounded px-2 py-1.5 text-sm font-bold text-gray-800 focus:ring-1 focus:ring-primary focus:border-primary focus:bg-white transition-colors placeholder-gray-400"
                                                placeholder={__('Title', 'iarf-network')}
                                            />
                                            {isLink && (
                                                <input
                                                    value={att.url || ''}
                                                    onChange={(e) => {
                                                        const newAtts = [...attachments];
                                                        newAtts[attIdx] = {
                                                            ...newAtts[attIdx],
                                                            url: e.target.value,
                                                        };
                                                        setSyllabusValue(
                                                            `items.${index}.attachments`,
                                                            newAtts,
                                                            {
                                                                shouldDirty: true,
                                                            },
                                                        );
                                                    }}
                                                    className="w-full bg-white border border-gray-300 rounded px-2 py-1.5 text-xs text-blue-600 font-mono focus:ring-1 focus:ring-primary focus:border-primary transition-colors"
                                                    placeholder={__('https://', 'iarf-network')}
                                                />
                                            )}
                                            <ResourceInstructionsEditor
                                                value={att.description || ''}
                                                onChange={(description) => {
                                                    const next = [...attachments];
                                                    next[attIdx] = {
                                                        ...next[attIdx],
                                                        description,
                                                    };
                                                    setSyllabusValue(
                                                        `items.${index}.attachments`,
                                                        next,
                                                        {
                                                            shouldDirty: true,
                                                        },
                                                    );
                                                }}
                                                disabled={subtitleBusy}
                                            />
                                            {att.id &&
                                                !editorMediaTrack(
                                                    mediaTracks,
                                                    'attachment',
                                                    att.id,
                                                ) && (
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
                                                                __(
                                                                    'Session material',
                                                                    'iarf-network',
                                                                ),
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
                                                        {__(
                                                            'Choose from Google Drive',
                                                            'iarf-network',
                                                        )}
                                                    </button>
                                                )}
                                            <ResourceDocumentOptionsPanel
                                                courseId={mediaCourseId}
                                                scope="session"
                                                primaryTitle={String(att.title || '')}
                                                primaryLibraryItemId={Number(
                                                    att.library_item_id || 0,
                                                )}
                                                options={normalizeDocumentOptions(
                                                    att.document_options,
                                                )}
                                                onChange={(next) => {
                                                    const newAtts = [...attachments];
                                                    newAtts[attIdx] = {
                                                        ...newAtts[attIdx],
                                                        document_options: next,
                                                    };
                                                    setSyllabusValue(
                                                        `items.${index}.attachments`,
                                                        newAtts,
                                                        {
                                                            shouldDirty: true,
                                                        },
                                                    );
                                                }}
                                                disabled={syllabusMutation.isPending}
                                            />
                                            <ResourceReadingStartsEditor
                                                courseId={mediaCourseId}
                                                resourceId={Number(att.id || 0)}
                                                primaryItemId={Number(att.library_item_id || 0)}
                                                options={normalizeDocumentOptions(
                                                    att.document_options,
                                                )}
                                                mediaTracks={mediaTracks}
                                                value={att.reading_starts || []}
                                                onChange={(value) =>
                                                    setSyllabusValue(
                                                        `items.${index}.attachments.${attIdx}.reading_starts`,
                                                        value,
                                                        {
                                                            shouldDirty: true,
                                                        },
                                                    )
                                                }
                                                disabled={
                                                    subtitleBusy || syllabusMutation.isPending
                                                }
                                            />
                                        </div>
                                        <button
                                            type="button"
                                            aria-label={
                                                att.title
                                                    ? sprintf(
                                                          __('Remove %s', 'iarf-network'),
                                                          att.title,
                                                      )
                                                    : __('Remove this material', 'iarf-network')
                                            }
                                            onClick={() => {
                                                const newAtts = [...attachments];
                                                newAtts.splice(attIdx, 1);
                                                setSyllabusValue(
                                                    `items.${index}.attachments`,
                                                    newAtts,
                                                    {
                                                        shouldDirty: true,
                                                    },
                                                );
                                            }}
                                            className="reveal-on-hover group-hover:opacity-100 text-gray-500 hover:text-red-500 transition-opacity p-2"
                                        >
                                            <Icon name="trash" />
                                        </button>
                                    </div>
                                </div>
                            );
                        })
                    ) : (
                        <div className="h-full flex flex-col items-center justify-center text-gray-500 border-2 border-dashed border-gray-200 rounded-xl bg-white/50 py-8">
                            <div className="text-sm">{__('No materials yet', 'iarf-network')}</div>
                        </div>
                    )}
                </div>
            </div>
        </Zone>
    );
}
