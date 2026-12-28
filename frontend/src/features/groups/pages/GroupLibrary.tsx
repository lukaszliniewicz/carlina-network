import { decodeHtmlText } from '@/shared/utils/serverText';
import { useState, useEffect, useRef } from 'react';
import { useOutletContext } from 'react-router';
import { useQuery, useMutation, useQueryClient, useInfiniteQuery } from '@tanstack/react-query';
import api from '@/api';
import type { LibraryCollection, LibraryItem } from '@/api';
import type { Group } from '@/types';
import { TextField } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_STALE_TIME, NETWORK_QUERY_GC_TIME } from '@/shared/query/networkQueryPolicy';
import Icon from '@/shared/components/Icon';
import type { GroupOutletContext } from './groupOutletContext';

const settings = window.IARF_Settings || { user_id: 0 };
interface GroupLibraryPage {
    items: LibraryItem[];
    nextPage?: number;
}

interface GroupLibraryItemCardProps {
    item: LibraryItem;
    libraryBaseUrl: string;
    isGroupAdmin: boolean;
}

const GroupLibraryItemCard = ({
    item,
    libraryBaseUrl,
    isGroupAdmin,
}: GroupLibraryItemCardProps) => {
    const typeLabel = item.terms?.type?.[0]?.name || __('Resource', 'iarf-network');
    const year = item.date_created ? new Date(item.date_created).getFullYear() : '';
    const libraryBasePath = libraryBaseUrl.replace(/\/$/, '');

    return (
        <div className="bg-white border border-gray-200 rounded-xl overflow-hidden hover:shadow-md transition-shadow group flex flex-col h-full">
            <a
                href={item.permalink}
                className="relative block aspect-video bg-gray-100 overflow-hidden flex-shrink-0 border-b border-gray-100"
            >
                {item.thumbnail_url ? (
                    <img
                        loading="lazy"
                        decoding="async"
                        src={item.thumbnail_url}
                        alt=""
                        className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500"
                    />
                ) : (
                    <div className="w-full h-full flex items-center justify-center text-gray-500">
                        <Icon name="book" className="text-4xl" />
                    </div>
                )}
                <div className="absolute top-0 left-0 bg-gray-900/80 text-white text-[11px] uppercase font-bold px-2.5 py-1 rounded-br-lg z-10 backdrop-blur-sm tracking-wider">
                    {typeLabel}
                </div>
                {item.visibility === 'private' && (
                    <div className="absolute top-2 right-2 bg-amber-100 text-amber-800 border border-amber-200 text-[11px] uppercase font-bold px-1.5 py-0.5 rounded shadow-sm z-10">
                        <Icon name="lock" className="mr-1" />
                        {__('Private', 'iarf-network')}
                    </div>
                )}
            </a>

            <div className="p-4 flex-1 flex flex-col min-w-0">
                <h3 className="font-bold text-gray-900 mb-1.5 leading-snug line-clamp-2">
                    <a
                        href={item.permalink}
                        className="hover:text-primary transition-colors no-underline"
                    >
                        {item.title}
                    </a>
                </h3>
                <div className="text-xs text-gray-500 flex flex-wrap gap-x-2 items-center mb-3">
                    {item.item_author && (
                        <span className="font-medium truncate max-w-[150px]">
                            {item.item_author}
                        </span>
                    )}
                    {item.item_author && year && <span>&bull;</span>}
                    {year && <span>{year}</span>}
                </div>

                <div className="mt-auto pt-3 border-t border-gray-50 flex items-center justify-between">
                    <span className="text-[11px] uppercase font-bold text-gray-500">
                        {sprintf(
                            _n('%d File', '%d Files', item.assets?.length || 0, 'iarf-network'),
                            item.assets?.length || 0,
                        )}
                    </span>
                    <div className="flex gap-2">
                        {isGroupAdmin && libraryBasePath && (
                            <a
                                href={`${libraryBasePath}/edit-item/${item.id}`}
                                className="text-gray-500 hover:text-primary p-1.5 rounded transition-colors"
                                title={__('Edit Resource', 'iarf-network')}
                            >
                                <Icon name="pen" className="text-xs" />
                            </a>
                        )}
                        <a
                            href={item.permalink}
                            className="text-xs font-bold text-primary bg-blue-50 hover:bg-primary hover:text-white px-3 py-1.5 rounded-lg transition-colors no-underline"
                        >
                            {__('View', 'iarf-network')}
                        </a>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default function GroupLibrary() {
    const { group } = useOutletContext<GroupOutletContext>();
    return <GroupLibraryContent key={String(group.id)} group={group} />;
}

interface GroupLibraryCollectionItemsProps {
    collection: LibraryCollection;
    searchTerm: string;
    libraryBaseUrl: string;
    isGroupAdmin: boolean;
    /** The collection's title when the group has several, otherwise null. */
    heading: string | null;
    addItemUrl: string | null;
    onClearSearch: () => void;
}

/** One of the group's collections: its items, under its title when the group has more than one. */
function GroupLibraryCollectionItems({
    collection,
    searchTerm,
    libraryBaseUrl,
    isGroupAdmin,
    heading,
    addItemUrl,
    onClearSearch,
}: GroupLibraryCollectionItemsProps) {
    const shareToken = collection.sharing_token || collection.share_token || '';
    const {
        data: itemsData,
        isLoading: isItemsLoading,
        isError: isItemsError,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
    } = useInfiniteQuery({
        queryKey: ['group-library-items', collection.id, searchTerm, shareToken],
        queryFn: async ({ pageParam = 1 }) => {
            const res = await api.get<LibraryItem[]>('free-library/v1/items', {
                params: {
                    collections: collection.id,
                    per_page: 12,
                    page: pageParam,
                    search: searchTerm || undefined,
                    share_token: shareToken,
                },
            });

            const totalPages = parseInt(res.headers['x-wp-totalpages'], 10) || 1;

            const page: GroupLibraryPage = {
                items: Array.isArray(res.data) ? res.data : [],
                nextPage: pageParam < totalPages ? pageParam + 1 : undefined,
            };
            return page;
        },
        initialPageParam: 1,
        getNextPageParam: (lastPage) => lastPage.nextPage,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const items = itemsData?.pages.flatMap((page) => page.items) || [];
    const sectionClass = heading === null ? undefined : 'mt-8';
    const headingRow =
        heading === null ? null : (
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-lg font-heading text-primary font-bold">{heading}</h3>
                {addItemUrl && (
                    <a
                        href={addItemUrl}
                        className="bg-primary text-white px-5 py-2 rounded-lg font-bold text-sm hover:opacity-90 shadow-sm flex items-center justify-center gap-2 no-underline whitespace-nowrap transition-opacity h-[38px]"
                    >
                        <Icon name="plus" /> {__('Add Resource', 'iarf-network')}
                    </a>
                )}
            </div>
        );

    if (isItemsError) {
        return (
            <section className={sectionClass}>
                {headingRow}
                <div className="p-12 text-center bg-red-50 border border-red-100 rounded-xl shadow-sm text-red-500">
                    <Icon name="exclamation-circle" className="text-2xl mb-3" />
                    <p>{__('Unable to load the group library.', 'iarf-network')}</p>
                </div>
            </section>
        );
    }

    if (isItemsLoading && items.length === 0) {
        return (
            <section className={sectionClass}>
                {headingRow}
                <div className="p-12 text-center text-gray-500">
                    <Icon name="spinner" className="animate-spin text-2xl mb-3" />
                    <p>{__('Loading Library...', 'iarf-network')}</p>
                </div>
            </section>
        );
    }

    return (
        <section className={sectionClass}>
            {headingRow}
            {items.length > 0 ? (
                <>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6 animate-fade-in">
                        {items.map((item) => (
                            <GroupLibraryItemCard
                                key={item.id}
                                item={item}
                                libraryBaseUrl={libraryBaseUrl}
                                isGroupAdmin={isGroupAdmin}
                            />
                        ))}
                    </div>

                    {hasNextPage && (
                        <div className="mt-8 text-center">
                            <button
                                type="button"
                                onClick={() => fetchNextPage()}
                                disabled={isFetchingNextPage}
                                className="bg-white border border-gray-300 text-gray-700 px-6 py-2.5 rounded-lg text-sm font-bold shadow-sm hover:bg-gray-50 transition-colors disabled:opacity-50"
                            >
                                {isFetchingNextPage
                                    ? __('Loading...', 'iarf-network')
                                    : __('Load More Resources', 'iarf-network')}
                            </button>
                        </div>
                    )}
                </>
            ) : (
                <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                    {searchTerm ? (
                        <>
                            <Icon name="search" className="text-4xl text-gray-300 mb-3" />
                            <p className="text-gray-500 font-medium">
                                {sprintf(
                                    /* translators: %s: the search term. */
                                    __('No results found for "%s".', 'iarf-network'),
                                    searchTerm,
                                )}
                            </p>
                            <button
                                type="button"
                                onClick={onClearSearch}
                                className="mt-2 text-sm text-primary font-bold hover:underline bg-transparent border-none p-0 outline-none"
                            >
                                {__('Clear Search', 'iarf-network')}
                            </button>
                        </>
                    ) : (
                        <>
                            <Icon name="folder-open" className="text-4xl text-gray-300 mb-3" />
                            <p className="text-gray-500 font-medium">
                                {__("This group's library is currently empty.", 'iarf-network')}
                            </p>
                            {isGroupAdmin && libraryBaseUrl && (
                                <p className="text-sm text-gray-500 mt-1">
                                    {__(
                                        'Click "Add Resource" above to share files and links with members.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                        </>
                    )}
                </div>
            )}
        </section>
    );
}

function GroupLibraryContent({ group }: { group: Group }) {
    const isGroupAdmin = group.user_status?.is_admin || group.user_status?.is_mod;
    const queryClient = useQueryClient();
    // Empty when the site has no Library page: the links that go to the Library are then left out.
    const libraryBaseUrl = settings.library_page_url || '';
    const [searchTerm, setSearchTerm] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const autoCollectionAttemptedRef = useRef(false);

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setDebouncedSearch(searchTerm);
        }, 400);

        return () => {
            window.clearTimeout(timer);
        };
    }, [searchTerm]);

    // A group can have several collections. The tab shows every one of them, in the order the server gives.
    const {
        data: collections,
        isLoading: isCollectionLoading,
        isError: isCollectionError,
    } = useQuery({
        queryKey: ['group-library-col', group.id],
        queryFn: () =>
            api
                .get<LibraryCollection[]>('free-library/v1/collections', {
                    params: { bp_group_id: group.id },
                })
                .then((res) => (Array.isArray(res.data) ? res.data : [])),
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const groupCollections = collections ?? [];
    const hasCollection = groupCollections.length > 0;
    const hasSeveral = groupCollections.length > 1;

    const ensureCollectionMutation = useMutation({
        // The page shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: () =>
            api
                .post<LibraryCollection>('free-library/v1/collections', {
                    // Stored on the collection and shown to every member, so these stay in
                    // English instead of taking the language of whoever opened the tab first.
                    title: `${decodeHtmlText(group.name)} Library`,
                    description: `Private resources for members of ${decodeHtmlText(group.name)}.`,
                    bp_group_id: group.id,
                    visibility: 'private',
                    display_mode: 'items',
                })
                .then((res) => res.data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-library-col', group.id] });
        },
    });
    const {
        mutate: ensureCollection,
        isPending: isEnsuringCollection,
        isError: didEnsureCollectionFail,
    } = ensureCollectionMutation;

    useEffect(() => {
        if (autoCollectionAttemptedRef.current) return;
        if (isCollectionLoading) return;
        if (hasCollection) return;
        if (!isGroupAdmin) return;

        autoCollectionAttemptedRef.current = true;
        ensureCollection();
    }, [hasCollection, ensureCollection, isCollectionLoading, isGroupAdmin]);

    const clearSearch = () => {
        setSearchTerm('');
        setDebouncedSearch('');
    };

    const addItemUrlFor = (collectionId: number) =>
        libraryBaseUrl
            ? `${libraryBaseUrl.replace(/\/$/, '')}/add-item?${new URLSearchParams({
                  collection_id: String(collectionId),
              }).toString()}`
            : '';

    if (isCollectionError) {
        return (
            <div className="p-12 text-center bg-red-50 border border-red-100 rounded-xl shadow-sm text-red-500">
                <Icon name="exclamation-circle" className="text-2xl mb-3" />
                <p>{__('Unable to load the group library.', 'iarf-network')}</p>
            </div>
        );
    }

    if (isCollectionLoading || isEnsuringCollection) {
        return (
            <div className="p-12 text-center text-gray-500">
                <Icon name="spinner" className="animate-spin text-2xl mb-3" />
                <p>{__('Loading Library...', 'iarf-network')}</p>
            </div>
        );
    }

    if (!hasCollection) {
        return (
            <div className="p-12 text-center bg-white border border-gray-200 rounded-xl shadow-sm text-gray-500">
                <Icon name="book" className="text-4xl mb-3 text-gray-300" />
                <p>
                    {isGroupAdmin
                        ? __('The group library is being configured.', 'iarf-network')
                        : __('The library has not been configured for this group.', 'iarf-network')}
                </p>
                {isGroupAdmin && didEnsureCollectionFail ? (
                    <p className="text-sm text-red-500 mt-2">
                        {__(
                            'Automatic setup failed. Please open Group Settings and save once as admin/mod, then retry.',
                            'iarf-network',
                        )}
                    </p>
                ) : null}
            </div>
        );
    }

    const debouncedSearchTerm = debouncedSearch.trim();

    return (
        <div className="bg-white p-6 md:p-8 rounded-xl border border-gray-200 shadow-sm animate-fade-in">
            <div className="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 border-b border-gray-100 pb-5 gap-4">
                <div className="flex-1">
                    <h2 className="text-2xl font-heading text-primary font-bold mb-1">
                        {__('Group Library', 'iarf-network')}
                    </h2>
                    <p className="text-sm text-gray-500">
                        {__(
                            'Private resources and files shared exclusively with members of this group.',
                            'iarf-network',
                        )}
                    </p>
                </div>

                <div className="flex flex-col sm:flex-row gap-3 w-full md:w-auto">
                    <TextField
                        icon="search"
                        shellClassName="w-full sm:w-64"
                        placeholder={__('Search library...', 'iarf-network')}
                        value={searchTerm}
                        onChange={(e) => setSearchTerm(e.target.value)}
                    />

                    {isGroupAdmin && !hasSeveral && libraryBaseUrl && (
                        <a
                            href={addItemUrlFor(groupCollections[0].id)}
                            className="bg-primary text-white px-5 py-2 rounded-lg font-bold text-sm hover:opacity-90 shadow-sm flex items-center justify-center gap-2 no-underline whitespace-nowrap transition-opacity h-[38px]"
                        >
                            <Icon name="plus" /> {__('Add Resource', 'iarf-network')}
                        </a>
                    )}
                </div>
            </div>

            {groupCollections.map((collection) => (
                <GroupLibraryCollectionItems
                    key={collection.id}
                    collection={collection}
                    searchTerm={debouncedSearchTerm}
                    libraryBaseUrl={libraryBaseUrl}
                    isGroupAdmin={Boolean(isGroupAdmin)}
                    heading={hasSeveral ? (collection.title ?? '') : null}
                    addItemUrl={hasSeveral && isGroupAdmin ? addItemUrlFor(collection.id) : null}
                    onClearSearch={clearSearch}
                />
            ))}
        </div>
    );
}
