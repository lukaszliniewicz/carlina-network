import { useState } from 'react';
import Icon from '../../../shared/components/Icon';
import type { CourseMaterial } from '@/types';
import {
    asSafeHttpUrl,
    chooseDocumentChoice,
    describeChoiceLanguages,
    formatHumanLanguageList,
    getAccessibleVersions,
    getChoiceItemId,
    getChoiceVersionActions,
    getTranslators,
    humanLanguageName,
    isSafeHttpUrl,
    type LearnerDocumentChoice,
    type LibraryDocumentVersion,
} from '../utils/resourceDocumentTranslations';
import { courseContentLanguageMatches } from '../pages/CourseView/contentLanguagePreference';
import { getReaderUrl, withCurrentRestNonce } from '../utils/materialReader';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface MaterialCardProps {
    att: CourseMaterial;
    isGlobal?: boolean;
}

/** Parse descriptions inertly: no executable markup or media fetches in a row. */
const materialDescriptionText = (value: unknown): string => {
    const raw = String(value ?? '').trim();
    if (!raw) return '';
    if (typeof document === 'undefined') {
        return raw
            .replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/gi, '')
            .replace(/<[^>]+>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }
    const template = document.createElement('template');
    template.innerHTML = raw;
    template.content
        .querySelectorAll('script, style, iframe, object, embed')
        .forEach((node) => node.remove());
    template.content
        .querySelectorAll('p, div, li, br, h1, h2, h3, h4, tr')
        .forEach((node) => node.append(' '));
    return (template.content.textContent || '').replace(/\s+/g, ' ').trim();
};

const formatLabel = (version: LibraryDocumentVersion | null): string => {
    const type = String(version?.file_type || '').trim();
    return type ? type.toUpperCase() : __('File', 'iarf-network');
};

const choiceLabels = (choices: LearnerDocumentChoice[]): Map<number, string> => {
    const base = choices.map((choice) => describeChoiceLanguages(choice));
    const candidates = choices.map((choice, index) => {
        if (base.filter((label) => label === base[index]).length === 1) return base[index];
        const qualifier =
            choice.edition_label ||
            getTranslators(choice).join(', ') ||
            choice.label ||
            choice.title;
        return qualifier ? `${base[index]} · ${qualifier}` : base[index];
    });
    return new Map(
        choices.map((choice, index) => {
            // Even bibliographically identical editions remain separately selectable.
            const duplicateCount = candidates.filter((label) => label === candidates[index]).length;
            const ordinal = candidates
                .slice(0, index + 1)
                .filter((label) => label === candidates[index]).length;
            return [
                getChoiceItemId(choice),
                duplicateCount > 1
                    ? sprintf(
                          /* translators: 1: the language and edition of the document, 2: the number of this copy of the edition. */
                          __('%1$s · Edition %2$d', 'iarf-network'),
                          candidates[index],
                          ordinal,
                      )
                    : candidates[index],
            ];
        }),
    );
};

