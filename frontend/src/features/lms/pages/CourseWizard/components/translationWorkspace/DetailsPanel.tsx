import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import type { Course, CourseLocalization, CourseLocalizationStatus } from '@/types';
import { PublicationStatusCard } from '../CoursePublicationPanel';
import type { TranslationEntityChoice } from '../translationEntityChoices';
import type { useCoursePublication } from '../useCoursePublication';
import SelectedItemFacts from './SelectedItemFacts';

/** The side panel: the language, the review note, the item and the publication. */
export default function DetailsPanel({
    course,
    canManage,
    targetLanguage,
    targetName,
    deliveryLevel,
    selectedEntity,
    currentLocalization,
    status,
    reviewNotes,
    updateReviewNotes,
    publication,
    workingRevision,
    saveState,
    onClose,
    onManageLanguages,
    onManageMedia,
}: {
    course: Course;
    canManage: boolean;
    targetLanguage: string;
    targetName: string;
    deliveryLevel: string | undefined;
    selectedEntity: TranslationEntityChoice;
    currentLocalization: CourseLocalization | undefined;
    status: CourseLocalizationStatus;
    reviewNotes: string;
    updateReviewNotes: (value: string) => void;
    publication: ReturnType<typeof useCoursePublication>;
    workingRevision: number;
    saveState: 'saved' | 'unsaved' | 'syncing' | 'conflict' | 'error';
    onClose: () => void;
    onManageLanguages: () => void;
    onManageMedia: () => void;
}) {
    return (
        <aside className="hover-scrollbar absolute inset-y-0 right-0 z-30 w-[min(22rem,calc(100%_-_3rem))] min-h-0 overflow-y-auto border-l border-gray-200 bg-slate-50 p-4 shadow-2xl xl:relative xl:z-auto xl:w-auto xl:shadow-none">
            <div className="mb-4 flex items-center justify-between gap-2">
                <div className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                    {__('Details & quality', 'iarf-network')}
                </div>
                <button
                    type="button"
                    onClick={onClose}
                    className="rounded p-1 text-gray-500 hover:bg-white hover:text-gray-700"
                    aria-label={__('Hide details panel', 'iarf-network')}
                >
                    <Icon name="xmark" />
                </button>
            </div>
            {targetLanguage && (
                <div className="mb-4 rounded-xl border border-indigo-100 bg-white p-3 shadow-sm">
                    <div className="flex items-start gap-3">
                        <span className="flex h-9 w-9 flex-none items-center justify-center rounded-lg bg-indigo-50 font-bold text-indigo-700">
                            {targetLanguage.toUpperCase()}
                        </span>
                        <div className="min-w-0 flex-1">
                            <div className="font-bold text-gray-900">{targetName}</div>
                            <div className="mt-0.5 text-xs text-gray-500">
                                {deliveryLevel === 'dubbed'
                                    ? __('Text + dubbed audio', 'iarf-network')
                                    : deliveryLevel === 'subtitled'
                                      ? __('Text + subtitles', 'iarf-network')
                                      : deliveryLevel === 'text'
                                        ? __('Translated text', 'iarf-network')
                                        : ''}
                            </div>
                        </div>
                    </div>
                    <div className="mt-3 grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            onClick={onManageLanguages}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-gray-50 px-2 py-2 text-xs font-bold text-gray-700 hover:bg-gray-100"
                        >
                            <Icon name="cog" /> {__('Settings', 'iarf-network')}
                        </button>
                        {canManage && (
                            <button
                                type="button"
                                onClick={onManageMedia}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-2 py-2 text-xs font-bold text-indigo-800 hover:bg-indigo-100"
                            >
                                <Icon name="film" /> {__('Media', 'iarf-network')}
                            </button>
                        )}
                    </div>
                </div>
            )}
            {targetLanguage && (
                <div className="mb-4 rounded-xl border border-gray-200 bg-white p-3">
                    <label className="block text-[11px] font-bold uppercase tracking-wider text-gray-500">
                        {__('Review notes', 'iarf-network')}
                        <textarea
                            value={reviewNotes}
                            onChange={(event) => updateReviewNotes(event.target.value)}
                            rows={3}
                            className="mt-2 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-normal normal-case text-gray-800"
                            placeholder={__('Context for translator or reviewer', 'iarf-network')}
                        />
                    </label>
                </div>
            )}
            <SelectedItemFacts
                selectedEntity={selectedEntity}
                currentLocalization={currentLocalization}
                status={status}
            />
            {canManage && (
                <PublicationStatusCard
                    course={course}
                    publicationStatus={publication.publicationStatus}
                    refreshError={publication.publicationRefreshError}
                    isRefreshing={publication.isRefreshingPublication}
                    onRefresh={publication.refreshPublication}
                    isRetrying={publication.isRetrying}
                    onRetry={publication.retryJob}
                    workingRevision={workingRevision}
                    saveState={saveState}
                    className="mb-4"
                />
            )}
            <div className="rounded-xl border border-blue-100 bg-blue-50 p-3 text-xs leading-4 text-blue-900">
                <strong>{__('Safe publishing', 'iarf-network')}</strong>
                <span className="mt-1 block">
                    {__(
                        'The current public snapshot stays live while drafts are edited. When you publish a new candidate, only its currently approved learner-ready translated units are exposed; the rest falls back to the source language.',
                        'iarf-network',
                    )}
                </span>
            </div>
        </aside>
    );
}
