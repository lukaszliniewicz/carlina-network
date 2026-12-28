import { useEffect } from 'react';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { getLibraryWorkspaceUrl } from '@/shared/navigation/libraryWorkspace';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useOutletContext } from 'react-router';
import { deleteBookmark, getBookmarks } from '@/api';
import Icon from '@/shared/components/Icon';
import { confirmDialog } from '@/shared/feedback';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { settings } from './memberModels';
import type { MemberOutletContext } from './memberModels';
import LoadFailed from '@/shared/components/ui/LoadFailed';

export function MemberLibrary() {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const destination = settings.has_free_library && isOwnProfile ? getLibraryWorkspaceUrl() : '';
    useEffect(() => {
        if (destination) window.location.replace(destination);
    }, [destination]);
    if (!destination)
        return (
            <p className="p-6 text-gray-500">
                {__('This Library workspace is unavailable.', 'iarf-network')}
            </p>
        );
    return (
        <p className="p-6 text-gray-500">
            {__('Opening My Library…', 'iarf-network')}{' '}
            <a className="text-primary underline" href={destination}>
                {__('Open My Library', 'iarf-network')}
            </a>
        </p>
    );
}

export function MemberBookmarks() {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const queryClient = useQueryClient();

    const query = useQuery({
        queryKey: ['bookmarks'],
        queryFn: () => getBookmarks(),
        enabled: isOwnProfile,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: bookmarks, isLoading } = query;

    const deleteMutation = useMutation({
        mutationFn: (id: string | number) => deleteBookmark(id),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['bookmarks'] }),
    });

    if (!isOwnProfile) return null;

    if (isLoading)
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading bookmarks...', 'iarf-network')}
            </div>
        );

    if (query.isLoadingError) return <LoadFailed query={query} />;

    if (!bookmarks || bookmarks.length === 0) {
        return (
            <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                <Icon name="bookmark" className="text-4xl text-gray-300 mb-3" />
                <p className="text-gray-500 font-medium">
                    {__('No bookmarks yet.', 'iarf-network')}
                </p>
                <p className="text-sm text-gray-500">
                    {__('Bookmark pages from the sidebar to see them here.', 'iarf-network')}
                </p>
            </div>
        );
    }

    return (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {bookmarks.map((bm) => (
                <div
                    key={bm.id}
                    className="bg-white border border-gray-200 p-4 rounded-lg flex justify-between items-center group"
                >
                    <div className="min-w-0">
                        <a
                            href={bm.url}
                            className="font-bold text-gray-800 hover:text-primary block truncate"
                        >
                            {bm.title}
                        </a>
                        <a
                            href={bm.url}
                            className="text-xs text-gray-500 block truncate hover:underline"
                        >
                            {bm.url}
                        </a>
                        <span className="text-xs text-gray-500 mt-1 block">
                            {sprintf(
                                /* translators: %s: the date the bookmark was created. */
                                __('Added %s', 'iarf-network'),
                                new Date(bm.created * 1000).toLocaleDateString(displayLocale()),
                            )}
                        </span>
                    </div>
                    <button
                        type="button"
                        disabled={deleteMutation.isPending}
                        onClick={async () => {
                            if (
                                await confirmDialog({
                                    title: __('Remove this bookmark?', 'iarf-network'),
                                    message: bm.title,
                                    confirmLabel: __('Remove', 'iarf-network'),
                                    tone: 'danger',
                                })
                            )
                                deleteMutation.mutate(bm.id);
                        }}
                        aria-label={sprintf(
                            /* translators: %s: the title of the bookmark. */
                            __('Remove %s', 'iarf-network'),
                            bm.title,
                        )}
                        className="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-red-500 hover:bg-red-50 rounded-full transition-colors reveal-on-hover group-hover:opacity-100"
                    >
                        <Icon name="trash" />
                    </button>
                </div>
            ))}
        </div>
    );
}
