import Heading from '@/shared/components/ui/Heading';
import React, { useLayoutEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { searchCourseResourceLibrary } from '../../../utils/courseResourcesApi';
import {
    RESOURCE_LIBRARY_ACCESS_LABELS,
    type CourseResourceLibraryCandidate,
} from '../../../utils/courseResources';
import ResourceDocumentFormatPicker from './ResourceDocumentFormatPicker';
import Icon from '@/shared/components/Icon';
import {
    DOCUMENT_OPTIONS_MAX,
    buildLibraryTranslationUrl,
    describeChoiceLanguages,
    formatSuitability,
    getTranslators,
    isCatalogueOnlyDescriptor,
    normalizeDocumentOptions,
    type DocumentOptionSuitability,
    type LibraryDocumentDescriptor,
    type ResourceDocumentOption,
} from '../../../utils/resourceDocumentTranslations';
import { getLibraryDocumentResource } from '../../../utils/resourceDocumentResourceApi';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { __, sprintf } from '@/shared/i18n/wordpress';

export type ResourceDocumentScope = 'course' | 'session' | 'occurrence';

interface ResourceDocumentOptionsPanelProps {
    courseId: number;
    scope: ResourceDocumentScope;
    primaryTitle: string;
    primaryLibraryItemId: number;
    options: ResourceDocumentOption[];
    onChange: (next: ResourceDocumentOption[]) => void;
    disabled?: boolean;
}

const DescriptorSummary = ({ itemId, versionIds }: { itemId: number; versionIds: number[] }) => {
    const { data, isLoading, isError } = useQuery({
        queryKey: [
            'library-document-resource',
            itemId,
            [...versionIds].sort((a, b) => a - b).join(','),
        ],
        queryFn: () => getLibraryDocumentResource(itemId, versionIds),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        retry: false,
    });
    if (isLoading)
        return (
            <p className="text-xs text-gray-500">
                {__('Loading edition details…', 'iarf-network')}
            </p>
        );
    if (isError || !data) {
        return (
            <p
                role="alert"
                className="rounded border border-red-200 bg-red-50 px-2 py-1 text-xs text-red-700"
            >
                {__(
                    'This edition is unavailable. Choose another edition before publishing.',
                    'iarf-network',
                )}
            </p>
        );
    }
    return <DescriptorDetails descriptor={data} pinnedVersionIds={versionIds} />;
};

export const DescriptorDetails = ({
    descriptor,
    pinnedVersionIds,
}: {
    descriptor: LibraryDocumentDescriptor;
    pinnedVersionIds: number[];
}) => {
    const translators = getTranslators(descriptor);
    const catalogueOnly = isCatalogueOnlyDescriptor(descriptor);
    const pinned = descriptor.versions.filter((version) =>
        pinnedVersionIds.includes(Number(version.id)),
    );
    const shownVersions = pinned.length ? pinned : descriptor.versions.slice(0, 4);
    return (
        <dl className="grid grid-cols-1 gap-1 text-xs text-gray-600 sm:grid-cols-2">
            <div className="sm:col-span-2">
                <dt className="sr-only">{__('Work', 'iarf-network')}</dt>
                <dd className="font-semibold text-gray-800">{descriptor.title}</dd>
            </div>
            <div>
                <dt className="font-bold text-gray-500">{__('Actual language', 'iarf-network')}</dt>
                <dd>{describeChoiceLanguages(descriptor)}</dd>
            </div>
            <div>
                <dt className="font-bold text-gray-500">{__('Edition', 'iarf-network')}</dt>
                <dd>{descriptor.edition_label || __('Edition not listed', 'iarf-network')}</dd>
            </div>
            <div>
                <dt className="font-bold text-gray-500">{__('Translator', 'iarf-network')}</dt>
                <dd>
                    {translators.length ? translators.join(', ') : __('Not listed', 'iarf-network')}
                </dd>
            </div>
            <div>
                <dt className="font-bold text-gray-500">{__('Access', 'iarf-network')}</dt>
                <dd>
                    {catalogueOnly
                        ? __(
                              'Catalogue-only: no hosted file. Learners see an honest catalogue/external action.',
                              'iarf-network',
                          )
                        : sprintf(
                              __('Hosted formats: %s', 'iarf-network'),
                              descriptor.versions
                                  .map(
                                      (version) =>
                                          version.file_type ||
                                          sprintf(__('version %s', 'iarf-network'), version.id),
                                  )
                                  .join(', ') || __('listed below', 'iarf-network'),
                          )}
                </dd>
            </div>
            {shownVersions.length > 0 && (
                <div className="sm:col-span-2">
                    <dt className="font-bold text-gray-500">{__('Formats', 'iarf-network')}</dt>
                    <dd>
                        <ul className="list-disc pl-4">
                            {shownVersions.map((version) => (
                                <li key={version.id}>
                                    {version.file_type?.toUpperCase() ||
                                        __('Document', 'iarf-network')}
                                    {version.language_codes?.length
                                        ? ` · ${version.language_codes.join(', ')}`
                                        : ''}
                                    {version.label ? ` · ${version.label}` : ''}
                                    {!version.reader_url &&
                                    !version.download_url &&
                                    version.external_url
                                        ? ' · ' + __('external only', 'iarf-network')
                                        : ''}
                                </li>
                            ))}
                        </ul>
                    </dd>
                </div>
            )}
        </dl>
    );
};

const ResourceDocumentOptionsPanel = ({
    courseId,
    scope,
    primaryTitle,
    primaryLibraryItemId,
    options,
    onChange,
    disabled = false,
}: ResourceDocumentOptionsPanelProps) => {
    const [search, setSearch] = useState('');
    const [searchResults, setSearchResults] = useState<
        Array<{
            id: number;
            title: string;
            contentAccess: CourseResourceLibraryCandidate['content_access'];
        }>
    >([]);
    const [searchBusy, setSearchBusy] = useState(false);
    const [searchError, setSearchError] = useState('');
    const normalized = normalizeDocumentOptions(options);
    // An edition joins the options as they are when its lookup answers, so labels and notes
    // typed while the lookup ran are kept.
    const latestOptionsRef = useRef(normalized);
    useLayoutEffect(() => {
        latestOptionsRef.current = normalized;
    });

    const updateOption = (itemId: number, patch: Partial<ResourceDocumentOption>) => {
        onChange(
            normalizeDocumentOptions(
                normalized.map((option) =>
                    option.library_item_id === itemId ? { ...option, ...patch } : option,
                ),
            ),
        );
    };

    const detach = async (itemId: number) => {
        if (disabled) return;
        onChange(
            normalizeDocumentOptions(
                normalized.filter((option) => option.library_item_id !== itemId),
            ),
        );
    };

    const move = (from: number, to: number) => {
        if (disabled || from < 0 || to < 0 || from >= normalized.length || to >= normalized.length)
            return;
        const next = [...normalized];
        const [moved] = next.splice(from, 1);
        next.splice(to, 0, moved);
        onChange(normalizeDocumentOptions(next));
    };

    const runSearch = async () => {
        const term = search.trim();
        if (!term) return;
        setSearchBusy(true);
        setSearchError('');
        try {
            const items = await searchCourseResourceLibrary(courseId, term);
            setSearchResults(
                items
                    .map((item) => ({
                        id: Number(item.library_item_id),
                        title: String(item.title || __('Untitled work', 'iarf-network')),
                        contentAccess: item.content_access,
                    }))
                    .filter(
                        (item) =>
                            item.id > 0 &&
                            item.id !== primaryLibraryItemId &&
                            !normalized.some((option) => option.library_item_id === item.id),
                    ),
            );
        } catch {
            setSearchError(__('Library search failed. Try again.', 'iarf-network'));
        } finally {
            setSearchBusy(false);
        }
    };

    const addExisting = async (itemId: number) => {
        if (disabled || normalized.length >= DOCUMENT_OPTIONS_MAX) return;
        setSearchBusy(true);
        setSearchError('');
        try {
            const descriptor = await getLibraryDocumentResource(itemId);
            const defaultPins = descriptor.metadata_only
                ? []
                : descriptor.versions
                      .filter((version) => Boolean(version.reader_url || version.download_url))
                      .map((version) => Number(version.id))
                      .filter((id) => Number.isFinite(id) && id > 0)
                      .slice(0, 4);
            onChange(
                normalizeDocumentOptions([
                    ...latestOptionsRef.current,
                    {
                        library_item_id: Number(descriptor.item_id),
                        version_ids: defaultPins,
                        preferred_languages: [
                            ...descriptor.language_codes.map((code) => code.toLowerCase()),
                        ],
                        label: '',
                        suitability: 'unknown',
                        scope_note: '',
                    },
                ]),
            );
            setSearchResults((current) => current.filter((item) => item.id !== itemId));
        } catch {
            setSearchError(
                __('This edition could not be opened. It was not added.', 'iarf-network'),
            );
        } finally {
            setSearchBusy(false);
        }
    };

    const openTranslationFlow = () => {
        if (!primaryLibraryItemId) return;
        window.open(
            buildLibraryTranslationUrl(primaryLibraryItemId),
            '_blank',
            'noopener,noreferrer',
        );
    };

    return (
        <section
            aria-label={
                scope === 'course'
                    ? __('Course resource documents and translations', 'iarf-network')
                    : scope === 'session'
                      ? __('Session resource documents and translations', 'iarf-network')
                      : __('Resource of this time documents and translations', 'iarf-network')
            }
            className="mt-3 rounded-lg border border-gray-200 bg-gray-50 p-3"
        >
            <Heading
                as="h6"
                size="caption"
                weight="bold"
                className="text-xs font-bold uppercase tracking-wide text-gray-700"
            >
                {__('Documents and translations', 'iarf-network')}
            </Heading>
            <p className="mt-1 text-xs leading-5 text-gray-600">
                {primaryTitle
                    ? sprintf(
                          /* translators: %s: the title of the resource, in curly quotes. */
                          __(
                              'This panel manages document files and approved translation records for “%s”. It does not translate the resource title, instructions, audio, subtitles, or course locale; use Languages and translation for that text workflow. The original primary stays a learner choice and is never overwritten by a translation.',
                              'iarf-network',
                          ),
                          primaryTitle,
                      )
                    : __(
                          'This panel manages document files and approved translation records for this resource. It does not translate the resource title, instructions, audio, subtitles, or course locale; use Languages and translation for that text workflow. The original primary stays a learner choice and is never overwritten by a translation.',
                          'iarf-network',
                      )}
            </p>

            {normalized.length >= DOCUMENT_OPTIONS_MAX && (
                <p
                    role="status"
                    className="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-xs text-amber-900"
                >
                    {sprintf(
                        __('Maximum %d approved alternatives reached.', 'iarf-network'),
                        DOCUMENT_OPTIONS_MAX,
                    )}
                </p>
            )}

            <div className="mt-3 space-y-3">
                {normalized.length === 0 && (
                    <p className="rounded border border-dashed border-gray-300 bg-white px-2 py-2 text-xs text-gray-500">
                        {__(
                            'No approved translation alternatives. The original resource remains available to learners.',
                            'iarf-network',
                        )}
                    </p>
                )}
                {normalized.map((option, index) => (
                    <article
                        key={option.library_item_id}
                        aria-label={sprintf(
                            __('Alternative edition %d', 'iarf-network'),
                            index + 1,
                        )}
                        className="rounded-lg border border-gray-200 bg-white p-3"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="text-sm font-bold text-gray-800">
                                {option.label ||
                                    sprintf(
                                        __('Alternative edition %d', 'iarf-network'),
                                        index + 1,
                                    )}
                            </div>
                            <div className="flex items-center gap-1">
                                <button
                                    type="button"
                                    disabled={disabled || index === 0}
                                    onClick={() => move(index, index - 1)}
                                    aria-label={sprintf(
                                        __('Move edition %d earlier', 'iarf-network'),
                                        index + 1,
                                    )}
                                    className="rounded border border-gray-200 px-2 py-1 text-xs font-bold text-gray-600 disabled:opacity-40"
                                >
                                    ↑
                                </button>
                                <button
                                    type="button"
                                    disabled={disabled || index === normalized.length - 1}
                                    onClick={() => move(index + 1, index)}
                                    aria-label={sprintf(
                                        __('Move edition %d later', 'iarf-network'),
                                        index + 1,
                                    )}
                                    className="rounded border border-gray-200 px-2 py-1 text-xs font-bold text-gray-600 disabled:opacity-40"
                                >
                                    ↓
                                </button>
                                <button
                                    type="button"
                                    disabled={disabled}
                                    onClick={() => void detach(option.library_item_id)}
                                    className="inline-flex items-center gap-1 rounded border border-red-200 px-2 py-1 text-xs font-bold text-red-600 hover:bg-red-50 disabled:opacity-50"
                                >
                                    <Icon name="trash" /> {__('Detach', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                        <p className="mt-1 text-xs text-gray-500">
                            {__(
                                'Detaching removes this course approval only. The Library record is never deleted.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="mt-2">
                            <DescriptorSummary
                                itemId={option.library_item_id}
                                versionIds={option.version_ids}
                            />
                        </div>
                        <div className="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                            <label className="block text-xs font-bold text-gray-600">
                                {__('Display label', 'iarf-network')}
                                <input
                                    type="text"
                                    value={option.label}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        updateOption(option.library_item_id, {
                                            label: event.target.value,
                                        })
                                    }
                                    className="mt-1 w-full rounded border border-gray-300 bg-white p-1.5 text-xs font-normal"
                                    placeholder={__('e.g. German complete edition', 'iarf-network')}
                                />
                            </label>
                            <label className="block text-xs font-bold text-gray-600">
                                {__('Suitability', 'iarf-network')}
                                <select
                                    value={option.suitability}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        updateOption(option.library_item_id, {
                                            suitability: event.target
                                                .value as DocumentOptionSuitability,
                                        })
                                    }
                                    className="mt-1 w-full rounded border border-gray-300 bg-white p-1.5 text-xs font-normal"
                                >
                                    <option value="complete">
                                        {sprintf(
                                            __('Complete (%s)', 'iarf-network'),
                                            formatSuitability('complete'),
                                        )}
                                    </option>
                                    <option value="assignment_subset">
                                        {__('Assignment subset', 'iarf-network')}
                                    </option>
                                    <option value="supplementary">
                                        {__('Supplementary', 'iarf-network')}
                                    </option>
                                    <option value="unknown">{__('Unknown', 'iarf-network')}</option>
                                </select>
                            </label>
                            <ResourceDocumentFormatPicker
                                option={option}
                                disabled={disabled}
                                onChange={(patch) => updateOption(option.library_item_id, patch)}
                            />
                            <label className="block text-xs font-bold text-gray-600 md:col-span-2">
                                {__('Scope note', 'iarf-network')}
                                <textarea
                                    value={option.scope_note}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        updateOption(option.library_item_id, {
                                            scope_note: event.target.value,
                                        })
                                    }
                                    rows={2}
                                    className="mt-1 w-full rounded border border-gray-300 bg-white p-1.5 text-xs font-normal"
                                    placeholder={__(
                                        'Which pages or assignments does this alternative cover?',
                                        'iarf-network',
                                    )}
                                />
                            </label>
                        </div>
                    </article>
                ))}
            </div>

            <div className="mt-3 rounded-lg border border-gray-200 bg-white p-3">
                <h6 className="text-xs font-bold text-gray-700">
                    {__('Add an existing Library translation', 'iarf-network')}
                </h6>
                <p className="mt-1 text-xs text-gray-500">
                    {__(
                        'Choose a Library edition. Its language, contributor, formats and access rules remain separate from the original resource. Member-only files require Library member access.',
                        'iarf-network',
                    )}
                </p>
                <div className="mt-2 flex flex-col gap-2 sm:flex-row">
                    <label className="flex-1 text-xs font-bold text-gray-600">
                        <span className="sr-only">
                            {__('Search Library items', 'iarf-network')}
                        </span>
                        <input
                            type="search"
                            value={search}
                            disabled={disabled}
                            onChange={(event) => setSearch(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    void runSearch();
                                }
                            }}
                            className="w-full rounded border border-gray-300 p-2 text-xs font-normal"
                            placeholder={__('Search by title…', 'iarf-network')}
                        />
                    </label>
                    <button
                        type="button"
                        disabled={disabled || searchBusy}
                        onClick={() => void runSearch()}
                        className="rounded bg-white px-3 py-2 text-xs font-bold text-primary ring-1 ring-primary/30 hover:bg-blue-50 disabled:opacity-50"
                    >
                        {searchBusy
                            ? __('Searching…', 'iarf-network')
                            : __('Search Library', 'iarf-network')}
                    </button>
                </div>
                {searchError && (
                    <p role="alert" className="mt-2 text-xs text-red-600">
                        {searchError}
                    </p>
                )}
                {searchResults.length > 0 && (
                    <ul className="mt-2 divide-y divide-gray-100 rounded border border-gray-200">
                        {searchResults.map((item) => (
                            <li
                                key={item.id}
                                className="flex items-center justify-between gap-2 px-2 py-1.5 text-xs"
                            >
                                <span className="min-w-0 flex-1 truncate text-gray-700">
                                    {item.title}
                                    <span className="block text-xs text-gray-500">
                                        {RESOURCE_LIBRARY_ACCESS_LABELS[item.contentAccess]}
                                    </span>
                                </span>
                                <button
                                    type="button"
                                    disabled={
                                        disabled ||
                                        searchBusy ||
                                        normalized.length >= DOCUMENT_OPTIONS_MAX
                                    }
                                    onClick={() => void addExisting(item.id)}
                                    className="shrink-0 rounded border border-gray-200 px-2 py-1 font-bold text-primary hover:bg-blue-50 disabled:opacity-50"
                                >
                                    {__('Add edition', 'iarf-network')}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <div className="mt-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
                <h6 className="text-xs font-bold text-gray-800">
                    {__('Add a new translation', 'iarf-network')}
                </h6>
                <p className="mt-1 text-xs leading-5 text-gray-600">
                    {__(
                        'Add a translation in the Library with the original work already selected. It opens in a new tab, so your unsaved course edits stay here.',
                        'iarf-network',
                    )}
                </p>
                <button
                    type="button"
                    disabled={disabled || !primaryLibraryItemId}
                    onClick={openTranslationFlow}
                    className="mt-2 inline-flex items-center gap-1.5 rounded bg-primary px-3 py-1.5 text-xs font-bold text-white hover:opacity-90 disabled:opacity-50"
                >
                    <Icon name="plus" />{' '}
                    {__('New Library translation in a new tab', 'iarf-network')}
                </button>
                {!primaryLibraryItemId && (
                    <p className="mt-1 text-xs text-blue-900/70">
                        {__(
                            'Save this resource with its original Library item first, then create translations from it.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </div>
        </section>
    );
};

export default ResourceDocumentOptionsPanel;