const TranslatedMaterialCard = ({ att }: { att: CourseMaterial }) => {
    const choices = Array.isArray(att.document_choices) ? att.document_choices : [];
    const [explicitId, setExplicitId] = useState<number | null>(null);
    const [formatPick, setFormatPick] = useState<{ itemId: number; versionId: number } | null>(
        null,
    );
    const validExplicitId =
        explicitId !== null &&
        choices.some(
            (choice) => getChoiceItemId(choice) === explicitId && choice.available !== false,
        )
            ? explicitId
            : null;
    const resolved = chooseDocumentChoice(
        {
            choices,
            selected_document_item_id: att.selected_document_item_id,
            document_requested_language: att.document_requested_language,
            document_fallback_used: att.document_fallback_used,
            document_selection_reason: att.document_selection_reason,
        },
        { library_item_id: att.library_item_id },
        validExplicitId,
    );
    const active =
        choices.find((choice) => getChoiceItemId(choice) === Number(resolved.activeItemId)) ||
        choices[0];
    const activeId = active ? getChoiceItemId(active) : 0;
    const accessibleVersions = active?.available === false ? [] : getAccessibleVersions(active);
    const validFormatPick =
        formatPick?.itemId === activeId &&
        accessibleVersions.some((version) => Number(version.id) === formatPick.versionId)
            ? formatPick
            : null;
    if (!active) return null;

    const actions = getChoiceVersionActions(
        active.available === false ? null : active,
        validFormatPick ? [validFormatPick.versionId] : [],
        att.document_requested_language,
    );
    const openUrl = withCurrentRestNonce(
        actions.readerUrl || actions.downloadUrl || actions.externalUrl,
    );
    const downloadUrl = withCurrentRestNonce(actions.downloadUrl);
    const hasFile = Boolean(actions.version && openUrl && active.available !== false);
    const languageCodes = actions.version ? actions.version.language_codes : active.language_codes;
    const languages =
        formatHumanLanguageList(languageCodes) || __('Language not listed', 'iarf-network');
    const format = formatLabel(actions.version);
    const requested = String(att.document_requested_language || '')
        .trim()
        .toLowerCase();
    // Same rule as the course language: an "en-US" reader is not told that a
    // file in "en" or "en-GB" is a fallback.
    const matchesRequest = (languageCodes || []).some((code) =>
        courseContentLanguageMatches(code, requested),
    );
    const showFallback =
        hasFile && requested && !matchesRequest && validExplicitId === null && !validFormatPick;
    const description = materialDescriptionText(att.description);
    const translators = getTranslators(active);
    const caveat =
        active.suitability === 'assignment_subset'
            ? __('Selected pages only', 'iarf-network')
            : active.suitability === 'supplementary'
              ? __('Additional reading', 'iarf-network')
              : '';
    const permalink = asSafeHttpUrl(active.permalink);
    const labels = choiceLabels(choices);
    const showDetails = Boolean(
        active.edition_label ||
        translators.length ||
        active.scope_note ||
        (!active.is_primary && active.title && active.title !== att.title),
    );
    const actionLabel = actions.readerUrl
        ? __('Read', 'iarf-network')
        : actions.downloadUrl
          ? __('Download', 'iarf-network')
          : __('Open external copy', 'iarf-network');
    const downloadName = sprintf(
        /* translators: 1: resource title, 2: the languages it is available in, 3: the file format. */
        __('Download %1$s in %2$s (%3$s)', 'iarf-network'),
        att.title,
        languages,
        format,
    );
    const openName = actions.readerUrl
        ? sprintf(
              /* translators: 1: resource title, 2: the languages it is available in, 3: the file format. */
              __('Read %1$s in %2$s (%3$s)', 'iarf-network'),
              att.title,
              languages,
              format,
          )
        : actions.downloadUrl
          ? downloadName
          : sprintf(
                /* translators: 1: resource title, 2: the languages it is available in, 3: the file format. */
                __('Open external copy %1$s in %2$s (%3$s)', 'iarf-network'),
                att.title,
                languages,
                format,
            );
    const choiceText = (choice: LearnerDocumentChoice): string => {
        const label = labels.get(getChoiceItemId(choice)) || '';
        return choice.available === false
            ? sprintf(
                  /* translators: %s: the language and edition of a document. */
                  __('%s (unavailable)', 'iarf-network'),
                  label,
              )
            : label;
    };
    const selectChoice = (itemId: number) => {
        setExplicitId(itemId);
        setFormatPick(null);
    };

    return (
        <div className="flex w-full min-w-0 flex-col" data-course-resource={att.id}>
            <div className="flex w-full items-stretch">
                {hasFile ? (
                    <a
                        href={openUrl}
                        target={actions.readerUrl || !actions.downloadUrl ? '_blank' : '_self'}
                        rel="noopener noreferrer"
                        aria-label={openName}
                        className="group flex min-w-0 flex-1 items-center gap-3 px-3 py-3 text-left transition-colors hover:bg-gray-50 focus:outline-none focus-visible:bg-blue-50 focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-inset"
                    >
                        <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-gray-200 bg-gray-50 text-sm text-primary">
                            <Icon
                                name={
                                    actions.readerUrl
                                        ? 'book-open'
                                        : actions.downloadUrl
                                          ? 'file-lines'
                                          : 'arrow-up-right-from-square'
                                }
                            />
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="line-clamp-2 text-sm font-semibold text-gray-900 group-hover:text-primary">
                                {att.title}
                            </div>
                            {description && (
                                <div className="mt-0.5 line-clamp-2 text-xs text-gray-500">
                                    {description}
                                </div>
                            )}
                            <div className="mt-1 text-xs text-gray-500">
                                {languages}
                                {actions.version?.file_type ? ` · ${format}` : ''}
                            </div>
                        </div>
                        <span className="shrink-0 text-xs font-semibold text-primary">
                            {actionLabel}
                        </span>
                    </a>
                ) : (
                    <div className="min-w-0 flex-1 px-3 py-3">
                        <div className="text-sm font-semibold text-gray-900">{att.title}</div>
                        <p role="status" className="mt-1 text-xs text-gray-500">
                            {active.available === false
                                ? __('This resource is currently unavailable.', 'iarf-network')
                                : __('No file is available here.', 'iarf-network')}
                        </p>
                        {permalink && (
                            <a
                                href={permalink}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="mt-1 inline-flex min-h-11 items-center text-sm text-primary hover:underline"
                            >
                                {__('View in the Library', 'iarf-network')}
                            </a>
                        )}
                    </div>
                )}
                {hasFile && actions.readerUrl && downloadUrl && (
                    <a
                        href={downloadUrl}
                        aria-label={downloadName}
                        title={downloadName}
                        className="flex min-h-11 min-w-11 shrink-0 items-center justify-center gap-2 border-l border-gray-200 px-3 text-sm text-gray-500 transition-colors hover:bg-gray-50 hover:text-primary focus:outline-none focus-visible:bg-blue-50 focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-inset"
                    >
                        <Icon name="download" />
                        <span className="hidden text-xs font-semibold sm:inline">
                            {__('Download', 'iarf-network')}
                        </span>
                    </a>
                )}
            </div>
            {actions.version?.reading_start_label && (
                <p className="px-3 pb-2 text-xs text-gray-600">
                    {sprintf(
                        /* translators: %s: where the assigned reading starts in the document. */
                        __('Starts at: %s', 'iarf-network'),
                        actions.version.reading_start_label,
                    )}
                </p>
            )}
            {actions.version?.reading_start_status === 'needs_review' && (
                <p role="status" className="px-3 pb-2 text-xs text-amber-800">
                    {__(
                        "The assigned reading position needs an instructor's review. You can still download the document.",
                        'iarf-network',
                    )}
                </p>
            )}
            {caveat && hasFile && (
                <p className="px-3 pb-2 text-xs text-gray-600">
                    {caveat}
                    {active.scope_note ? `: ${active.scope_note}` : '.'}
                </p>
            )}
            {choices.length > 1 && (
                <div className="min-w-0 px-3 pb-2">
                    {choices.length > 4 ? (
                        <label className="block text-xs font-semibold text-gray-600">
                            {__('Language', 'iarf-network')}
                            <select
                                aria-label={__('Language', 'iarf-network')}
                                value={String(activeId)}
                                onChange={(event) => selectChoice(Number(event.target.value))}
                                className="mt-1 min-h-11 w-full min-w-0 rounded border border-gray-300 bg-white px-2 text-sm"
                            >
                                {choices.map((choice) => (
                                    <option
                                        key={getChoiceItemId(choice)}
                                        value={getChoiceItemId(choice)}
                                        disabled={choice.available === false}
                                    >
                                        {choiceText(choice)}
                                    </option>
                                ))}
                            </select>
                        </label>
                    ) : (
                        <div
                            role="group"
                            aria-label={__('Language', 'iarf-network')}
                            className="flex flex-wrap gap-1.5"
                        >
                            {choices.map((choice) => (
                                <button
                                    key={getChoiceItemId(choice)}
                                    type="button"
                                    disabled={choice.available === false}
                                    aria-pressed={getChoiceItemId(choice) === activeId}
                                    onClick={() => selectChoice(getChoiceItemId(choice))}
                                    className={`min-h-11 min-w-11 max-w-full rounded-lg border px-3 py-2 text-left text-xs font-semibold break-words focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 disabled:opacity-50 ${getChoiceItemId(choice) === activeId ? 'border-primary bg-blue-50 text-primary' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'}`}
                                >
                                    {choiceText(choice)}
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            )}
            {accessibleVersions.length > 1 && hasFile && (
                <label className="flex flex-wrap items-center gap-2 px-3 pb-2 text-xs font-semibold text-gray-600">
                    {__('Format', 'iarf-network')}
                    <select
                        aria-label={__('Format', 'iarf-network')}
                        value={String(actions.version?.id || '')}
                        onChange={(event) =>
                            setFormatPick({
                                itemId: activeId,
                                versionId: Number(event.target.value),
                            })
                        }
                        className="min-h-11 min-w-0 max-w-full rounded border border-gray-300 bg-white px-2 text-sm font-normal"
                    >
                        {accessibleVersions.map((version, index) => (
                            <option key={version.id} value={version.id}>
                                {formatLabel(version)}
                                {version.language_codes?.length
                                    ? ` · ${formatHumanLanguageList(version.language_codes)}`
                                    : ''}
                                {version.label
                                    ? ` · ${version.label}`
                                    : accessibleVersions.filter(
                                            (candidate) =>
                                                candidate.file_type === version.file_type,
                                        ).length > 1
                                      ? [
                                            ' · ',
                                            sprintf(
                                                /* translators: %d: the number of this copy of the same file format. */
                                                __('Copy %d', 'iarf-network'),
                                                index + 1,
                                            ),
                                        ]
                                      : ''}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {showFallback && (
                <p role="status" className="px-3 pb-2 text-xs text-gray-500">
                    {sprintf(
                        /* translators: 1: the requested language, 2: the languages the file is available in. */
                        __('%1$s is not available for this file. Showing %2$s.', 'iarf-network'),
                        humanLanguageName(requested),
                        languages,
                    )}
                </p>
            )}
            {showDetails && (
                <details className="px-3 pb-2 text-xs text-gray-600">
                    <summary className="cursor-pointer py-2 text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                        {__('About this edition', 'iarf-network')}
                    </summary>
                    <div className="space-y-1 pb-1">
                        {active.title && active.title !== att.title && <p>{active.title}</p>}
                        {active.edition_label && <p>{active.edition_label}</p>}
                        {translators.length > 0 && (
                            <p>
                                {sprintf(
                                    /* translators: %s: comma-separated list of translators. */
                                    __('Translated by %s', 'iarf-network'),
                                    translators.join(', '),
                                )}
                            </p>
                        )}
                        {!caveat && active.scope_note && <p>{active.scope_note}</p>}
                        {permalink && hasFile && (
                            <p>
                                <a
                                    href={permalink}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="text-primary hover:underline"
                                >
                                    {__('View in the Library', 'iarf-network')}
                                </a>
                            </p>
                        )}
                    </div>
                </details>
            )}
        </div>
    );
};

const MaterialCard = ({ att, isGlobal = false }: MaterialCardProps) => {
    const rawMaterialUrl = att.download_url || att.url || '';
    const readerUrl = getReaderUrl(att);
    const isProtectedDownload =
        rawMaterialUrl.includes('/iarf-lms/v1/courses/') ||
        rawMaterialUrl.includes('/free-library/v1/downloads/');
    const isLink = typeof att.url === 'string' && !isProtectedDownload && isSafeHttpUrl(att.url);
    const materialUrl =
        att.download_available === false && !isLink ? '' : withCurrentRestNonce(rawMaterialUrl);
    const target = readerUrl || isLink ? '_blank' : '_self';
    const description = materialDescriptionText(att.description);
    const closed = (reason: string) => (
        <div className="px-3 py-3">
            <div className="text-sm font-semibold text-gray-900">{att.title}</div>
            {description && <div className="mt-0.5 text-xs text-gray-500">{description}</div>}
            <p role="status" className="mt-1 text-xs text-gray-500">
                {reason}
            </p>
        </div>
    );
    if (att.members_only)
        return closed(__('This file is for members. Please sign in to open it.', 'iarf-network'));
    if (Array.isArray(att.document_choices) && att.document_choices.length > 0) {
        const eligibilityKey = att.document_choices
            .map(
                (choice) =>
                    `${getChoiceItemId(choice)}:${choice.available !== false}:${choice.versions.map((version) => version.id).join(',')}`,
            )
            .join(';');
        return <TranslatedMaterialCard key={`${att.id}:${eligibilityKey}`} att={att} />;
    }
    const downloadTitle = sprintf(
        /* translators: %s: resource title. */
        __('Download %s', 'iarf-network'),
        att.title,
    );
    if (!readerUrl && !materialUrl)
        return closed(__('This resource is currently unavailable.', 'iarf-network'));
    return (
        <div className="flex w-full items-stretch" data-course-resource={att.id}>
            <a
                href={readerUrl || materialUrl}
                target={target}
                rel="noopener noreferrer"
                className="group flex min-w-0 flex-1 items-center gap-3 px-3 py-3 text-left transition-colors hover:bg-gray-50 focus:outline-none focus-visible:bg-blue-50 focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-inset"
            >
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-gray-200 bg-gray-50 text-sm text-primary">
                    <Icon
                        name={readerUrl || isGlobal ? 'book-open' : isLink ? 'link' : 'file-lines'}
                    />
                </div>
                <div className="min-w-0 flex-1">
                    <div className="line-clamp-2 text-sm font-semibold text-gray-900 group-hover:text-primary">
                        {att.title}
                    </div>
                    {description && (
                        <div className="mt-0.5 line-clamp-2 text-xs text-gray-500">
                            {description}
                        </div>
                    )}
                    {att.reading_start_label && (
                        <p className="mt-1 text-xs text-gray-600">
                            {sprintf(
                                /* translators: %s: where the assigned reading starts in the document. */
                                __('Starts at: %s', 'iarf-network'),
                                att.reading_start_label,
                            )}
                        </p>
                    )}
                    {att.reading_start_status === 'needs_review' && (
                        <p role="status" className="mt-1 text-xs text-amber-800">
                            {__(
                                "The assigned reading position needs an instructor's review.",
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {readerUrl && (
                        <span className="sr-only">
                            {__('Opens the Library reader in a new tab.', 'iarf-network')}
                        </span>
                    )}
                </div>
                <span className="shrink-0 text-xs font-semibold text-primary">
                    {readerUrl
                        ? sprintf(
                              /* translators: %s: the file format, for example PDF. */
                              __('Read %s', 'iarf-network'),
                              att.reader_format?.toUpperCase(),
                          )
                        : isLink
                          ? __('Open', 'iarf-network')
                          : __('Download', 'iarf-network')}
                </span>
            </a>
            {readerUrl && materialUrl && (
                <a
                    href={materialUrl}
                    aria-label={downloadTitle}
                    title={downloadTitle}
                    className="flex min-h-11 min-w-11 shrink-0 items-center justify-center gap-2 border-l border-gray-200 px-3 text-sm text-gray-500 hover:bg-gray-50 hover:text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-inset"
                >
                    <Icon name="download" />
                    <span className="hidden text-xs font-semibold sm:inline">
                        {__('Download', 'iarf-network')}
                    </span>
                </a>
            )}
        </div>
    );
};

export default MaterialCard;
