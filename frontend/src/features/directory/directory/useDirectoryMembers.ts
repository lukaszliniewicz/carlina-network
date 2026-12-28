import {
    useInfiniteQuery,
    useQuery,
    useQueryClient,
    type QueryClient,
} from '@tanstack/react-query';
import { getDirectoryMembers } from '@/api/directory';
import {
    NETWORK_QUERY_GC_TIME,
    NETWORK_QUERY_STALE_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import { memberDirectorySchemaQuery } from '@/shared/members/useMemberSearch';
import type { DirectoryPage, DirectorySchema } from '@/shared/members/directoryModels';
import {
    directoryQuerySignature,
    readDirectorySelection,
    requestFromAddress,
    type DirectoryRequest,
} from './selection';

const REFUSED_FILTER = ['directory_filter_unavailable', 'directory_invalid_parameter'];
const isRefusedFilter = (error: unknown): boolean =>
    REFUSED_FILTER.includes(
        (error as { response?: { data?: { code?: string } } } | null)?.response?.data?.code ?? '',
    );

const NOBODY: DirectoryPage = { items: [], total: 0, page: 1, per_page: 20, total_pages: 0 };

/** The shared schema is missing, was invalidated, or is older than its lifetime. */
const schemaIsStale = (client: QueryClient): boolean => {
    const state = client.getQueryState<DirectorySchema>(memberDirectorySchemaQuery.queryKey);
    return (
        state?.data === undefined ||
        state.isInvalidated ||
        Date.now() - state.dataUpdatedAt >= NETWORK_QUERY_STALE_TIME.routeMetadata
    );
};

/** The members an address asks for, and the filters there are, which come with the first page. */
export function useDirectoryMembers(params: URLSearchParams, settledSearch: string) {
    const client = useQueryClient();
    // The schema lives in the shared cache rather than in this component, so a return to a cached list still has its filters.
    const { data: schema = null } = useQuery({
        ...memberDirectorySchemaQuery,
        enabled: false,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const selection = schema ? readDirectorySelection(params, schema) : null;
    const unavailable = selection?.unavailable ?? [];

    // eslint-disable-next-line @tanstack/query/exhaustive-deps -- the signature excludes the schema so loading it never refetches.
    const query = useInfiniteQuery({
        queryKey: ['members', 'directory', directoryQuerySignature(params, settledSearch)],
        queryFn: async ({ pageParam, signal }) => {
            let request: DirectoryRequest | null = selection ?? requestFromAddress(params);
            // Short names are only read by the server with the schema, which the first page then brings back.
            let include: 'schema' | undefined =
                selection && !schemaIsStale(client) ? undefined : 'schema';
            if (!request) {
                const read = readDirectorySelection(
                    params,
                    await client.fetchQuery(memberDirectorySchemaQuery),
                );
                // The page asks to drop such a filter before it shows anybody.
                if (read.unavailable.length) return NOBODY;
                request = read;
                include = undefined;
            }
            try {
                const page = await getDirectoryMembers(
                    {
                        per_page: 20,
                        page: pageParam,
                        sort: request.sort,
                        search: settledSearch || undefined,
                        member_type: request.memberType || undefined,
                        filters: request.filters,
                        include,
                    },
                    signal,
                );
                if (page.schema)
                    client.setQueryData(memberDirectorySchemaQuery.queryKey, page.schema);
                return page;
            } catch (error) {
                // With the schema the page can say which filter is gone, and offer to drop it.
                if (include && isRefusedFilter(error))
                    await client.fetchQuery(memberDirectorySchemaQuery).catch(() => null);
                throw error;
            }
        },
        enabled: unavailable.length === 0,
        initialPageParam: 1,
        getNextPageParam: (last) => (last.page < last.total_pages ? last.page + 1 : undefined),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        // Keep the current list on screen while a new sort, search or filter loads.
        placeholderData: keepPreviousRouteData,
    });
    return { schema, selection, unavailable, query };
}
