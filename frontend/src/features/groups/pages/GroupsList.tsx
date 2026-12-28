import React, { useState } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router';
import api from '@/api';
import { RouteLoading } from '@/shared/components/RouteLoading';
import { Button, IconButton, TextField } from '@/shared/components/ui';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { __, sprintf } from '@/shared/i18n/wordpress';
import {
    NETWORK_QUERY_GC_TIME,
    NETWORK_QUERY_STALE_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import GroupCard, { type DirectoryGroup, type GroupsViewMode } from '../components/GroupCard';

const settings = window.IARF_Settings || { user_id: 0 };
const PER_PAGE = 30;

type Shown = 'mine' | 'all';

/** Your own groups come first when you have any; the address keeps another choice. */
function useShownGroups() {
    const [searchParams, setSearchParams] = useSearchParams();
    const asked = searchParams.get('show');
    const usual: Shown = settings.initial_groups?.length ? 'mine' : 'all';
    const shown: Shown = asked === 'mine' || asked === 'all' ? asked : usual;
    const show = (next: Shown) =>
        setSearchParams(
            (current) => {
                const params = new URLSearchParams(current);
                params.set('show', next);
                return params;
            },
            { replace: true },
        );
    return [shown, show] as const;
}

export default function GroupsList() {
    const [searchTerm, setSearchTerm] = useState('');
    const [viewMode, setViewMode] = useState<GroupsViewMode>(() =>
        window.matchMedia('(max-width: 639px)').matches ? 'list' : 'grid',
    );
    const [shown, show] = useShownGroups();

    // The field updates on every keystroke; the request waits until typing pauses.
    const settledSearch = useDebouncedValue(searchTerm.trim());

    const {
        data,
        isLoading,
        isFetching,
        isError,
        error,
        refetch,
        hasNextPage,
        fetchNextPage,
        isFetchingNextPage,
    } = useInfiniteQuery({
        queryKey: ['groups', 'directory', shown, settledSearch],
        queryFn: ({ pageParam, signal }) =>
            api
                .get<DirectoryGroup[]>('buddypress/v1/groups', {
                    params: {
                        per_page: PER_PAGE,
                        page: pageParam,
                        type: 'active',
                        populate_extras: true,
                        user_id: shown === 'mine' ? Number(settings.user_id) : undefined,
                        search: settledSearch || undefined,
                    },
                    signal,
                })
                .then((res) => ({
                    groups: res.data,
                    pages: Number(res.headers['x-wp-totalpages']) || 1,
                })),
        initialPageParam: 1,
        getNextPageParam: (last, _all, page) => (page < last.pages ? page + 1 : undefined),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        // Keep the current groups on screen while a new search loads.
        placeholderData: keepPreviousRouteData,
    });
    const isSearching = (isFetching && !isFetchingNextPage) || searchTerm.trim() !== settledSearch;
    // Defensive check: the API might answer { code: ... } instead of a list.
    const isReadable = data?.pages.every((page) => Array.isArray(page.groups)) ?? false;
    const groups = isReadable ? (data?.pages.flatMap((page) => page.groups) ?? []) : [];

    // The heading and search field stay mounted in every state below, so the
    // field keeps its focus and text while results load or fail.
    let results: React.ReactNode;
    if (isLoading) {
        results = <RouteLoading label={__('Loading groups...', 'iarf-network')} />;
    } else if (isError && !groups.length) {
        results = (
            <div role="alert" className="space-y-3 p-10 text-center text-red-500">
                <p>
                    {sprintf(
                        /* translators: %s: the error returned by the server. */
                        __('Error loading groups: %s', 'iarf-network'),
                        getApiErrorMessage(error, __('Unknown error', 'iarf-network')),
                    )}
                </p>
                <Button onClick={() => void refetch()}>{__('Try again', 'iarf-network')}</Button>
            </div>
        );
    } else if (!isReadable) {
        results = (
            <div className="p-10 text-center text-muted">
                {__('No groups data available.', 'iarf-network')}
            </div>
        );
    } else if (groups.length === 0) {
        // One message for both views, outside the grid, saying how to widen the search.
        results = (
            <div
                role="status"
                aria-busy={isSearching}
                className={`mx-auto max-w-xl rounded-lg border border-dashed border-gray-300 bg-gray-50 px-6 py-10 text-center transition-opacity ${isSearching ? 'opacity-60' : ''}`}
            >
                {settledSearch ? (
                    <>
                        <p className="font-bold text-gray-800">
                            {sprintf(
                                /* translators: %s: the words the member searched for. */
                                __('No groups match “%s”.', 'iarf-network'),
                                settledSearch,
                            )}
                        </p>
                        <p className="mt-2 text-sm text-muted">
                            {__(
                                'Search looks at group names and descriptions. Try fewer or shorter words, or clear the search to see every group.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="mt-4 flex flex-wrap justify-center gap-2">
                            {shown === 'mine' && (
                                <Button variant="primary" onClick={() => show('all')}>
                                    {__('Search all groups', 'iarf-network')}
                                </Button>
                            )}
                            <Button onClick={() => setSearchTerm('')}>
                                {__('Clear search', 'iarf-network')}
                            </Button>
                        </div>
                    </>
                ) : shown === 'mine' ? (
                    <>
                        <p className="text-muted">
                            {__('You have not joined a group yet.', 'iarf-network')}
                        </p>
                        <Button className="mt-4" variant="primary" onClick={() => show('all')}>
                            {__('See all groups', 'iarf-network')}
                        </Button>
                    </>
                ) : (
                    <p className="text-muted">{__('No groups found.', 'iarf-network')}</p>
                )}
            </div>
        );
    } else {
        results = (
            <div
                aria-busy={isSearching}
                className={`transition-opacity ${isSearching ? 'opacity-60' : ''}`}
            >
                <div
                    className={
                        viewMode === 'grid'
                            ? 'grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8 items-stretch'
                            : undefined
                    }
                >
                    {groups.map((group) => (
                        <GroupCard key={group.id} group={group} viewMode={viewMode} />
                    ))}
                </div>
                {hasNextPage && (
                    <div className="mt-6 text-center">
                        <Button
                            disabled={isFetchingNextPage}
                            onClick={() => void fetchNextPage()}
                            label={
                                isFetchingNextPage
                                    ? __('Loading...', 'iarf-network')
                                    : __('Load More', 'iarf-network')
                            }
                        />
                    </div>
                )}
            </div>
        );
    }

    return (
        <>
            <div className="mb-4 flex flex-col justify-between gap-3 md:mb-8 md:flex-row md:items-center">
                <div>
                    <h1 className="text-2xl md:text-3xl font-heading text-gray-900">
                        {__('Groups', 'iarf-network')}
                    </h1>
                    <p className="hidden text-muted md:block">
                        {__('Discover communities and join the conversation.', 'iarf-network')}
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <div
                        role="group"
                        aria-label={__('Groups to show', 'iarf-network')}
                        className="flex flex-1 gap-1 rounded-lg bg-gray-100 p-1 md:flex-none"
                    >
                        {(
                            [
                                ['mine', __('My groups', 'iarf-network')],
                                ['all', __('All groups', 'iarf-network')],
                            ] as const
                        ).map(([value, label]) => (
                            <Button
                                key={value}
                                className="flex-1"
                                size="sm"
                                aria-pressed={shown === value}
                                variant={shown === value ? 'selected' : 'ghost'}
                                onClick={() => show(value)}
                                label={label}
                            />
                        ))}
                    </div>
                    <div
                        role="group"
                        aria-label={__('Layout', 'iarf-network')}
                        className="flex gap-1 rounded-lg bg-gray-100 p-1"
                    >
                        {(
                            [
                                ['grid', 'th-large', __('Grid View', 'iarf-network')],
                                ['list', 'list', __('List View', 'iarf-network')],
                            ] as const
                        ).map(([value, icon, label]) => (
                            <IconButton
                                key={value}
                                size="sm"
                                icon={icon}
                                aria-label={label}
                                title={label}
                                aria-pressed={viewMode === value}
                                variant={viewMode === value ? 'selected' : 'ghost'}
                                onClick={() => setViewMode(value)}
                            />
                        ))}
                    </div>

                    <div className="w-full md:w-64">
                        <TextField
                            icon="search"
                            shellClassName="h-[40px]"
                            aria-label={__('Search groups', 'iarf-network')}
                            placeholder={__('Search groups...', 'iarf-network')}
                            value={searchTerm}
                            onChange={(e) => setSearchTerm(e.target.value)}
                        />
                    </div>
                </div>
            </div>

            {results}
        </>
    );
}
