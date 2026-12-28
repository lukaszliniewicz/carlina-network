import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type {
    ContentLanguage,
    Course,
    CourseLanguageAvailability,
    CourseLocalizationStatus,
} from '@/types';
import {
    languageName,
    normalizeLanguage,
    workflowLabel,
    workflowStyle,
} from '../translationLanguages';
import { deliveryLabel } from './workspaceFormatting';

export type WorkspaceSaveState = 'saved' | 'unsaved' | 'syncing' | 'conflict' | 'error';

/** The header of the item on screen: navigation, language, where it stands and what may be done with it. */
export default function WorkspaceToolbar({
    course,
    forceFullViewport,
    focusMode,
    onToggleFocus,
    outlineOpen,
    onToggleOutline,
    propertiesOpen,
    onToggleProperties,
    sourceName,
    targetName,
    targetLanguage,
    targets,
    registry,
    workingRevision,
    saveState,
    dirty,
    saving,
    status,
    isStale,
    hasLocalization,
    textDirty,
    sourceHashReady,
    isTransitioning,
    canManage,
    canTranslate,
    canEditSourceSubtitles,
    canEdit,
    canSubmit,
    canApprove,
    canPublish,
    isPublishing,
    onExit,
    onSwitchTarget,
    onManageLanguages,
    onOpenSubtitles,
    onShare,
    onSave,
    onTransition,
    onStillCorrect,
    onSendBack,
    onPublish,
}: {
    course: Course;
    forceFullViewport: boolean;
    focusMode: boolean;
    onToggleFocus: () => void;
    outlineOpen: boolean;
    onToggleOutline: () => void;
    propertiesOpen: boolean;
    onToggleProperties: () => void;
    sourceName: string;
    targetName: string;
    targetLanguage: string;
    targets: CourseLanguageAvailability[];
    registry: ContentLanguage[];
    workingRevision: number;
    saveState: WorkspaceSaveState;
    dirty: boolean;
    saving: boolean;
    status: CourseLocalizationStatus;
    isStale: boolean;
    hasLocalization: boolean;
    textDirty: boolean;
    sourceHashReady: boolean;
    isTransitioning: boolean;
    canManage: boolean;
    canTranslate: boolean;
    canEditSourceSubtitles: boolean;
    canEdit: boolean;
    canSubmit: boolean;
    canApprove: boolean;
    canPublish: boolean;
    isPublishing: boolean;
    onExit: () => void;
    onSwitchTarget: (language: string) => void;
    onManageLanguages: () => void;
    onOpenSubtitles: () => void;
    onShare: () => void;
    onSave: () => void;
    onTransition: (status: 'in_review' | 'approved') => void;
    onStillCorrect: () => void;
    onSendBack: () => void;
    onPublish: () => void;
}) {
    return (
        <div className="z-20 flex flex-wrap items-center gap-2 border-b border-gray-200 bg-white/95 px-3 py-2.5 backdrop-blur sm:gap-3 sm:px-4">
            <button
                type="button"
                onClick={onExit}
                className="order-1 inline-flex h-9 flex-none items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-xs font-bold text-gray-600 hover:bg-gray-50 hover:text-primary sm:order-none"
                aria-label={__('Back to course management', 'iarf-network')}
                title={__('Back to course management', 'iarf-network')}
            >
                <Icon name="arrow-left" />{' '}
                <span className="sr-only md:not-sr-only">{__('Management', 'iarf-network')}</span>
            </button>
            {!forceFullViewport && (
                <button
                    type="button"
                    onClick={onToggleFocus}
                    className="order-1 flex h-9 w-9 flex-none items-center justify-center rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50 hover:text-primary sm:order-none"
                    aria-label={
                        focusMode
                            ? __('Exit full-screen workspace', 'iarf-network')
                            : __('Open full-screen workspace', 'iarf-network')
                    }
                    title={
                        focusMode
                            ? __('Exit full screen', 'iarf-network')
                            : __('Open full screen', 'iarf-network')
                    }
                >
                    <Icon name={focusMode ? 'minimize' : 'maximize'} />
                </button>
            )}
            <button
                type="button"
                onClick={onToggleOutline}
                className={`order-1 flex h-9 w-9 flex-none items-center justify-center rounded-lg border text-gray-600 hover:bg-gray-50 sm:order-none ${outlineOpen ? 'border-indigo-200 bg-indigo-50 text-indigo-700' : 'border-gray-300 bg-white'}`}
                aria-label={
                    outlineOpen
                        ? __('Hide course outline', 'iarf-network')
                        : __('Show course outline', 'iarf-network')
                }
                title={
                    outlineOpen
                        ? __('Hide course outline', 'iarf-network')
                        : __('Show course outline', 'iarf-network')
                }
            >
                <Icon name="list" />
            </button>
            <div className="order-1 mr-auto min-w-0 flex-1 sm:order-none sm:min-w-[12rem]">
                <div className="flex min-w-0 items-center gap-2">
                    <div className="truncate text-sm font-bold text-gray-950">{course.title}</div>
                    <span className="hidden rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-indigo-700 sm:inline">
                        {__('Translation workspace', 'iarf-network')}
                    </span>
                </div>
                <div className="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-gray-500">
                    <span>
                        {sourceName} →{' '}
                        {targetLanguage ? targetName : __('Choose a target', 'iarf-network')}
                    </span>
                    <span aria-hidden="true">·</span>
                    <span>
                        {sprintf(
                            /* translators: 1: working revision number. */
                            __('Working revision %1$d', 'iarf-network'),
                            workingRevision,
                        )}
                    </span>
                    <span aria-hidden="true">·</span>
                    <span
                        className={
                            saveState === 'conflict' || saveState === 'error'
                                ? 'font-bold text-red-600'
                                : saveState === 'syncing' || saveState === 'unsaved'
                                  ? 'font-bold text-amber-700'
                                  : 'font-semibold text-green-700'
                        }
                    >
                        {saveState === 'saved'
                            ? __('Draft saved automatically', 'iarf-network')
                            : saveState === 'unsaved'
                              ? __('Saving shortly…', 'iarf-network')
                              : saveState === 'syncing'
                                ? __('Saving draft…', 'iarf-network')
                                : saveState === 'conflict'
                                  ? __('Conflict: choose a version', 'iarf-network')
                                  : __('Draft save failed', 'iarf-network')}
                    </span>
                </div>
            </div>
            <span
                className={`order-1 rounded-full border px-2.5 py-1 text-xs font-bold sm:order-none ${workflowStyle[status] || workflowStyle.draft}`}
            >
                {workflowLabel(status)}
            </span>
            {isStale && (
                <span className="rounded-full border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-bold text-red-700">
                    {__('Source changed', 'iarf-network')}
                </span>
            )}
            {isStale && canEdit && (
                <button
                    type="button"
                    onClick={onStillCorrect}
                    disabled={!sourceHashReady || isTransitioning || saving}
                    className="rounded-full border border-gray-300 bg-white px-2.5 py-1 text-xs font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                >
                    {__('Still correct', 'iarf-network')}
                </button>
            )}
            <div className="order-2 flex w-full min-w-0 items-center gap-2 sm:order-none sm:w-auto">
                {targets.length > 0 && (
                    <label className="flex min-w-0 flex-1 items-center sm:flex-none sm:text-[10px] sm:font-bold sm:uppercase sm:tracking-wide sm:text-gray-500">
                        <span className="sr-only sm:not-sr-only">
                            {__('Target language', 'iarf-network')}
                        </span>
                        <select
                            aria-label={__('Target language', 'iarf-network')}
                            value={targetLanguage}
                            onChange={(event) => onSwitchTarget(event.target.value)}
                            className="min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-2 py-2 text-sm font-semibold normal-case tracking-normal text-gray-800 sm:ml-2 sm:flex-none"
                        >
                            {targets.map((entry) => {
                                const language = normalizeLanguage(entry);
                                const languageEntry = registry.find(
                                    (candidate) => normalizeLanguage(candidate) === language,
                                );
                                return (
                                    <option key={language} value={language}>
                                        {languageEntry
                                            ? languageName(languageEntry)
                                            : language.toUpperCase()}{' '}
                                        {entry.delivery_level
                                            ? ` · ${deliveryLabel(entry.delivery_level)}`
                                            : ''}
                                    </option>
                                );
                            })}
                        </select>
                    </label>
                )}
                {canManage && (
                    <button
                        type="button"
                        onClick={onManageLanguages}
                        className="inline-flex flex-none items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                    >
                        <Icon name="globe" /> {__('Languages', 'iarf-network')}
                    </button>
                )}
            </div>
            {(canManage || canTranslate || canEditSourceSubtitles) && (
                <button
                    type="button"
                    onClick={onOpenSubtitles}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm font-bold text-indigo-800"
                >
                    <Icon name="closed-captioning" /> {__('Subtitles', 'iarf-network')}
                </button>
            )}
            {canManage && (
                <button
                    type="button"
                    onClick={onShare}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-gray-700"
                >
                    <Icon name="share-nodes" /> {__('Share workspace', 'iarf-network')}
                </button>
            )}
            <button
                type="button"
                onClick={onToggleProperties}
                className={`flex h-9 w-9 flex-none items-center justify-center rounded-lg border text-gray-600 hover:bg-gray-50 ${propertiesOpen ? 'border-indigo-200 bg-indigo-50 text-indigo-700' : 'border-gray-300 bg-white'}`}
                aria-label={
                    propertiesOpen
                        ? __('Hide details panel', 'iarf-network')
                        : __('Show details panel', 'iarf-network')
                }
                title={
                    propertiesOpen
                        ? __('Hide details', 'iarf-network')
                        : __('Show details', 'iarf-network')
                }
            >
                <Icon name="sliders" />
            </button>
            <div className="order-3 flex w-full min-w-0 gap-2 sm:order-none sm:w-auto">
                {canEdit && (
                    <button
                        type="button"
                        onClick={onSave}
                        disabled={!targetLanguage || !sourceHashReady || saving || !dirty}
                        className={`inline-flex min-w-0 flex-1 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border px-3 py-2 text-sm font-bold sm:flex-none ${saveState === 'saved' && !dirty ? 'border-green-200 bg-green-50 text-green-700' : 'border-primary bg-white text-primary'} disabled:cursor-default disabled:opacity-100`}
                    >
                        <Icon name={saveState === 'saved' && !dirty ? 'check-circle' : 'save'} />
                        {saving
                            ? __('Saving…', 'iarf-network')
                            : dirty
                              ? __('Save draft', 'iarf-network')
                              : __('Draft saved', 'iarf-network')}
                    </button>
                )}
                {status === 'draft' && canSubmit && (
                    <button
                        type="button"
                        onClick={() => onTransition('in_review')}
                        disabled={
                            !sourceHashReady ||
                            (!hasLocalization && !textDirty) ||
                            isTransitioning ||
                            saving
                        }
                        className="min-w-0 flex-1 whitespace-nowrap rounded-lg bg-amber-500 px-3 py-2 text-sm font-bold text-white disabled:opacity-50 sm:flex-none"
                    >
                        {__('Request review', 'iarf-network')}
                    </button>
                )}
                {status === 'in_review' && canApprove && (
                    <button
                        type="button"
                        onClick={() => onTransition('approved')}
                        disabled={!sourceHashReady || isTransitioning || saving}
                        className="min-w-0 flex-1 whitespace-nowrap rounded-lg bg-blue-600 px-3 py-2 text-sm font-bold text-white disabled:opacity-50 sm:flex-none"
                    >
                        {__('Approve', 'iarf-network')}
                    </button>
                )}
                {status === 'in_review' && canApprove && (
                    <button
                        type="button"
                        onClick={onSendBack}
                        disabled={!sourceHashReady || isTransitioning || saving}
                        className="min-w-0 flex-1 whitespace-nowrap rounded-lg border border-red-200 bg-white px-3 py-2 text-sm font-bold text-red-700 hover:bg-red-50 disabled:opacity-50 sm:flex-none"
                    >
                        {__('Send back', 'iarf-network')}
                    </button>
                )}
                {canPublish && (
                    <button
                        type="button"
                        onClick={onPublish}
                        disabled={isPublishing || saving}
                        className="min-w-0 flex-1 whitespace-nowrap rounded-lg bg-primary px-3 py-2 text-sm font-bold text-white disabled:opacity-50 sm:flex-none"
                    >
                        {isPublishing
                            ? __('Queuing…', 'iarf-network')
                            : __('Publish revision', 'iarf-network')}
                    </button>
                )}
            </div>
        </div>
    );
}
