import React, { useId, useState, useMemo } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useOutletContext } from 'react-router';
import { useForm, Controller, useWatch } from 'react-hook-form';
import api, {
    createGroupPage,
    deleteGroupPage,
    getGroupPageRevisions,
    getGroupPagesForManagement,
    previewGroupPage,
    restoreGroupPage,
    restoreGroupPageRevision,
    updateGroupPage,
    type GroupPageFormData,
    type GroupPagePreview,
} from '@/api';
import RichTextEditor from '@/shared/components/RichTextEditor';
import Icon from '../../../shared/components/Icon';
import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import Heading from '@/shared/components/ui/Heading';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import GroupPageConflict from './GroupPageConflict';
import GroupPageSandbox from './GroupPageSandbox';
import SafeHtml from '@/shared/components/SafeHtml';
import { interpolate } from '@/shared/i18n/interpolate';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorStatus } from '@/shared/utils/errors';
import type { Group, GroupNavigationItem, GroupPage } from '@/types';
import {
    buildGroupNavigationTree,
    getGroupNavigationParentOptions,
    moveGroupNavigationItem,
    moveGroupNavigationSibling,
    type GroupNavigationDropPosition,
    type GroupNavigationTreeItem,
    renamedTabNames,
} from '../navigation/groupNavigation';

type GroupManagePagesProps = {
    groupId: number;
};

type GroupManagePagesWorkspaceProps = GroupManagePagesProps & {
    group: Group;
};

type DropTarget = {
    id: string;
    position: GroupNavigationDropPosition;
};

type ReorderPageInput = {
    id: number;
    parent_id: number;
    menu_order: number;
};

type NavigationSettingsInput = {
    order: string[];
    names: Record<string, string>;
};

/** A save refused as changed elsewhere, kept beside the draft until the member chooses. */
type PageConflict = {
    pageId: number;
    latest: GroupPage;
    status: GroupPageFormData['status'];
};

type NavigationLayoutInput = {
    items: GroupNavigationItem[];
    names: Record<string, string>;
};

export default function GroupManagePages({ groupId }: GroupManagePagesProps) {
    const { group } = useOutletContext<{ group: Group }>();
    return <GroupManagePagesWorkspace groupId={groupId} group={group} />;
}

