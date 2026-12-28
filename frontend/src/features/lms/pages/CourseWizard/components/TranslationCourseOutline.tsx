import { useMemo } from 'react';
import type { CourseLocalization } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { TranslationEntityChoice } from './translationEntityChoices';
import { carriesReviewNote } from './translationWorkspace/reviewNote';

type OutlineFilter = 'all' | 'needs_work';

/** A text (lessons plan 6.9) and where its translation into the chosen language stands. */
export type TranslationTextRow = {
    id: number;
    syllabusId: number;
    title: string;
    /** `unknown` until the text's translations have been read. */
    status: 'unknown' | 'missing' | 'draft' | 'in_review' | 'ready';
    stale: boolean;
};
const textDone = (text: TranslationTextRow) => text.status === 'ready' && !text.stale;

type TranslationCourseOutlineProps = {
    entities: TranslationEntityChoice[];
    localizations: CourseLocalization[];
    selectedKey: string;
    activeEntityKey: string;
    languageName: string;
    filter: OutlineFilter;
    onToggleFilter: () => void;
    onSelect: (key: string) => void | Promise<void>;
    texts?: TranslationTextRow[];
    selectedTextId?: number | null;
    onSelectText?: (id: number) => void | Promise<void>;
    /** The sections' headings in this language (P7), when the course has sections. */
    headings?: { total: number; ready: number } | null;
    headingsSelected?: boolean;
    onSelectHeadings?: () => void | Promise<void>;
    /**
     * The server's completion figure for this language: the one number the
     * settings panel shows too. Null for a non-manager, who instead gets
     * `ownProgress` (their own items handed in, plainly worded as theirs).
     */
    completionPercent: number | null;
    /** The reader's own reviewed/total items, or null while loading. */
    ownProgress?: { reviewed: number; total: number } | null;
    onClose: () => void;
};

