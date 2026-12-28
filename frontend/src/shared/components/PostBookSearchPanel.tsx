import { useId } from 'react';
import Icon from './Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { bookProviderName, composerLabelClassName } from './composerFieldStyles';
import type { BookSearchResult } from '@/api';
import type { PostBookRetrieval } from './usePostBookRetrieval';

function BookResultRow({
    book,
    busy,
    fetching,
    onSelect,
}: {
    book: BookSearchResult;
    busy: boolean;
    fetching: BookSearchResult | null;
    onSelect: (book: BookSearchResult) => void;
}) {
    const provider = bookProviderName(book.provider);
    return (
        <button
            type="button"
            disabled={busy}
            aria-busy={fetching === book}
            onClick={() => onSelect(book)}
            className={`composer-book-result w-full flex gap-3 p-3 border rounded-lg hover:border-primary hover:bg-blue-50 transition-all items-center group bg-white ${fetching === book ? 'is-selected border-primary bg-blue-50' : 'border-gray-200'}`}
        >
            {book.thumbnail_url ? (
                <img
                    src={book.thumbnail_url}
                    alt=""
                    className="w-10 h-14 object-cover rounded shadow-sm bg-white border border-gray-100"
                />
            ) : (
                <div className="w-10 h-14 bg-gray-100 rounded flex items-center justify-center text-gray-600 border border-gray-200">
                    <Icon name="book" />
                </div>
            )}
            <div className="flex-1 min-w-0 text-left">
                <div className="font-bold text-gray-800 text-sm line-clamp-2 leading-snug group-hover:text-primary">
                    {book.title}
                </div>
                <div className="text-xs text-gray-500 truncate">
                    {book.author ||
                        (Array.isArray(book.authors)
                            ? book.authors.join(', ')
                            : book.libraryItem
                              ? ''
                              : __('Unknown', 'iarf-network'))}
                </div>
                {/* One line that the fetching status replaces in place, so the list never moves. */}
                {fetching === book ? (
                    <div
                        role="status"
                        className="flex min-h-5 items-center gap-2 text-xs font-semibold leading-5 text-primary"
                    >
                        <Icon
                            name="spinner"
                            className="shrink-0 animate-spin motion-reduce:animate-none"
                        />
                        <span className="truncate">
                            {__('Fetching book details…', 'iarf-network')}
                        </span>
                    </div>
                ) : (
                    <div className="min-h-5 truncate text-xs leading-5 text-gray-500">
                        {[
                            book.year,
                            !book.libraryItem && provider
                                ? sprintf(
                                      /* translators: %s: a book catalogue, "Google Books" or "Open Library". */
                                      __('From %s', 'iarf-network'),
                                      provider,
                                  )
                                : '',
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </div>
                )}
            </div>
            <Icon
                name="chevron-right"
                className={`shrink-0 text-gray-300 group-hover:text-primary ${fetching ? 'invisible' : ''}`}
            />
        </button>
    );
}

export default function PostBookSearchPanel({
    retrieval,
    onManualEntry,
}: {
    retrieval: PostBookRetrieval;
    /** Leaves the search for the details form; offered under the field and when nothing is found. */
    onManualEntry: () => void;
}) {
    const {
        query,
        results,
        libraryResults,
        searching,
        fetching,
        hasSearched,
        page,
        totalPages,
        error,
        failedPage,
        changeQuery,
        search,
        select,
    } = retrieval;
    const busy = searching || Boolean(fetching);
    const libraryHeadingId = useId();
    const shortQueryHintId = useId();
    const queryLength = query.trim().length;
    const needsMoreText = queryLength > 0 && queryLength < 3;
    const nothingFound =
        hasSearched && !error && !searching && results.length === 0 && libraryResults.length === 0;
    const manualEntryButton = (
        <button
            type="button"
            onClick={onManualEntry}
            className="text-sm font-semibold text-primary underline-offset-4 hover:underline"
        >
            {__('Enter book details manually', 'iarf-network')}
        </button>
    );
    return (
        <div className="animate-fade-in">
            <div className="flex gap-2">
                <input
                    type="text"
                    aria-label={__('Book title, author or ISBN', 'iarf-network')}
                    disabled={searching || Boolean(fetching)}
                    value={query}
                    onChange={(e) => {
                        changeQuery(e.target.value);
                    }}
                    onKeyDown={(e) => e.key === 'Enter' && search(e)}
                    aria-describedby={needsMoreText ? shortQueryHintId : undefined}
                    className="iarf-input"
                    placeholder={__('e.g. The Cosmic Self', 'iarf-network')}
                    autoFocus
                />
                <button
                    type="button"
                    onClick={(e) => search(e, false)}
                    disabled={searching || Boolean(fetching)}
                    className="h-[42px] shrink-0 rounded-lg border border-gray-300 bg-white px-5 text-sm font-semibold text-gray-700 shadow-sm transition-colors hover:bg-gray-50 disabled:opacity-50"
                >
                    {searching ? (
                        <Icon name="spinner" className="animate-spin" />
                    ) : (
                        __('Search', 'iarf-network')
                    )}
                </button>
            </div>
            {needsMoreText && (
                <p id={shortQueryHintId} className="mt-2 text-sm text-gray-600">
                    {__('Type at least 3 characters.', 'iarf-network')}
                </p>
            )}
            {/* With no results the offer moves into the "nothing found" note below. */}
            {!nothingFound && <div className="mt-2">{manualEntryButton}</div>}

            {error && (
                <div
                    role="alert"
                    className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
                >
                    <p>{error}</p>
                    <button
                        type="button"
                        className="mt-2 font-semibold underline"
                        disabled={searching || Boolean(fetching)}
                        onClick={() => search(undefined, failedPage > 1)}
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                </div>
            )}
            <div className="mt-3 space-y-2 max-h-[300px] overflow-y-auto custom-scrollbar pr-1 empty:hidden">
                {libraryResults.length > 0 && (
                    <section aria-labelledby={libraryHeadingId} className="space-y-2">
                        <h4
                            id={libraryHeadingId}
                            className={`composer-book-results-heading ${composerLabelClassName}`}
                        >
                            {__('In the Library', 'iarf-network')}
                        </h4>
                        {libraryResults.map((book) => (
                            <BookResultRow
                                key={`library:${book.libraryItem?.id}`}
                                book={book}
                                busy={busy}
                                fetching={fetching}
                                onSelect={select}
                            />
                        ))}
                    </section>
                )}
                {libraryResults.length > 0 && results.length > 0 && (
                    <h4 className={`composer-book-results-heading pt-2 ${composerLabelClassName}`}>
                        {__('Other books', 'iarf-network')}
                    </h4>
                )}
                {results.map((book) => (
                    <BookResultRow
                        key={
                            book.id ||
                            book.isbn ||
                            book.isbn13 ||
                            book.infoLink ||
                            `${book.title}:${book.author || book.authors?.join(',')}`
                        }
                        book={book}
                        busy={busy}
                        fetching={fetching}
                        onSelect={select}
                    />
                ))}

                {results.length > 0 && page < totalPages && !error && (
                    <button
                        type="button"
                        onClick={(e) => search(e, true)}
                        disabled={searching || Boolean(fetching)}
                        className="w-full py-2 text-xs font-bold text-primary hover:bg-blue-50 rounded border border-dashed border-primary/30 mt-2"
                    >
                        {searching
                            ? __('Loading...', 'iarf-network')
                            : __('Load More Results', 'iarf-network')}
                    </button>
                )}

                {nothingFound && (
                    <div className="rounded-lg border border-dashed border-gray-300 px-4 py-5 text-center text-sm text-gray-600">
                        <p className="m-0">
                            {__(
                                'No books found. Please try a different title or ISBN.',
                                'iarf-network',
                            )}
                        </p>
                        <p className="m-0 mt-2">{manualEntryButton}</p>
                    </div>
                )}
            </div>
        </div>
    );
}
