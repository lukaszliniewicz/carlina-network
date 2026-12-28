import { __ } from '@/shared/i18n/wordpress';
import type { BookSearchResult, MediaLibraryItem } from '@/api';
import { useId, useState } from 'react';
import { composerHelpClassName, composerLabelClassName } from './composerFieldStyles';
import Icon from './Icon';
import MediaLibraryModal from './MediaLibraryModal';
import type { RecommendationKind } from './postDraft';

/** The cover of a recommendation and its controls, kept together beside the title. */
export function RecommendationCover({
    value,
    onChange,
    showImage = true,
}: {
    value: BookSearchResult;
    onChange: (value: BookSearchResult) => void;
    /** Off where a summary above already shows the cover. */
    showImage?: boolean;
}) {
    const [coverOpen, setCoverOpen] = useState(false);
    return (
        <div className="flex flex-col items-start gap-1 sm:items-center">
            {showImage &&
                (value.thumbnail_url ? (
                    <div className="relative">
                        <img
                            src={value.thumbnail_url}
                            alt={__('Selected cover', 'iarf-network')}
                            className="h-28 w-20 rounded border border-gray-200 bg-white object-contain"
                        />
                    </div>
                ) : (
                    <div
                        aria-hidden="true"
                        className="hidden h-28 w-20 items-center justify-center rounded border border-dashed border-gray-300 bg-gray-50 text-gray-500 sm:flex"
                    >
                        <Icon name="image" />
                    </div>
                ))}
            <div className="flex items-center gap-1">
                <button
                    type="button"
                    onClick={() => setCoverOpen(true)}
                    className="rounded-md py-1 text-xs font-semibold text-primary underline-offset-4 hover:underline sm:text-center"
                >
                    {value.thumbnail_url
                        ? __('Change cover', 'iarf-network')
                        : __('Add cover (optional)', 'iarf-network')}
                </button>
                {value.thumbnail_url && (
                    <button
                        type="button"
                        aria-label={__('Remove cover', 'iarf-network')}
                        onClick={() => onChange({ ...value, thumbnail_id: 0, thumbnail_url: '' })}
                        className="rounded-md p-1 text-gray-500 hover:text-red-600"
                    >
                        <Icon name="times" />
                    </button>
                )}
            </div>
            {coverOpen && (
                <MediaLibraryModal
                    mediaType="image"
                    returnObject
                    onClose={() => setCoverOpen(false)}
                    onSelect={(item: MediaLibraryItem) => {
                        onChange({
                            ...value,
                            thumbnail_id: Number(item.id || item.attachment_id),
                            thumbnail_url: item.selectedUrl || item.source_url,
                        });
                        setCoverOpen(false);
                    }}
                />
            )}
        </div>
    );
}

export default function RecommendationDetails({
    value,
    kind,
    onChange,
    showCover = true,
}: {
    value: BookSearchResult;
    kind: RecommendationKind;
    onChange: (value: BookSearchResult) => void;
    /** Off when the chosen book's summary above carries the cover and its control. */
    showCover?: boolean;
}) {
    const id = useId();
    const update = (patch: Partial<BookSearchResult>) => onChange({ ...value, ...patch });
    const required = <span className="text-red-500">*</span>;
    return (
        <div className="flex flex-col gap-4">
            {/* The cover sits beside the title; the short fields share a row on a computer. */}
            <div className="flex flex-col gap-4 sm:flex-row sm:items-start">
                {showCover && (
                    <div className="shrink-0 sm:w-28">
                        <RecommendationCover value={value} onChange={onChange} />
                    </div>
                )}
                <div className="flex min-w-0 flex-1 flex-col gap-4">
                    <div>
                        <label htmlFor={`${id}-title`} className={composerLabelClassName}>
                            {__('Title', 'iarf-network')} {required}
                        </label>
                        <input
                            id={`${id}-title`}
                            required
                            value={value.title}
                            onChange={(e) => update({ title: e.target.value })}
                            className="iarf-input mt-1.5"
                        />
                    </div>
                    <div className={`grid gap-4 ${kind === 'book' ? 'sm:grid-cols-2' : ''}`}>
                        <div className="min-w-0">
                            <label htmlFor={`${id}-author`} className={composerLabelClassName}>
                                {kind === 'video'
                                    ? __('Creator / author', 'iarf-network')
                                    : __('Author', 'iarf-network')}
                            </label>
                            <input
                                id={`${id}-author`}
                                value={value.author ?? value.authors?.join(', ') ?? ''}
                                onChange={(e) =>
                                    update({ author: e.target.value, authors: undefined })
                                }
                                className="iarf-input mt-1.5"
                            />
                        </div>
                        {kind === 'book' && (
                            <div className="min-w-0">
                                <label htmlFor={`${id}-isbn`} className={composerLabelClassName}>
                                    {__('ISBN (optional)', 'iarf-network')}
                                </label>
                                <input
                                    id={`${id}-isbn`}
                                    value={value.isbn || value.isbn13 || value.isbn10 || ''}
                                    onChange={(e) =>
                                        update({ isbn: e.target.value, isbn13: '', isbn10: '' })
                                    }
                                    className="iarf-input mt-1.5"
                                    placeholder={__('ISBN-10 or ISBN-13', 'iarf-network')}
                                />
                            </div>
                        )}
                    </div>
                </div>
            </div>
            <div>
                <label htmlFor={`${id}-description`} className={composerLabelClassName}>
                    {__('Description', 'iarf-network')}
                </label>
                <textarea
                    id={`${id}-description`}
                    value={value.description || ''}
                    onChange={(e) => update({ description: e.target.value })}
                    className="iarf-input mt-1.5 min-h-24"
                    rows={4}
                />
            </div>
            <div>
                <label htmlFor={`${id}-link`} className={composerLabelClassName}>
                    {kind === 'book'
                        ? __('Where to get it', 'iarf-network')
                        : kind === 'video'
                          ? __('Video URL', 'iarf-network')
                          : __('Article URL', 'iarf-network')}{' '}
                    {required}
                </label>
                <input
                    id={`${id}-link`}
                    required
                    type="url"
                    value={value.infoLink || value.previewLink || ''}
                    onChange={(e) => update({ infoLink: e.target.value, previewLink: '' })}
                    aria-describedby={kind === 'book' ? `${id}-link-help` : undefined}
                    className="iarf-input mt-1.5"
                    placeholder={__('https://…', 'iarf-network')}
                />
                {kind === 'book' && (
                    <p id={`${id}-link-help`} className={`mt-1.5 ${composerHelpClassName}`}>
                        {__(
                            'A publisher, bookshop, library catalogue or other place to obtain the book.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </div>
        </div>
    );
}
