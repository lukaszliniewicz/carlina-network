import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getLibraryItems, type RecommendedBook } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { libraryIds } from './bookList';

/**
 * One request for all of a member's Library books. The Library leaves out what this reader may not see.
 * While a changed list is asked for, the answer for the last list stays on screen.
 */
export function useLibraryBooks(books: RecommendedBook[]) {
    const include = libraryIds(books).sort((a, b) => a - b);
    return useQuery({
        queryKey: ['library-items', include],
        queryFn: () => getLibraryItems({ include, per_page: include.length, hierarchy: 'omit' }),
        enabled: include.length > 0,
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
}

/** Whether the Library has answered for the books listed now. Until it has, a book it lacks is not known to be gone. */
export const libraryAnswered = (library: { isSuccess: boolean; isPlaceholderData: boolean }) =>
    library.isSuccess && !library.isPlaceholderData;
