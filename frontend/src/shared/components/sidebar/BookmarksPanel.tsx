import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { NetworkBookmark, UpdateNetworkBookmarkInput } from '@/api';
import { toast } from '@/shared/feedback';
import { displayLocale } from '@/shared/i18n/locale';
import { __ } from '@/shared/i18n/wordpress';
import { pageName } from '@/shared/navigation/usePageTitle';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import {
    shellRestDelete,
    shellRestGet,
    shellRestPatch,
    shellRestPost,
} from '@/shared/utils/shellRest';
import BookmarkMenu from '../BookmarkMenu';
import Icon from '../ShellIcon';
import { PanelEmpty, PanelFailed, PanelLoading } from './PanelParts';

const BOOKMARKS = 'iarf/v1/bookmarks';

function whereAndWhen(bookmark: NetworkBookmark) {
    let host = '';
    try {
        host = new URL(bookmark.url, window.location.origin).hostname.replace(/^www\./, '');
    } catch {
        // An address that cannot be read has no host to show.
    }
    const saved = new Date(Number(bookmark.created) * 1000);
    const date =
        bookmark.created && !Number.isNaN(saved.getTime())
            ? saved.toLocaleDateString(displayLocale(), { month: 'short', day: 'numeric' })
            : '';
    return [host, date].filter(Boolean).join(' · ');
}

function RenameBookmark({
    bookmark,
    isSaving,
    onSave,
    onCancel,
}: {
    bookmark: NetworkBookmark;
    isSaving: boolean;
    onSave: (title: string) => void;
    onCancel: () => void;
}) {
    const [draft, setDraft] = useState(bookmark.title);
    const title = draft.trim();
    return (
        <form
            className="flex items-center gap-2 p-3"
            onSubmit={(event) => {
                event.preventDefault();
                if (title) onSave(title);
            }}
            onKeyDown={(event) => {
                if (event.key !== 'Escape') return;
                // Only the renaming ends; the panel stays.
                event.preventDefault();
                onCancel();
            }}
        >
            <input
                aria-label={__('Bookmark name', 'iarf-network')}
                autoFocus
                maxLength={160}
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                className="min-w-0 flex-1 rounded-lg border border-gray-300 px-2.5 py-2 text-sm text-gray-800"
            />
            <button
                type="submit"
                aria-label={__('Save bookmark name', 'iarf-network')}
                disabled={!title || isSaving}
                className="btn-icon flyout-order-button"
            >
                <Icon name="check" />
            </button>
            <button
                type="button"
                aria-label={__('Cancel renaming', 'iarf-network')}
                onClick={onCancel}
                className="btn-icon flyout-order-button"
            >
                <Icon name="times" />
            </button>
        </form>
    );
}

export default function BookmarksPanel() {
    const queryClient = useQueryClient();
    const [renaming, setRenaming] = useState<string | number | null>(null);
    const query = useQuery({
        queryKey: ['bookmarks'],
        queryFn: ({ signal }) => shellRestGet<NetworkBookmark[]>(BOOKMARKS, signal),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const bookmarks = Array.isArray(query.data) ? query.data : [];
    const reload = () => queryClient.invalidateQueries({ queryKey: ['bookmarks'] });

    const add = useMutation({
        mutationFn: () =>
            shellRestPost(BOOKMARKS, { title: pageName(), url: window.location.href }),
        onSuccess: () => {
            void reload();
            toast.success(__('Bookmark added!', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to add bookmark.', 'iarf-network')),
    });
    const remove = useMutation({
        mutationFn: (id: string | number) => shellRestDelete(`${BOOKMARKS}/${id}`),
        onSuccess: reload,
        onError: () => toast.error(__('The bookmark could not be deleted.', 'iarf-network')),
    });
    const update = useMutation({
        mutationFn: ({ id, data }: { id: string | number; data: UpdateNetworkBookmarkInput }) =>
            shellRestPatch<NetworkBookmark[]>(`${BOOKMARKS}/${id}`, data),
        onSuccess: (updated) => {
            queryClient.setQueryData(['bookmarks'], updated);
            setRenaming(null);
        },
        onError: () => toast.error(__('The bookmark could not be updated.', 'iarf-network')),
    });

    return (
        <div className="flyout-content active sidebar-preview-panel sidebar-preview-panel--muted">
            <div className="sidebar-preview-toolbar">
                <button
                    type="button"
                    onClick={() => add.mutate()}
                    disabled={add.isPending}
                    className="sidebar-preview-action sidebar-preview-action--primary"
                >
                    <span className="sidebar-preview-action-label">
                        <Icon
                            name={add.isPending ? 'spinner' : 'plus'}
                            className={`sidebar-preview-action-icon ${add.isPending ? 'animate-spin' : ''}`}
                        />
                        <span>{__('Bookmark current page', 'iarf-network')}</span>
                    </span>
                </button>
            </div>

            <div className="sidebar-preview-body">
                {query.isLoading ? (
                    <PanelLoading>{__('Loading bookmarks...', 'iarf-network')}</PanelLoading>
                ) : query.isLoadingError ? (
                    <PanelFailed query={query}>
                        {__('Your bookmarks could not be loaded.', 'iarf-network')}
                    </PanelFailed>
                ) : bookmarks.length === 0 ? (
                    <PanelEmpty icon="bookmark" title={__('No bookmarks yet', 'iarf-network')}>
                        {__('Add this page or save useful places as you browse.', 'iarf-network')}
                    </PanelEmpty>
                ) : (
                    <ul className="sidebar-preview-list">
                        {bookmarks.map((bookmark, index) => (
                            <li key={bookmark.id} className="bookmark-item relative">
                                {renaming === bookmark.id ? (
                                    <RenameBookmark
                                        bookmark={bookmark}
                                        isSaving={update.isPending}
                                        onSave={(title) =>
                                            update.mutate({ id: bookmark.id, data: { title } })
                                        }
                                        onCancel={() => setRenaming(null)}
                                    />
                                ) : (
                                    <>
                                        <a href={bookmark.url} className="sidebar-preview-card">
                                            <span className="sidebar-preview-card-row pr-8">
                                                <span className="sidebar-preview-card-icon">
                                                    <Icon name="bookmark" />
                                                </span>
                                                <span className="sidebar-preview-card-body">
                                                    <span className="sidebar-preview-card-title truncate">
                                                        {bookmark.title}
                                                    </span>
                                                    <span className="sidebar-preview-card-meta">
                                                        {whereAndWhen(bookmark)}
                                                    </span>
                                                </span>
                                            </span>
                                        </a>
                                        <BookmarkMenu
                                            title={bookmark.title}
                                            isFirst={index === 0}
                                            isLast={index === bookmarks.length - 1}
                                            isMoving={update.isPending}
                                            isDeleting={remove.isPending}
                                            onRename={() => setRenaming(bookmark.id)}
                                            onMove={(by) =>
                                                update.mutate({
                                                    id: bookmark.id,
                                                    data: { position: index + by },
                                                })
                                            }
                                            onDelete={() => remove.mutate(bookmark.id)}
                                        />
                                    </>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </div>
    );
}
