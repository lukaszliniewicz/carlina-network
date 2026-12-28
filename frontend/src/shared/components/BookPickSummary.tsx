import type { ReactNode } from 'react';
import Icon from './Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import type { BookSearchResult } from '@/api';
import { bookProviderName } from './composerFieldStyles';

/**
 * The book a member picked from search, shown before anything else about it. A Library item is
 * linked as it is in the Library; a Google Books or Open Library result says where its details
 * came from, and the editable fields follow it.
 */
export default function BookPickSummary({
    book,
    onSearchAgain,
    coverControl,
}: {
    book: BookSearchResult;
    onSearchAgain: () => void;
    /** Changing the cover of an outside result, under the cover itself. */
    coverControl?: ReactNode;
}) {
    const permalink = book.libraryItem?.permalink || '';
    const inLibrary = Boolean(book.libraryItem);
    const author = book.author ?? book.authors?.join(', ') ?? '';
    const isbn = book.isbn13 || book.isbn || book.isbn10 || '';
    const provider = bookProviderName(book.provider);
    return (
        <div
            className="composer-library-pick flex gap-4 rounded-lg border border-gray-200 bg-white p-4"
            data-pick-source={inLibrary ? 'library' : book.provider || 'search'}
        >
            <div className="flex shrink-0 flex-col items-center gap-1">
                {book.thumbnail_url ? (
                    <img
                        src={book.thumbnail_url}
                        alt=""
                        className="h-24 w-16 shrink-0 rounded border border-gray-100 bg-white object-cover shadow-sm"
                    />
                ) : (
                    <div className="flex h-24 w-16 shrink-0 items-center justify-center rounded border border-gray-200 bg-gray-100 text-gray-600">
                        <Icon name="book" />
                    </div>
                )}
                {coverControl}
            </div>
            <div className="min-w-0 flex-1">
                {inLibrary && (
                    <p className="text-xs font-semibold text-gray-600">
                        {__('In the Library', 'iarf-network')}
                    </p>
                )}
                <p className="mt-0.5 font-bold leading-snug text-gray-800">{book.title}</p>
                {author && <p className="text-sm text-gray-600">{author}</p>}
                {(book.year || isbn) && (
                    <p className="text-xs leading-5 text-gray-500">
                        {[book.year, isbn && `ISBN ${isbn}`].filter(Boolean).join(' · ')}
                    </p>
                )}
                {!inLibrary && provider && (
                    <p className="mt-2 text-xs leading-5 text-gray-600" data-pick-provenance="">
                        {sprintf(
                            /* translators: %s: a book catalogue, "Google Books" or "Open Library". */
                            __(
                                'Filled in from %s. You can correct the details below.',
                                'iarf-network',
                            ),
                            provider,
                        )}
                    </p>
                )}
                <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1">
                    {inLibrary && /^https?:\/\//i.test(permalink) && (
                        <a
                            href={permalink}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 text-sm font-semibold text-primary underline-offset-4 hover:underline"
                        >
                            {sprintf(
                                /* translators: %s: short name of the organisation. */
                                __('View in the %s Library', 'iarf-network'),
                                networkShortName(),
                            )}
                            <Icon name="external-link-alt" className="text-xs" />
                        </a>
                    )}
                    <button
                        type="button"
                        onClick={onSearchAgain}
                        className="text-sm font-semibold text-primary underline-offset-4 hover:underline"
                    >
                        {__('Search for a different book', 'iarf-network')}
                    </button>
                </div>
            </div>
        </div>
    );
}