function GroupManagePagesWorkspace({ groupId, group }: GroupManagePagesWorkspaceProps) {
    const fieldId = useId();
    const queryClient = useQueryClient();
    const [showForm, setShowForm] = useState(false);
    const picturesPending = usePicturesPending();
    const [editingPage, setEditingPage] = useState<GroupPage | null>(null);
    const [preview, setPreview] = useState<GroupPagePreview | null>(null);
    const [pageConflict, setPageConflict] = useState<PageConflict | null>(null);

    // The layout being saved shows at once; otherwise the navigation is the one the server holds.
    // Only this list follows the group: the page editor below keeps its state when the navigation
    // changes, so what is typed in it is not lost.
    const [pendingLayout, setPendingLayout] = useState<NavigationLayoutInput | null>(null);
    const navSnapshot = JSON.stringify(group.nav_items || []);
    const serverLayout = useMemo<NavigationLayoutInput>(
        () => ({ items: group.nav_items || [], names: renamedTabNames(group.nav_items || []) }),
        [group.nav_items],
    );
    const layout = pendingLayout ?? serverLayout;
    const navItems = layout.items;
    const tabNames = layout.names;
    // A navigation that has changed on the server replaces a layout that was waiting to be saved.
    const [snapshotSeen, setSnapshotSeen] = useState(navSnapshot);
    if (navSnapshot !== snapshotSeen) {
        setSnapshotSeen(navSnapshot);
        setPendingLayout(null);
    }

    // Drag and Drop State
    const [draggedId, setDraggedId] = useState<string | null>(null);
    const [dropTarget, setDropTarget] = useState<DropTarget | null>(null);

    const { register, handleSubmit, reset, control, setValue, formState } =
        useForm<GroupPageFormData>({
            defaultValues: {
                title: '',
                content: '',
                code_mode: false,
                parent_id: 0,
                page_type: 'standard',
                custom_link: '',
                navigation_slug: '',
                status: 'publish',
            },
        });
    const isCodeMode = useWatch({ control, name: 'code_mode' });
    const pageType = useWatch({ control, name: 'page_type' });
    const { isDirty } = formState;
    useUnsavedWork(showForm && isDirty);
    const resetPageForm = (page: GroupPage | null = null) => {
        reset(
            page
                ? {
                      title: page.title,
                      content: page.raw_content || '',
                      code_mode: page.code_mode || false,
                      parent_id: page.parent_id || 0,
                      page_type: page.page_type || 'standard',
                      custom_link: page.custom_link || '',
                      navigation_slug: page.navigation_slug || page.slug || '',
                      status: page.status === 'draft' ? 'draft' : 'publish',
                  }
                : {
                      title: '',
                      content: '',
                      code_mode: false,
                      parent_id: 0,
                      page_type: 'standard',
                      custom_link: '',
                      navigation_slug: '',
                      status: 'publish',
                  },
        );
    };
    const openPageEditor = (page: GroupPage) => {
        resetPageForm(page);
        setEditingPage(page);
        setPageConflict(null);
        setShowForm(true);
    };
    const openNewPageEditor = () => {
        resetPageForm();
        setEditingPage(null);
        setPageConflict(null);
        setShowForm(true);
    };

    const { data: pages, isLoading } = useQuery({
        queryKey: ['group-pages', groupId],
        queryFn: () => getGroupPagesForManagement(groupId),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const createMutation = useMutation({
        mutationFn: (data: GroupPageFormData) => createGroupPage(groupId, data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group'] });
            setShowForm(false);
        },
        onError: () => toast.error(__('The page could not be created.', 'iarf-network')),
    });

    const updateMutation = useMutation({
        mutationFn: (variables: {
            pageId: number;
            revision: string | number;
            data: GroupPageFormData;
        }) =>
            updateGroupPage(variables.pageId, {
                ...variables.data,
                expected_revision: variables.revision,
            }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group'] });
            setShowForm(false);
            setEditingPage(null);
            setPageConflict(null);
        },
        onError: async (error: unknown, variables) => {
            if (getApiErrorStatus(error) !== 409) {
                toast.error(__('The page could not be saved.', 'iarf-network'));
                return;
            }
            // The newer version is shown beside the draft, which waits for the member to choose.
            try {
                const latestPages = await queryClient.fetchQuery({
                    queryKey: ['group-pages', groupId],
                    queryFn: () => getGroupPagesForManagement(groupId),
                    staleTime: 0,
                });
                const latest = latestPages.find((item) => item.id === variables.pageId);
                if (latest) {
                    setPageConflict({
                        pageId: variables.pageId,
                        latest,
                        status: variables.data.status,
                    });
                    return;
                }
            } catch {
                // The message below says what to do.
            }
            toast.error(
                __(
                    'This page changed elsewhere. Reload the latest version before saving again.',
                    'iarf-network',
                ),
            );
        },
    });

    const deleteMutation = useMutation({
        mutationFn: (page: GroupPage) => deleteGroupPage(page.id, page.expected_revision),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group'] });
            toast.success(__('Page moved to trash.', 'iarf-network'));
        },
        onError: (error: unknown) => {
            if (getApiErrorStatus(error) === 409) {
                queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
                toast.error(
                    __(
                        'This page changed elsewhere. Reload it before moving it to trash.',
                        'iarf-network',
                    ),
                );
            } else {
                toast.error(__('The page could not be moved to trash.', 'iarf-network'));
            }
        },
    });

    const restoreMutation = useMutation({
        mutationFn: (page: GroupPage) => restoreGroupPage(page.id, page.expected_revision),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group'] });
            toast.success(__('Page restored.', 'iarf-network'));
        },
        onError: (error: unknown) => {
            if (getApiErrorStatus(error) === 409) {
                queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
                toast.error(
                    __('This page changed elsewhere. Reload it before restoring.', 'iarf-network'),
                );
            } else {
                toast.error(__('The page could not be restored.', 'iarf-network'));
            }
        },
    });

    const previewMutation = useMutation({
        mutationFn: (data: GroupPageFormData) => previewGroupPage(groupId, data),
        onSuccess: (result: GroupPagePreview) => setPreview(result),
        onError: () => toast.error(__('The preview could not be generated.', 'iarf-network')),
    });

    const revisionsQuery = useQuery({
        queryKey: ['group-page-revisions', editingPage?.id],
        queryFn: () => getGroupPageRevisions(editingPage?.id || 0),
        enabled: Boolean(editingPage?.id),
        staleTime: 0,
    });

    const restoreRevisionMutation = useMutation({
        mutationFn: (revisionId: number) =>
            restoreGroupPageRevision(
                editingPage?.id || 0,
                revisionId,
                editingPage?.expected_revision || 0,
            ),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group-page-revisions', editingPage?.id] });
            setEditingPage(null);
            setShowForm(false);
            toast.success(__('Earlier page version restored.', 'iarf-network'));
        },
        onError: (error: unknown) => {
            if (getApiErrorStatus(error) === 409) {
                queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
                toast.error(
                    __(
                        'This page changed elsewhere. Reload it before restoring a version.',
                        'iarf-network',
                    ),
                );
            } else {
                toast.error(__('The earlier page version could not be restored.', 'iarf-network'));
            }
        },
    });

    const navigationLayoutMutation = useMutation({
        mutationFn: async ({ items, names }: NavigationLayoutInput) => {
            const customPages: ReorderPageInput[] = items
                .filter(
                    (item): item is GroupNavigationItem & { id: number } =>
                        typeof item.id === 'number',
                )
                .map((item, index) => ({
                    id: item.id,
                    parent_id: item.parent_id || 0,
                    menu_order: index,
                }));
            const settingsInput: NavigationSettingsInput = {
                order: items.map((item) => item.slug),
                names,
            };

            // Persist the validated hierarchy first. A rejected hierarchy therefore
            // cannot leave the visible tab order pointing at a layout that was never saved.
            await api.post(`iarf/v1/groups/${groupId}/pages/reorder`, customPages);
            await api.post(`iarf/v1/groups/${groupId}/nav-order`, settingsInput);
        },
        // The layout stays on screen until the group has been reloaded with it.
        onSuccess: async () => {
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            await queryClient.invalidateQueries({ queryKey: ['group'] });
            setPendingLayout(null);
        },
        onError: () => {
            setPendingLayout(null);
            queryClient.invalidateQueries({ queryKey: ['group-pages', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group'] });
            toast.error(
                __(
                    'The full navigation layout could not be saved. The latest server state has been reloaded.',
                    'iarf-network',
                ),
            );
        },
    });

    const persistNavigationLayout = (
        items: GroupNavigationItem[],
        names: Record<string, string> = tabNames,
    ) => {
        setPendingLayout({ items, names });
        navigationLayoutMutation.mutate({ items, names });
    };

    // Tree Building
    const tree = useMemo<GroupNavigationTreeItem[]>(
        () => buildGroupNavigationTree(navItems),
        [navItems],
    );
    const parentOptions = useMemo(
        () => getGroupNavigationParentOptions(navItems, editingPage?.id),
        [editingPage?.id, navItems],
    );
    const navigationSaving = navigationLayoutMutation.isPending;

    const handleDragStart = (e: React.DragEvent<HTMLDivElement>, slug: string) => {
        if (navigationSaving) {
            e.preventDefault();
            return;
        }
        setDraggedId(slug);
        e.dataTransfer.effectAllowed = 'move';
        e.currentTarget.style.opacity = '0.5';
    };

    const handleDragEnd = (e: React.DragEvent<HTMLDivElement>) => {
        e.currentTarget.style.opacity = '1';
        setDraggedId(null);
        setDropTarget(null);
    };

    const handleDragOver = (
        e: React.DragEvent<HTMLDivElement>,
        targetItem: GroupNavigationItem,
    ) => {
        if (navigationSaving) return;
        e.preventDefault();
        e.stopPropagation();
        if (draggedId === targetItem.slug) return;

        const draggedItem = navItems.find((i) => i.slug === draggedId);
        if (!draggedItem) return;

        const rect = e.currentTarget.getBoundingClientRect();
        const y = e.clientY - rect.top;

        let position: GroupNavigationDropPosition = 'inside';
        if (y < rect.height * 0.25) position = 'before';
        else if (y > rect.height * 0.75) position = 'after';

        // Constraints for Default tabs and depth
        const isTargetDefault = !targetItem.id;
        const isDraggedDefault = !draggedItem.id;

        if (isDraggedDefault && targetItem.parent_id) {
            setDropTarget(null);
            return;
        }
        if (position === 'inside' && (isTargetDefault || isDraggedDefault)) position = 'after';

        setDropTarget({ id: targetItem.slug, position });
    };

    const handleDrop = (e: React.DragEvent<HTMLDivElement>, targetItem: GroupNavigationItem) => {
        e.preventDefault();
        e.stopPropagation();
        if (navigationSaving) return;
        if (!draggedId || !dropTarget || draggedId === targetItem.slug) {
            setDropTarget(null);
            return;
        }

        const newList = moveGroupNavigationItem(
            navItems,
            draggedId,
            targetItem.slug,
            dropTarget.position,
        );
        const changed = newList.some(
            (item, index) =>
                item.slug !== navItems[index]?.slug ||
                item.parent_id !== navItems[index]?.parent_id,
        );
        if (changed) persistNavigationLayout(newList);

        setDropTarget(null);
        setDraggedId(null);
    };

    const handleMoveArrows = (slug: string, direction: 'up' | 'down') => {
        if (navigationSaving) return;
        const newList = moveGroupNavigationSibling(navItems, slug, direction);
        const changed = newList.some((item, index) => item.slug !== navItems[index]?.slug);
        if (!changed) return;
        persistNavigationLayout(newList);
    };

    const handleRenameNative = async (item: GroupNavigationItem) => {
        if (navigationSaving) return;
        const currentName = tabNames[item.slug] || item.name;
        const newName = await promptDialog({
            title: __('Rename default tab', 'iarf-network'),
            message: __('Enter a new name for this tab.', 'iarf-network'),
            inputLabel: __('Tab name', 'iarf-network'),
            initialValue: currentName,
            required: true,
        });
        if (newName && newName.trim() !== '' && newName !== currentName) {
            const newNames = { ...tabNames, [item.slug]: newName.trim() };
            const renamed = navItems.map((i) =>
                i.slug === item.slug ? { ...i, name: newName.trim() } : i,
            );
            persistNavigationLayout(renamed, newNames);
        }
    };

    const handleEditCustom = (item: GroupNavigationItem) => {
        const fullPage = pages?.find((p) => p.id === item.id);
        if (fullPage) {
            openPageEditor(fullPage);
        }
    };

    const onSubmit = (
        data: GroupPageFormData,
        status: GroupPageFormData['status'] = data.status || 'publish',
    ) => {
        if (pageConflict) return;
        const payload = { ...data, status };
        if (editingPage) {
            updateMutation.mutate({
                pageId: editingPage.id,
                revision: editingPage.expected_revision,
                data: payload,
            });
        } else {
            createMutation.mutate(payload);
        }
    };

    // A draft of a published page takes the page offline, so the save asks first.
    const saveAsDraft = async (data: GroupPageFormData) => {
        if (editingPage?.status === 'publish') {
            const confirmed = await confirmDialog({
                message: __(
                    'Unpublish this page? Members will not be able to open it until it is published again.',
                    'iarf-network',
                ),
                confirmLabel: __('Unpublish page', 'iarf-network'),
                tone: 'danger',
            });
            if (!confirmed) return;
        }
        onSubmit(data, 'draft');
    };

    // Saves the draft as it stands in the form over the newer version, knowingly.
    const keepMyVersion = handleSubmit((data) => {
        if (!pageConflict) return;
        const { latest, status } = pageConflict;
        setPageConflict(null);
        setEditingPage(latest);
        updateMutation.mutate({
            pageId: latest.id,
            revision: latest.expected_revision,
            data: { ...data, status },
        });
    });
    const takeLatestVersion = async () => {
        if (!pageConflict) return;
        const { latest } = pageConflict;
        const replace = await confirmDialog({
            title: __('Use the latest version?', 'iarf-network'),
            message: __(
                'Your edits on this page will be replaced by the latest version.',
                'iarf-network',
            ),
            confirmLabel: __('Use the latest version', 'iarf-network'),
            tone: 'danger',
        });
        if (!replace) return;
        setPageConflict(null);
        setEditingPage(latest);
        resetPageForm(latest);
    };
    const closePageEditor = async () => {
        if (!(await confirmLeaving())) return;
        setShowForm(false);
        setEditingPage(null);
        setPageConflict(null);
    };

    if (isLoading)
        return (
            <div className="text-muted">
                <Icon name="spinner" className="animate-spin" /> {__('Loading...', 'iarf-network')}
            </div>
        );

    const managedPages = Array.isArray(pages) ? pages : [];
    const unpublishedPages = managedPages.filter(
        (page) => page.status !== 'publish' && page.status !== 'trash',
    );
    const deletedPages = managedPages.filter((page) => page.status === 'trash');

    const renderTree = (nodes: GroupNavigationTreeItem[], depth = 0): React.ReactNode => {
        return nodes.map((item, index) => (
            <div key={item.slug}>
                <div
                    draggable={!navigationSaving}
                    role="treeitem"
                    aria-level={depth + 1}
                    aria-disabled={navigationSaving || undefined}
                    onDragStart={(e) => handleDragStart(e, item.slug)}
                    onDragEnd={handleDragEnd}
                    onDragOver={(e) => handleDragOver(e, item)}
                    onDrop={(e) => handleDrop(e, item)}
                    className={`
                      relative flex justify-between items-center p-3 mb-2 rounded-lg border transition-all bg-white
                      ${navigationSaving ? 'cursor-wait opacity-70' : 'cursor-move'}
                      ${depth > 0 ? 'ml-8 border-l-4 border-l-gray-300' : 'border-gray-200'}
                      ${dropTarget?.id === item.slug && dropTarget.position === 'inside' ? 'ring-2 ring-primary bg-blue-50' : ''}
                      ${dropTarget?.id === item.slug && dropTarget.position === 'before' ? 'border-t-2 border-t-primary' : ''}
                      ${dropTarget?.id === item.slug && dropTarget.position === 'after' ? 'border-b-2 border-b-primary' : ''}
                      hover:shadow-md
                  `}
                >
                    <div className="flex items-center gap-3">
                        <Icon name="grip-vertical" className="text-gray-300" />
                        <span className="font-bold text-sm text-gray-800">{item.name}</span>
                        {!item.id && (
                            <span className="text-[11px] bg-gray-100 text-gray-600 font-bold uppercase tracking-wider px-1.5 py-0.5 rounded border border-gray-200">
                                {__('Default', 'iarf-network')}
                            </span>
                        )}
                        {!!item.id && item.code_mode && item.page_type === 'standard' && (
                            <span className="text-[11px] bg-red-100 text-red-700 font-bold uppercase tracking-wider px-1.5 py-0.5 rounded">
                                {__('Code', 'iarf-network')}
                            </span>
                        )}
                        {!!item.id && item.page_type === 'heading' && (
                            <span className="text-[11px] bg-gray-200 text-gray-700 font-bold uppercase tracking-wider px-1.5 py-0.5 rounded">
                                {__('Heading', 'iarf-network')}
                            </span>
                        )}
                        {!!item.id && item.page_type === 'link' && (
                            <span className="text-[11px] bg-blue-100 text-blue-700 font-bold uppercase tracking-wider px-1.5 py-0.5 rounded">
                                {__('Link', 'iarf-network')}
                            </span>
                        )}
                    </div>
                    <div className="flex items-center gap-1.5">
                        <div className="flex flex-col border border-gray-200 rounded overflow-hidden mr-2">
                            <button
                                type="button"
                                aria-label={sprintf(
                                    __('Move %s up among its siblings', 'iarf-network'),
                                    item.name,
                                )}
                                disabled={index === 0 || navigationSaving}
                                onClick={(e) => {
                                    e.stopPropagation();
                                    handleMoveArrows(item.slug, 'up');
                                }}
                                className="w-6 h-5 flex items-center justify-center bg-gray-50 hover:bg-gray-200 text-gray-500 border-b border-gray-200 text-xs m-0 border-x-0 border-t-0 rounded-none disabled:cursor-not-allowed disabled:opacity-30"
                            >
                                <Icon name="chevron-up" />
                            </button>
                            <button
                                type="button"
                                aria-label={sprintf(
                                    __('Move %s down among its siblings', 'iarf-network'),
                                    item.name,
                                )}
                                disabled={index === nodes.length - 1 || navigationSaving}
                                onClick={(e) => {
                                    e.stopPropagation();
                                    handleMoveArrows(item.slug, 'down');
                                }}
                                className="w-6 h-5 flex items-center justify-center bg-gray-50 hover:bg-gray-200 text-gray-500 text-xs m-0 border-none rounded-none disabled:cursor-not-allowed disabled:opacity-30"
                            >
                                <Icon name="chevron-down" />
                            </button>
                        </div>

                        {!item.id ? (
                            <button
                                type="button"
                                onClick={() => handleRenameNative(item)}
                                disabled={navigationSaving}
                                className="w-8 h-8 flex items-center justify-center bg-gray-50 border border-gray-200 rounded text-gray-500 hover:text-primary transition-colors m-0 disabled:cursor-not-allowed disabled:opacity-40"
                                title={__('Rename', 'iarf-network')}
                            >
                                <Icon name="pen" className="text-xs" />
                            </button>
                        ) : (
                            <>
                                <button
                                    type="button"
                                    aria-label={sprintf(__('Edit %s', 'iarf-network'), item.name)}
                                    onClick={() => handleEditCustom(item)}
                                    className="w-8 h-8 flex items-center justify-center bg-gray-50 border border-gray-200 rounded text-gray-500 hover:text-primary transition-colors m-0"
                                >
                                    <Icon name="pen" className="text-xs" />
                                </button>
                                <button
                                    type="button"
                                    aria-label={sprintf(
                                        __('Move %s to trash', 'iarf-network'),
                                        item.name,
                                    )}
                                    onClick={async () => {
                                        const fullPage = managedPages.find(
                                            (page) => page.id === item.id,
                                        );
                                        if (
                                            fullPage &&
                                            (await confirmDialog({
                                                message: __(
                                                    'Move this page to the trash? It can be restored later.',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: __('Move to trash', 'iarf-network'),
                                                tone: 'danger',
                                            }))
                                        ) {
                                            deleteMutation.mutate(fullPage);
                                        }
                                    }}
                                    className="w-8 h-8 flex items-center justify-center bg-gray-50 border border-gray-200 rounded text-gray-500 hover:text-red-600 transition-colors m-0"
                                >
                                    <Icon name="trash" className="text-xs" />
                                </button>
                            </>
                        )}
                    </div>
                </div>
                {item.children && item.children.length > 0 && (
                    <div
                        role="group"
                        className="border-l-2 border-dashed border-gray-200 ml-4 pl-2"
                    >
                        {renderTree(item.children, depth + 1)}
                    </div>
                )}
            </div>
        ));
    };

    return (
        <div className="space-y-8">
            {/* UNIFIED NAVIGATION BUILDER */}
            <div className="bg-white p-6 rounded-xl border border-border">
                <div className="flex justify-between items-center mb-6">
                    <div>
                        <div className="flex items-center gap-3">
                            <h3 className="text-lg font-bold text-primary">
                                {__('Group Navigation', 'iarf-network')}
                            </h3>
                            {navigationSaving && (
                                <span className="text-xs font-bold text-primary animate-pulse">
                                    {__('Saving layout...', 'iarf-network')}
                                </span>
                            )}
                        </div>
                        <p className="text-xs text-gray-500 mt-1">
                            {interpolate(
                                __(
                                    'Reorder all tabs or create custom pages and dropdowns. Drag a custom page <strong>onto</strong> another to nest it.',
                                    'iarf-network',
                                ),
                                { strong: <strong /> },
                            )}
                        </p>
                    </div>
                    <button
                        onClick={openNewPageEditor}
                        disabled={navigationSaving}
                        className="text-sm bg-primary text-white font-bold px-4 py-2 rounded-lg shadow-sm hover:opacity-90 transition-opacity m-0 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <Icon name="plus" className="mr-1" /> {__('Add Page', 'iarf-network')}
                    </button>
                </div>
            </div>

            {showForm && (
                <form
                    inert={createMutation.isPending || updateMutation.isPending}
                    onSubmit={handleSubmit((data) => onSubmit(data, 'publish'))}
                    className="mb-8 p-6 bg-gray-50 rounded-xl border border-gray-200 animate-fade-in shadow-inner"
                >
                    {pageConflict && editingPage?.id === pageConflict.pageId && (
                        <GroupPageConflict
                            latest={pageConflict.latest}
                            busy={updateMutation.isPending}
                            onKeep={() => void keepMyVersion()}
                            onUseLatest={() => void takeLatestVersion()}
                        />
                    )}
                    <div className="flex justify-between items-center mb-4 pb-4 border-b border-gray-200">
                        <h4 className="font-bold text-gray-800 text-lg">
                            {editingPage
                                ? __('Edit Page', 'iarf-network')
                                : __('New Page', 'iarf-network')}
                        </h4>
                        <div className="flex bg-gray-200 p-1 rounded text-xs font-bold">
                            <button
                                type="button"
                                onClick={() => setValue('code_mode', false)}
                                disabled={pageType !== 'standard'}
                                className={`px-4 py-1.5 rounded transition-all ${!isCodeMode && pageType === 'standard' ? 'bg-white shadow-sm text-primary' : 'text-gray-500 hover:text-gray-700 disabled:opacity-50'}`}
                            >
                                {__('Visual Editor', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                onClick={() => setValue('code_mode', true)}
                                disabled={pageType !== 'standard'}
                                className={`px-4 py-1.5 rounded transition-all ${isCodeMode && pageType === 'standard' ? 'bg-white shadow-sm text-red-600' : 'text-gray-500 hover:text-gray-700 disabled:opacity-50'}`}
                            >
                                {__('HTML / CSS / JS', 'iarf-network')}
                            </button>
                        </div>
                    </div>

                    <div className="mb-4 bg-white p-1 rounded-lg border border-gray-200 inline-flex flex-wrap gap-1">
                        <label
                            className={`px-4 py-2 rounded-md text-sm font-bold cursor-pointer transition-colors ${pageType === 'standard' ? 'bg-primary text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'}`}
                        >
                            <input
                                type="radio"
                                value="standard"
                                {...register('page_type')}
                                className="hidden"
                            />
                            {__('Standard Page', 'iarf-network')}
                        </label>
                        <label
                            className={`px-4 py-2 rounded-md text-sm font-bold cursor-pointer transition-colors ${pageType === 'heading' ? 'bg-primary text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'}`}
                        >
                            <input
                                type="radio"
                                value="heading"
                                {...register('page_type')}
                                className="hidden"
                            />
                            {__('Heading (No Link)', 'iarf-network')}
                        </label>
                        <label
                            className={`px-4 py-2 rounded-md text-sm font-bold cursor-pointer transition-colors ${pageType === 'link' ? 'bg-primary text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'}`}
                        >
                            <input
                                type="radio"
                                value="link"
                                {...register('page_type')}
                                className="hidden"
                            />
                            {__('Custom Link', 'iarf-network')}
                        </label>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label
                                htmlFor={`${fieldId}-title`}
                                className="block text-xs font-bold text-gray-600 uppercase mb-1"
                            >
                                {__('Navigation Title', 'iarf-network')}
                            </label>
                            <input
                                id={`${fieldId}-title`}
                                {...register('title', { required: true })}
                                className="w-full p-2.5 border border-gray-300 rounded-lg focus:ring-1 focus:ring-primary focus:border-primary"
                                placeholder={__('e.g. Resources', 'iarf-network')}
                            />
                        </div>
                        <div>
                            <label
                                htmlFor={`${fieldId}-parent`}
                                className="block text-xs font-bold text-gray-600 uppercase mb-1"
                            >
                                {__('Parent Menu (Optional)', 'iarf-network')}
                            </label>
                            <select
                                id={`${fieldId}-parent`}
                                {...register('parent_id', { valueAsNumber: true })}
                                className="w-full p-2.5 border border-gray-300 rounded-lg bg-white focus:ring-1 focus:ring-primary focus:border-primary"
                            >
                                <option value="0">{__('-- Top Level --', 'iarf-network')}</option>
                                {parentOptions.map((option) => (
                                    <option
                                        key={option.id}
                                        value={option.id}
                                    >{`${'— '.repeat(option.depth)}${option.label}`}</option>
                                ))}
                            </select>
                        </div>
                    </div>

                    {pageType === 'link' && (
                        <div className="mb-4">
                            <label
                                htmlFor={`${fieldId}-link`}
                                className="block text-xs font-bold text-gray-600 uppercase mb-1"
                            >
                                {__('URL / Link Target', 'iarf-network')}
                            </label>
                            <input
                                id={`${fieldId}-link`}
                                {...register('custom_link', { required: pageType === 'link' })}
                                className="w-full p-2.5 border border-gray-300 rounded-lg focus:ring-1 focus:ring-primary focus:border-primary"
                                placeholder="https://"
                            />
                        </div>
                    )}

                    {pageType === 'standard' && (
                        <div className="mb-4">
                            <label
                                htmlFor={isCodeMode ? `${fieldId}-content` : undefined}
                                className="block text-xs font-bold text-gray-600 uppercase mb-1"
                            >
                                {__('Content', 'iarf-network')}
                            </label>
                            {isCodeMode ? (
                                <textarea
                                    id={`${fieldId}-content`}
                                    {...register('content', { required: pageType === 'standard' })}
                                    className="w-full p-4 border border-gray-300 rounded-lg font-mono text-sm h-64 focus:ring-1 focus:ring-red-400 focus:border-red-400"
                                    placeholder="<div>...</div><style>...</style><script>...</script>"
                                    spellCheck={false}
                                />
                            ) : (
                                <div className="bg-white border border-gray-200 rounded-lg overflow-hidden shadow-sm">
                                    <Controller
                                        name="content"
                                        control={control}
                                        rules={{ required: pageType === 'standard' }}
                                        render={({ field }) => (
                                            <RichTextEditor
                                                value={field.value}
                                                onChange={field.onChange}
                                                ariaLabel={__('Content', 'iarf-network')}
                                                minHeightClass="min-h-[250px]"
                                            />
                                        )}
                                    />
                                </div>
                            )}
                            {isCodeMode && (
                                <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                                    {__(
                                        'Code runs in an isolated frame with no access to Network cookies, user data, or the parent page. HTML, CSS, JavaScript, HTTPS resources, and new-tab links are supported; forms and top-level navigation remain blocked.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                        </div>
                    )}

                    {pageType === 'standard' && (
                        <div className="mb-4">
                            <label
                                htmlFor={`${fieldId}-slug`}
                                className="block text-xs font-bold text-gray-600 uppercase mb-1"
                            >
                                {__('Page address', 'iarf-network')}
                            </label>
                            <input
                                id={`${fieldId}-slug`}
                                {...register('navigation_slug')}
                                inputMode="url"
                                pattern="[a-z0-9]+(?:-[a-z0-9]+)*"
                                maxLength={80}
                                className="w-full p-2.5 border border-gray-300 rounded-lg font-mono text-sm focus:ring-1 focus:ring-primary focus:border-primary"
                                placeholder={__('e.g. work-plan', 'iarf-network')}
                                aria-describedby="group-page-address-help"
                            />
                            <p id="group-page-address-help" className="mt-1 text-xs text-gray-500">
                                {__(
                                    'Lowercase letters, numbers, and hyphens. Changing a published address keeps the old address as an automatic redirect.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                    )}

                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-4">
                        <button
                            type="button"
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-primary"
                            disabled={previewMutation.isPending}
                            onClick={handleSubmit((data) => previewMutation.mutate(data))}
                        >
                            {__('Preview safely', 'iarf-network')}
                        </button>
                        <div className="flex flex-wrap gap-3">
                            <button
                                type="button"
                                onClick={() => void closePageEditor()}
                                className="text-sm font-bold text-gray-600 hover:text-gray-800 bg-white border border-gray-300 px-6 py-2.5 rounded-lg transition-colors"
                            >
                                {__('Cancel', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                disabled={
                                    createMutation.isPending ||
                                    updateMutation.isPending ||
                                    picturesPending ||
                                    Boolean(pageConflict)
                                }
                                onClick={handleSubmit(saveAsDraft)}
                                className="text-sm font-bold border border-primary bg-white text-primary px-6 py-2.5 rounded-lg"
                            >
                                {editingPage?.status === 'publish'
                                    ? __('Unpublish', 'iarf-network')
                                    : __('Save draft', 'iarf-network')}
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    createMutation.isPending ||
                                    updateMutation.isPending ||
                                    picturesPending ||
                                    Boolean(pageConflict)
                                }
                                className="text-sm font-bold bg-primary text-white px-8 py-2.5 rounded-lg shadow-md hover:opacity-90 transition-opacity"
                            >
                                {editingPage
                                    ? __('Save and publish', 'iarf-network')
                                    : __('Create and publish', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                    {preview && (
                        <section
                            className="rounded-xl border border-blue-200 bg-white p-4"
                            aria-labelledby="group-page-preview-title"
                        >
                            <div className="mb-3 flex items-center justify-between">
                                <Heading
                                    as="h5"
                                    size="body"
                                    weight="bold"
                                    id="group-page-preview-title"
                                    className="text-gray-900"
                                >
                                    {__('Safe preview', 'iarf-network')}
                                </Heading>
                                <button
                                    type="button"
                                    className="text-sm font-bold text-gray-600"
                                    onClick={() => setPreview(null)}
                                >
                                    {__('Close preview', 'iarf-network')}
                                </button>
                            </div>
                            {preview.render_mode === 'sandboxed_html' ? (
                                <GroupPageSandbox
                                    title={__('Custom page preview', 'iarf-network')}
                                    document={preview.sandbox_document || ''}
                                    loading="eager"
                                />
                            ) : (
                                <SafeHtml
                                    as="div"
                                    className="prose max-w-none"
                                    html={preview.rendered || ''}
                                />
                            )}
                        </section>
                    )}
                    {editingPage &&
                        Array.isArray(revisionsQuery.data?.revisions) &&
                        revisionsQuery.data.revisions.length > 0 && (
                            <details className="mt-4 rounded-lg border border-gray-200 bg-white p-4">
                                <summary className="cursor-pointer font-bold text-gray-800">
                                    {__('Version history', 'iarf-network')}
                                </summary>
                                <ul className="mt-3 space-y-2">
                                    {revisionsQuery.data.revisions.slice(0, 10).map((revision) => (
                                        <li
                                            key={revision.id}
                                            className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-2 text-sm"
                                        >
                                            <span>
                                                {revision.created_at} ·{' '}
                                                {revision.author_name ||
                                                    __('Unknown editor', 'iarf-network')}
                                            </span>
                                            <button
                                                type="button"
                                                className="font-bold text-primary"
                                                disabled={restoreRevisionMutation.isPending}
                                                onClick={async () => {
                                                    if (
                                                        await confirmDialog({
                                                            title: __(
                                                                'Restore earlier page version?',
                                                                'iarf-network',
                                                            ),
                                                            message: __(
                                                                'The current version will remain in history and can be restored again.',
                                                                'iarf-network',
                                                            ),
                                                            confirmLabel: __(
                                                                'Restore version',
                                                                'iarf-network',
                                                            ),
                                                        })
                                                    ) {
                                                        restoreRevisionMutation.mutate(revision.id);
                                                    }
                                                }}
                                            >
                                                {__('Restore this version', 'iarf-network')}
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        )}
                </form>
            )}

            {(unpublishedPages.length > 0 || deletedPages.length > 0) && (
                <section
                    className="grid gap-4 md:grid-cols-2"
                    aria-label={__('Unpublished and deleted pages', 'iarf-network')}
                >
                    <div className="rounded-xl border border-gray-200 bg-white p-4">
                        <Heading as="h4" size="body" weight="bold" className="mb-3 text-gray-900">
                            {__('Drafts', 'iarf-network')}
                        </Heading>
                        {unpublishedPages.length === 0 ? (
                            <p className="text-sm text-gray-500">
                                {__('No drafts.', 'iarf-network')}
                            </p>
                        ) : (
                            <ul className="space-y-2">
                                {unpublishedPages.map((page) => (
                                    <li
                                        key={page.id}
                                        className="flex items-center justify-between gap-3 text-sm"
                                    >
                                        <span>{page.title}</span>
                                        <button
                                            type="button"
                                            className="font-bold text-primary"
                                            onClick={() => openPageEditor(page)}
                                        >
                                            {__('Edit', 'iarf-network')}
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div className="rounded-xl border border-gray-200 bg-white p-4">
                        <Heading as="h4" size="body" weight="bold" className="mb-3 text-gray-900">
                            {__('Trash', 'iarf-network')}
                        </Heading>
                        {deletedPages.length === 0 ? (
                            <p className="text-sm text-gray-500">
                                {__('Trash is empty.', 'iarf-network')}
                            </p>
                        ) : (
                            <ul className="space-y-2">
                                {deletedPages.map((page) => (
                                    <li
                                        key={page.id}
                                        className="flex items-center justify-between gap-3 text-sm"
                                    >
                                        <span>{page.title}</span>
                                        <button
                                            type="button"
                                            className="font-bold text-primary"
                                            disabled={restoreMutation.isPending}
                                            onClick={() => restoreMutation.mutate(page)}
                                        >
                                            {__('Restore', 'iarf-network')}
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </section>
            )}

            <div
                role="tree"
                aria-label={__('Group navigation order', 'iarf-network')}
                aria-busy={navigationSaving}
                className="bg-gray-50 p-4 rounded-xl border border-gray-100 min-h-[200px]"
            >
                {tree.length > 0 ? (
                    renderTree(tree)
                ) : (
                    <p className="text-gray-500 text-sm italic text-center py-8">
                        {__('No navigation items found.', 'iarf-network')}
                    </p>
                )}
            </div>
        </div>
    );
}
