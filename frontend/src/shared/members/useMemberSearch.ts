import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { getDirectoryMembers, getDirectorySchema } from '@/api/directory';
import type { DirectoryAnswers } from './directoryModels';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

/** The directory's filters and sort options: one cached copy, shared with the members list. */
export const memberDirectorySchemaQuery = {
    queryKey: ['member-directory-schema'] as const,
    queryFn: ({ signal }: { signal: AbortSignal }) => getDirectorySchema(signal),
    staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
    gcTime: NETWORK_QUERY_GC_TIME.long,
};

interface Wanted {
    search: string;
    memberType: string;
    filters: DirectoryAnswers;
}

/** Members by name and by the directory's own filters, for picking some of them. */
export function useMemberSearch(wanted: Wanted) {
    const search = useDebouncedValue(wanted.search.trim());
    const { memberType, filters } = wanted;
    const { data: schema } = useQuery(memberDirectorySchemaQuery);
    const read = (page: number, perPage: number, signal: AbortSignal) =>
        getDirectoryMembers(
            {
                page,
                per_page: perPage,
                sort: 'alphabetical',
                search: search || undefined,
                member_type: memberType || undefined,
                filters,
            },
            signal,
        );
    const query = useInfiniteQuery({
        queryKey: ['member-search-modal', search, memberType, filters],
        queryFn: ({ pageParam, signal }) => read(pageParam, 20, signal),
        initialPageParam: 1,
        getNextPageParam: (last) => (last.page < last.total_pages ? last.page + 1 : undefined),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    return {
        schema,
        query,
        members: query.data?.pages.flatMap((page) => page.items) ?? [],
        total: query.data?.pages[0]?.total ?? 0,
        /** One of the large pages "Select All" goes through. */
        loadPage: async (page: number, signal: AbortSignal) => {
            const { items, total_pages } = await read(page, 100, signal);
            return { data: items, totalPages: total_pages };
        },
    };
}
