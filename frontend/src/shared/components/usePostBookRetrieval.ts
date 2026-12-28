import { useCallback, useLayoutEffect, useRef, useState, type SyntheticEvent } from 'react';
import {
    importBookMetadata,
    searchBooks,
    searchLibraryCatalogue,
    type BookProvider,
    type BookSearchResult,
} from '@/api';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

interface Scope {
    active: boolean;
    type: string;
    draftIdentity: unknown;
    restorationIdentity: unknown;
}

interface Options extends Scope {
    /** Ask the catalogues for the publisher, date and description of the chosen book. */
    fetchDetails?: boolean;
    onSelected: (book: BookSearchResult) => void;
}

const emptySearch = (scope: Scope) => ({
    ...scope,
    query: '',
    results: [] as BookSearchResult[],
    /** Matches already in the IARF Library, from the first page of each new search. */
    libraryResults: [] as BookSearchResult[],
    searching: false,
    fetching: null as BookSearchResult | null,
    hasSearched: false,
    page: 1,
    totalPages: 0,
    provider: 'auto' as BookProvider | 'auto',
    term: '',
    error: '',
    failedPage: 1,
});

/** Search and metadata responses may update only the draft that requested them. */
export function usePostBookRetrieval({
    active,
    type,
    draftIdentity,
    restorationIdentity,
    fetchDetails = true,
    onSelected,
}: Options) {
    const [state, setState] = useState(() =>
        emptySearch({ active, type, draftIdentity, restorationIdentity }),
    );
    const pendingRef = useRef<symbol | null>(null);
    const sameDraft =
        state.active === active &&
        state.type === type &&
        state.draftIdentity === draftIdentity &&
        state.restorationIdentity === restorationIdentity;
    // Adjust render state without reading or writing refs during render.
    if (!sameDraft) setState(emptySearch({ active, type, draftIdentity, restorationIdentity }));
    useLayoutEffect(
        () => () => {
            pendingRef.current = null;
        },
        [active, type, draftIdentity, restorationIdentity],
    );
    const cancelBookRetrieval = useCallback(() => {
        pendingRef.current = null;
        setState((current) => ({ ...current, searching: false, fetching: null }));
    }, []);
    const resetBookSearch = useCallback(() => {
        pendingRef.current = null;
        setState(emptySearch({ active, type, draftIdentity, restorationIdentity }));
    }, [active, type, draftIdentity, restorationIdentity]);
    const changeQuery = (query: string) =>
        setState((current) => ({ ...current, query, hasSearched: false, error: '' }));
    const hasPendingBookRetrieval = () => pendingRef.current !== null;

    const search = async (event?: Pick<SyntheticEvent, 'preventDefault'>, loadMore = false) => {
        event?.preventDefault();
        const query = loadMore ? state.term : state.query.trim();
        if (!active || !sameDraft || pendingRef.current || query.length < 3) return;
        const request = Symbol('post book search');
        pendingRef.current = request;
        const page = loadMore ? state.page + 1 : 1;
        setState((current) => ({
            ...current,
            searching: true,
            hasSearched: true,
            error: '',
            ...(loadMore
                ? {}
                : { results: [], libraryResults: [], page: 1, totalPages: 0, term: query }),
        }));
        // The Library's own catalogue is searched alongside, once per new search. Its failure
        // only hides the Library section; it never blocks the outside results.
        const libraryRequest = loadMore
            ? Promise.resolve(null)
            : searchLibraryCatalogue(query).catch(() => [] as BookSearchResult[]);
        try {
            const response = await searchBooks(query, page, loadMore ? state.provider : 'auto');
            const libraryResults = await libraryRequest;
            if (pendingRef.current !== request) return;
            setState((current) => ({
                ...current,
                results: loadMore
                    ? [...current.results, ...(response?.books || [])]
                    : response?.books || [],
                libraryResults: libraryResults ?? current.libraryResults,
                page,
                provider: response.provider || 'google',
                totalPages: response.pagination?.total_pages || 0,
            }));
        } catch (error) {
            const libraryResults = await libraryRequest;
            if (pendingRef.current !== request) return;
            setState((current) => ({
                ...current,
                libraryResults: libraryResults ?? current.libraryResults,
                failedPage: page,
                error: getApiErrorMessage(
                    error,
                    __('Book search is temporarily unavailable. Please try again.', 'iarf-network'),
                ),
                results: loadMore ? current.results : [],
            }));
        } finally {
            if (pendingRef.current === request) {
                pendingRef.current = null;
                setState((current) => ({ ...current, searching: false }));
            }
        }
    };

    const select = async (book: BookSearchResult) => {
        if (!active || !sameDraft || pendingRef.current) return;
        const request = Symbol('post book details');
        pendingRef.current = request;
        setState((current) => ({ ...current, fetching: book }));
        let details = book;
        try {
            // A Library item is linked as it is: no outside metadata is merged into it.
            const isbn =
                book.libraryItem || !fetchDetails ? '' : book.isbn13 || book.isbn10 || book.isbn;
            if (isbn) {
                const response = await importBookMetadata(isbn, book.provider);
                if (response?.data)
                    details = {
                        ...book,
                        ...Object.fromEntries(
                            Object.entries(response.data).filter(
                                ([, value]) =>
                                    value !== undefined && value !== null && value !== '',
                            ),
                        ),
                    };
            }
        } catch {
            if (pendingRef.current !== request) return;
            toast.warning(
                __(
                    'Could not fetch additional book details. The search result has been kept.',
                    'iarf-network',
                ),
            );
        }
        if (pendingRef.current !== request) return;
        pendingRef.current = null;
        onSelected(details);
        setState((current) => ({
            ...current,
            fetching: null,
            results: [],
            libraryResults: [],
            query: '',
        }));
    };

    return {
        query: sameDraft ? state.query : '',
        results: sameDraft ? state.results : [],
        libraryResults: sameDraft ? state.libraryResults : [],
        searching: sameDraft && state.searching,
        fetching: sameDraft ? state.fetching : null,
        hasSearched: sameDraft && state.hasSearched,
        page: sameDraft ? state.page : 1,
        totalPages: sameDraft ? state.totalPages : 0,
        error: sameDraft ? state.error : '',
        failedPage: sameDraft ? state.failedPage : 1,
        changeQuery,
        search,
        select,
        cancelBookRetrieval,
        resetBookSearch,
        hasPendingBookRetrieval,
    };
}

export type PostBookRetrieval = ReturnType<typeof usePostBookRetrieval>;