export default function TranslationCourseOutline({
    entities,
    localizations,
    selectedKey,
    activeEntityKey,
    languageName,
    filter,
    onToggleFilter,
    onSelect,
    texts = [],
    selectedTextId = null,
    onSelectText,
    headings = null,
    headingsSelected = false,
    onSelectHeadings,
    completionPercent,
    ownProgress = null,
    onClose,
}: TranslationCourseOutlineProps) {
    const {
        entityWorkflow,
        total,
        visibleTexts,
        completedCount,
        reviewCount,
        staleCount,
        visibleEntities,
        nextNeedsWork,
    } = useMemo(() => {
        const localizationByEntity = new Map(
            localizations.map((localization) => [
                `${localization.entity_type}:${localization.entity_id}`,
                localization,
            ]),
        );
        const entityWorkflow = (entity: TranslationEntityChoice) => {
            const localization = localizationByEntity.get(entity.key);
            if (!localization)
                return { status: 'missing', stale: false, complete: false, reviewNote: false };
            return {
                status: localization.status || 'draft',
                stale: Boolean(localization.is_stale),
                complete:
                    ['approved', 'published'].includes(localization.status || '') &&
                    !localization.is_stale,
                reviewNote: carriesReviewNote(
                    localization.status || 'draft',
                    localization.review_notes,
                ),
            };
        };
        const completedCount =
            entities.filter((entity) => entityWorkflow(entity).complete).length +
            texts.filter(textDone).length +
            (headings?.ready ?? 0);
        const reviewCount =
            entities.filter((entity) => entityWorkflow(entity).status === 'in_review').length +
            texts.filter((text) => text.status === 'in_review').length;
        const staleCount =
            entities.filter((entity) => entityWorkflow(entity).stale).length +
            texts.filter((text) => text.stale).length;
        const total = entities.length + texts.length + (headings?.total ?? 0);
        const visibleTexts =
            filter === 'needs_work' ? texts.filter((text) => !textDone(text)) : texts;
        // A finished session still shows while one of its texts needs work: the text sits under it.
        const visibleEntities =
            filter === 'needs_work'
                ? entities.filter(
                      (entity) =>
                          !entityWorkflow(entity).complete ||
                          (entity.type === 'syllabus' &&
                              visibleTexts.some((text) => text.syllabusId === entity.id)),
                  )
                : entities;
        const nextNeedsWork =
            entities.find(
                (entity) => !entityWorkflow(entity).complete && entity.key !== activeEntityKey,
            ) || entities.find((entity) => !entityWorkflow(entity).complete);
        return {
            entityWorkflow,
            total,
            visibleTexts,
            completedCount,
            reviewCount,
            staleCount,
            visibleEntities,
            nextNeedsWork,
        };
    }, [entities, localizations, activeEntityKey, filter, texts, headings]);

    return (
        <aside className="absolute inset-y-0 left-0 z-30 flex w-[min(18rem,calc(100%_-_3rem))] min-h-0 flex-col border-r border-gray-200 bg-slate-50 p-3 shadow-2xl xl:relative xl:z-auto xl:w-auto xl:shadow-none">
            <div className="mb-3 rounded-xl border border-indigo-100 bg-white p-3 shadow-sm">
                <div className="flex items-center justify-between gap-2 text-xs">
                    <strong className="text-gray-900">{languageName}</strong>
                    {ownProgress ? (
                        <span className="font-bold text-indigo-700">
                            {sprintf(
                                /* translators: 1: your items handed in for review or beyond, 2: your items in total. */
                                __('%1$d of %2$d of your items reviewed', 'iarf-network'),
                                ownProgress.reviewed,
                                ownProgress.total,
                            )}
                        </span>
                    ) : completionPercent !== null ? (
                        <span className="font-bold text-indigo-700">{completionPercent}%</span>
                    ) : null}
                </div>
                {(ownProgress || completionPercent !== null) && (
                    <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-indigo-100">
                        <div
                            className="h-full rounded-full bg-indigo-600 transition-all"
                            style={{
                                width: `${
                                    ownProgress
                                        ? ownProgress.total
                                            ? Math.floor(
                                                  (ownProgress.reviewed * 100) / ownProgress.total,
                                              )
                                            : 0
                                        : completionPercent
                                }%`,
                            }}
                        />
                    </div>
                )}
                {completionPercent !== null && (
                    <div className="mt-2 flex flex-wrap gap-x-2 text-xs text-gray-500">
                        <span>
                            {sprintf(
                                /* translators: 1: items completed, 2: items in total. */
                                __('%1$d/%2$d approved', 'iarf-network'),
                                completedCount,
                                total,
                            )}
                        </span>
                        {reviewCount > 0 && (
                            <span className="text-amber-700">
                                {sprintf(__('%d in review', 'iarf-network'), reviewCount)}
                            </span>
                        )}
                        {staleCount > 0 && (
                            <span className="text-red-700">
                                {sprintf(__('%d stale', 'iarf-network'), staleCount)}
                            </span>
                        )}
                    </div>
                )}
                {nextNeedsWork && (
                    <button
                        type="button"
                        onClick={() => void onSelect(nextNeedsWork.key)}
                        className="mt-2 inline-flex items-center gap-1 text-xs font-bold text-primary hover:underline"
                    >
                        {__('Next item needing work', 'iarf-network')} <Icon name="arrow-right" />
                    </button>
                )}
            </div>
            <div className="mb-2 flex items-center justify-between gap-2">
                <div className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                    {__('Course outline', 'iarf-network')}
                </div>
                <div className="flex items-center gap-1">
                    <button
                        type="button"
                        onClick={onToggleFilter}
                        className={`rounded-full px-2 py-1 text-xs font-bold ${filter === 'needs_work' ? 'bg-indigo-100 text-indigo-800' : 'text-gray-500 hover:bg-white'}`}
                    >
                        {filter === 'needs_work'
                            ? __('Needs work', 'iarf-network')
                            : __('All items', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        onClick={() => onClose()}
                        className="rounded p-1 text-gray-500 hover:bg-white hover:text-gray-700"
                        aria-label={__('Hide course outline', 'iarf-network')}
                    >
                        <Icon name="xmark" />
                    </button>
                </div>
            </div>
            <div className="hover-scrollbar min-h-0 flex-1 space-y-1 overflow-y-auto pr-1">
                {headings && (filter === 'all' || headings.ready < headings.total) && (
                    <button
                        type="button"
                        onClick={() => void onSelectHeadings?.()}
                        aria-current={headingsSelected ? 'true' : undefined}
                        className={`flex w-full items-center gap-2 rounded-lg px-2 py-2 text-left text-sm transition-colors ${headingsSelected ? 'bg-indigo-100 font-bold text-indigo-950 shadow-sm' : 'text-gray-700 hover:bg-white'}`}
                    >
                        <Icon name="layer-group" className="flex-shrink-0 text-xs text-gray-400" />
                        <span className="min-w-0 flex-1">
                            <span className="block truncate">
                                {__('Section headings', 'iarf-network')}
                            </span>
                            <span className="block truncate text-[11px] font-normal uppercase tracking-wide text-gray-500">
                                {sprintf(
                                    /* translators: 1: section headings ready in this language, 2: section headings in the course. */
                                    __('%1$d of %2$d ready', 'iarf-network'),
                                    headings.ready,
                                    headings.total,
                                )}
                            </span>
                        </span>
                        {headings.ready === headings.total ? (
                            <Icon
                                name="check-circle"
                                className="flex-none text-xs text-green-600"
                                aria-label={__('Ready', 'iarf-network')}
                            />
                        ) : headings.ready > 0 ? (
                            <span
                                className="h-2 w-2 flex-none rounded-full bg-blue-400"
                                title={__('Draft', 'iarf-network')}
                            />
                        ) : (
                            <span
                                className="h-2 w-2 flex-none rounded-full border border-gray-300 bg-white"
                                title={__('Not started', 'iarf-network')}
                            />
                        )}
                    </button>
                )}
                {visibleEntities.map((entity) => {
                    const workflow = entityWorkflow(entity);
                    const entityTexts =
                        entity.type === 'syllabus'
                            ? visibleTexts.filter((text) => text.syllabusId === entity.id)
                            : [];
                    return (
                        <div key={entity.key} className="space-y-1">
                            <button
                                type="button"
                                onClick={() => void onSelect(entity.key)}
                                className={`group flex w-full items-center gap-2 rounded-lg px-2 py-2 text-left text-sm transition-colors ${selectedKey === entity.key && selectedTextId === null && !headingsSelected ? 'bg-indigo-100 font-bold text-indigo-950 shadow-sm' : 'text-gray-700 hover:bg-white'}`}
                                style={{ paddingLeft: `${0.5 + entity.depth * 1.1}rem` }}
                            >
                                <Icon
                                    name={
                                        entity.type === 'attachment'
                                            ? 'file'
                                            : entity.depth
                                              ? 'calendar'
                                              : 'book'
                                    }
                                    className="flex-shrink-0 text-xs text-gray-400"
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate">{entity.title}</span>
                                    <span className="block truncate text-[11px] font-normal uppercase tracking-wide text-gray-500">
                                        {entity.kind}
                                    </span>
                                </span>
                                {workflow.reviewNote && (
                                    <Icon
                                        name="comments"
                                        className="flex-none text-xs text-amber-600"
                                        aria-label={__('Review notes', 'iarf-network')}
                                    />
                                )}
                                {workflow.complete ? (
                                    <Icon
                                        name="check-circle"
                                        className="flex-none text-xs text-green-600"
                                    />
                                ) : workflow.stale ? (
                                    <Icon
                                        name="triangle-exclamation"
                                        className="flex-none text-xs text-red-600"
                                    />
                                ) : workflow.status === 'in_review' ? (
                                    <span
                                        className="h-2 w-2 flex-none rounded-full bg-amber-400"
                                        title={__('In review', 'iarf-network')}
                                    />
                                ) : workflow.status === 'draft' ? (
                                    <span
                                        className="h-2 w-2 flex-none rounded-full bg-blue-400"
                                        title={__('Draft', 'iarf-network')}
                                    />
                                ) : (
                                    <span
                                        className="h-2 w-2 flex-none rounded-full border border-gray-300 bg-white"
                                        title={__('Not started', 'iarf-network')}
                                    />
                                )}
                            </button>
                            {entityTexts.map((text) => (
                                <button
                                    key={`page:${text.id}`}
                                    type="button"
                                    onClick={() => void onSelectText?.(text.id)}
                                    aria-current={selectedTextId === text.id ? 'true' : undefined}
                                    className={`flex w-full items-center gap-2 rounded-lg px-2 py-2 text-left text-sm transition-colors ${selectedTextId === text.id ? 'bg-indigo-100 font-bold text-indigo-950 shadow-sm' : 'text-gray-700 hover:bg-white'}`}
                                    style={{ paddingLeft: `${0.5 + (entity.depth + 1) * 1.1}rem` }}
                                >
                                    <Icon
                                        name="file-lines"
                                        className="flex-shrink-0 text-xs text-gray-400"
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate">{text.title}</span>
                                        <span className="block truncate text-[11px] font-normal uppercase tracking-wide text-gray-500">
                                            {__('Text', 'iarf-network')}
                                        </span>
                                    </span>
                                    {textDone(text) ? (
                                        <Icon
                                            name="check-circle"
                                            className="flex-none text-xs text-green-600"
                                            aria-label={__('Ready', 'iarf-network')}
                                        />
                                    ) : text.stale ? (
                                        <Icon
                                            name="triangle-exclamation"
                                            className="flex-none text-xs text-red-600"
                                            aria-label={__(
                                                'The source has changed',
                                                'iarf-network',
                                            )}
                                        />
                                    ) : text.status === 'unknown' ? (
                                        <span className="h-2 w-2 flex-none" aria-hidden="true" />
                                    ) : text.status === 'in_review' ? (
                                        <span
                                            className="h-2 w-2 flex-none rounded-full bg-amber-400"
                                            title={__('In review', 'iarf-network')}
                                        />
                                    ) : text.status === 'draft' ? (
                                        <span
                                            className="h-2 w-2 flex-none rounded-full bg-blue-400"
                                            title={__('Draft', 'iarf-network')}
                                        />
                                    ) : (
                                        <span
                                            className="h-2 w-2 flex-none rounded-full border border-gray-300 bg-white"
                                            title={__('Not started', 'iarf-network')}
                                        />
                                    )}
                                </button>
                            ))}
                        </div>
                    );
                })}
                {!visibleEntities.length && (
                    <div className="rounded-lg border border-dashed border-green-200 bg-green-50 p-4 text-center text-xs font-medium text-green-800">
                        {__('Everything is approved and current.', 'iarf-network')}
                    </div>
                )}
            </div>
        </aside>
    );
}
