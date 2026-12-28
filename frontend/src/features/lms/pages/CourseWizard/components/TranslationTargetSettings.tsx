import type { ContentLanguage, CourseDeliveryLevel, CourseLanguageAvailability } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import {
    normalizeLanguage,
    languageName,
    workflowLabel,
    workflowStyle,
} from './translationLanguages';
import type { TargetLanguageEdit } from './useTranslationTargetDraft';
import TranslationAssigneeSelect from './TranslationAssigneeSelect';

type Props = {
    configuredTargets: CourseLanguageAvailability[];
    registry: ContentLanguage[];
    courseId: number;
    targetLanguage: string;
    targetEdits: Record<string, TargetLanguageEdit>;
    canManage: boolean;
    isPending: boolean;
    updateTargetEdit: (language: string, updates: Partial<TargetLanguageEdit>) => void;
    switchTarget: (language: string) => Promise<void>;
    saveTarget: (language: string) => void;
    removeTarget: (language: string) => void;
};

export default function TranslationTargetSettings({
    configuredTargets,
    registry,
    courseId,
    targetLanguage,
    targetEdits,
    canManage,
    isPending,
    updateTargetEdit,
    switchTarget,
    saveTarget,
    removeTarget,
}: Props) {
    return (
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
            {configuredTargets.map((entry) => {
                const language = normalizeLanguage(entry);
                const languageEntry = registry.find(
                    (candidate) => normalizeLanguage(candidate) === language,
                );
                const edit = targetEdits[language] || {
                    delivery_level: entry.delivery_level || 'text',
                    translator_user_id: Number(entry.translator_user_id || 0),
                    reviewer_user_id: Number(entry.reviewer_user_id || 0),
                };
                const translatedSessions = Number(entry.translated_session_count || 0);
                const sourceRecordings = Number(entry.source_recording_count || 0);
                const translatedRecordings = Number(entry.translated_recording_count || 0);
                const learnerRequirementMet = entry.has_translated_session === true;
                const learnerStatus = learnerRequirementMet
                    ? entry.status === 'published'
                        ? __('Learner-visible', 'iarf-network')
                        : __('Ready after publication', 'iarf-network')
                    : translatedSessions > 0 && sourceRecordings > 0 && translatedRecordings === 0
                      ? __('Needs subtitles or dubbed audio', 'iarf-network')
                      : __('Needs a complete approved session', 'iarf-network');
                const updateEdit = (updates: Partial<typeof edit>) =>
                    updateTargetEdit(language, updates);
                return (
                    <article
                        key={language}
                        className={`rounded-xl border bg-white p-4 shadow-sm ${language === targetLanguage ? 'border-indigo-300 ring-2 ring-indigo-100' : 'border-gray-200'}`}
                    >
                        <div className="mb-3 flex items-start gap-3">
                            <button
                                type="button"
                                onClick={() => void switchTarget(language)}
                                className="flex h-10 w-10 flex-none items-center justify-center rounded-xl bg-indigo-50 text-sm font-bold uppercase text-indigo-700"
                            >
                                {language}
                            </button>
                            <div className="min-w-0 flex-1">
                                <div className="font-bold text-gray-950">
                                    {languageEntry
                                        ? languageName(languageEntry)
                                        : language.toUpperCase()}
                                </div>
                                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span
                                        className={`rounded-full px-2 py-0.5 text-xs font-bold ${workflowStyle[entry.status || 'draft'] || workflowStyle.draft}`}
                                    >
                                        {workflowLabel(entry.status || 'draft')}
                                    </span>
                                    {canManage && (
                                        <span className="text-xs font-semibold text-gray-500">
                                            {sprintf(
                                                /* translators: 1: completion percentage. */
                                                __('Course text: %1$d%%', 'iarf-network'),
                                                Number(entry.completion_percent || 0),
                                            )}
                                        </span>
                                    )}
                                </div>
                                <div
                                    className={`mt-2 text-xs font-bold ${learnerRequirementMet ? 'text-emerald-700' : 'text-amber-700'}`}
                                >
                                    <Icon
                                        name={
                                            learnerRequirementMet
                                                ? 'check-circle'
                                                : 'exclamation-circle'
                                        }
                                        className="mr-1"
                                    />{' '}
                                    {learnerStatus}
                                </div>
                                <div className="mt-0.5 text-xs leading-4 text-gray-500">
                                    {sprintf(
                                        /* translators: 1: number of translated sessions in this language. */
                                        _n(
                                            '%1$d translated session',
                                            '%1$d translated sessions',
                                            translatedSessions,
                                            'iarf-network',
                                        ),
                                        translatedSessions,
                                    )}
                                    {sourceRecordings > 0
                                        ? sprintf(
                                              /* translators: 1: source recordings localized, 2: source recordings in total. */
                                              __(
                                                  ' · %1$d/%2$d source recordings localized',
                                                  'iarf-network',
                                              ),
                                              translatedRecordings,
                                              sourceRecordings,
                                          )
                                        : __(' · no source recordings to localize', 'iarf-network')}
                                </div>
                            </div>
                        </div>
                        {canManage ? (
                            <>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                    <label className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                        {__('Delivery', 'iarf-network')}
                                        <select
                                            value={edit.delivery_level}
                                            onChange={(event) =>
                                                updateEdit({
                                                    delivery_level: event.target
                                                        .value as CourseDeliveryLevel,
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-2 py-2 text-xs font-normal normal-case tracking-normal text-gray-800"
                                        >
                                            <option value="text">
                                                {__('Text', 'iarf-network')}
                                            </option>
                                            <option value="subtitled">
                                                {__('Subtitled', 'iarf-network')}
                                            </option>
                                            <option value="dubbed">
                                                {__('Dubbed', 'iarf-network')}
                                            </option>
                                        </select>
                                    </label>
                                    <TranslationAssigneeSelect
                                        courseId={courseId}
                                        label={__('Translator', 'iarf-network')}
                                        value={edit.translator_user_id}
                                        onChange={(userId) =>
                                            updateEdit({ translator_user_id: userId })
                                        }
                                        emptyLabel={__('Unassigned', 'iarf-network')}
                                        enabled={canManage}
                                        compact
                                    />
                                    <TranslationAssigneeSelect
                                        courseId={courseId}
                                        label={__('Reviewer', 'iarf-network')}
                                        value={edit.reviewer_user_id}
                                        onChange={(userId) =>
                                            updateEdit({ reviewer_user_id: userId })
                                        }
                                        emptyLabel={__('Unassigned', 'iarf-network')}
                                        enabled={canManage}
                                        compact
                                    />
                                </div>
                                <div className="mt-3 flex gap-2 border-t border-gray-100 pt-3">
                                    <button
                                        type="button"
                                        onClick={() => void saveTarget(language)}
                                        disabled={isPending}
                                        className="flex-1 rounded-lg bg-indigo-600 px-3 py-2 text-xs font-bold text-white disabled:opacity-50"
                                    >
                                        {__('Save settings', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => void removeTarget(language)}
                                        disabled={isPending}
                                        className="rounded-lg border border-red-200 px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                                    >
                                        {__('Disable', 'iarf-network')}
                                    </button>
                                </div>
                            </>
                        ) : (
                            <p className="text-xs text-gray-500">
                                {__('Your assigned translation language.', 'iarf-network')}
                            </p>
                        )}
                    </article>
                );
            })}
        </div>
    );
}
