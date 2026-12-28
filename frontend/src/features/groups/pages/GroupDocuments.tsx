import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import React, { useState, useMemo } from 'react';
import { useOutletContext, useLocation, useNavigate } from 'react-router';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    getGroupDocs,
    createGroupFolder,
    createGroupGoogleFile,
    uploadGroupDoc,
    deleteGroupDoc,
    renameGroupDoc,
    moveGroupDoc,
    shareGroupDoc,
    unshareGroupDoc,
    retryGroupDocsSharing,
    setGroupDocsAccess,
    setGroupDocsChangePolicy,
    type DocItem,
    type DocLocation,
    type DocsChangePolicy,
    type DocsOpenTo,
    type DocSharingProblem,
    type GroupDocsResponse,
    type GoogleFileType,
} from '@/api';
import FileBrowser, {
    type FileBrowserSort,
    type FileBrowserViewMode,
} from '../components/FileBrowser';
import FolderChoicePanel, { type FolderChoice } from '../components/FolderChoicePanel';
import {
    canAskGoogleAgain,
    membersSwitchNeedsConfirmation,
    removingLinkStopsMembers,
    sharingProblemKind,
} from '../utils/documentAccess';
import FolderTree from '../components/FolderTree';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatFileSize } from '@/shared/i18n/locale';
import type { Group } from '@/types';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorCode, getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { DocumentCreateMenu, DocumentSortMenu } from '@/features/groups/components/DocumentMenus';

interface GroupDocumentsOutletContext {
    group: Group;
}

interface CreateFileVariables {
    name: string;
    type: GoogleFileType;
}

interface RenameVariables {
    fileId: string;
    name: string;
}

interface MoveVariables {
    fileId: string;
    newParentId: string | null;
}

interface PolicyVariables {
    folderId: string;
    choice: FolderChoice;
}

/** The folder whose choice of changers is open in the panel. */
interface ChoiceTarget {
    id: string;
    name: string;
    policy: DocsChangePolicy | null | undefined;
    effective: DocsChangePolicy;
    canFollow: boolean;
}

function problemText(problem: DocSharingProblem): string {
    switch (sharingProblemKind(problem)) {
        case 'drive':
            return __(
                'Google Drive did not answer, so the folders could not be updated.',
                'iarf-network',
            );
        case 'refused':
            return sprintf(
                /* translators: %s: member's name. */
                __(
                    '%s: Google refused this address. The member needs a Google account.',
                    'iarf-network',
                ),
                problem.name,
            );
        case 'removal':
            return sprintf(
                /* translators: %s: member's name. */
                __(
                    "%s: Google would not remove this member's access. Try again, or remove it in Google Drive.",
                    'iarf-network',
                ),
                problem.name,
            );
        case 'no_address':
            return sprintf(
                /* translators: %s: member's name. */
                __('%s has no usable e-mail address on their profile.', 'iarf-network'),
                problem.name,
            );
        case 'other':
            return sprintf(
                /* translators: %s: member's name. */
                __('%s: Google could not give access yet.', 'iarf-network'),
                problem.name,
            );
    }
}

/** A file that was not stored, with the sentence that says why. */
interface UploadFailure {
    id: number;
    name: string;
    reason: string;
}

/** The sentence for a file that was not stored. The reason comes from the server's code, never its words. */
function uploadReason(code: string | undefined, limit: number | undefined): string {
    switch (code) {
        case 'upload_too_large':
            return limit
                ? sprintf(
                      __('It is larger than the %s limit for one file.', 'iarf-network'),
                      formatFileSize(limit),
                  )
                : __('It is larger than the server accepts.', 'iarf-network');
        case 'upload_incomplete':
            return __(
                'The upload stopped before the whole file arrived. Try again.',
                'iarf-network',
            );
        case 'upload_missing':
            return __('No file arrived. Choose it again.', 'iarf-network');
        case 'gdrive_api':
        case 'gdrive_upload':
            return __('Google Drive did not keep the file. Try again.', 'iarf-network');
        case 'gdrive_config':
        case 'gdrive_unavailable':
            return __('Documents are not available right now.', 'iarf-network');
        case 'rest_forbidden':
            return __('You may not add files to this folder.', 'iarf-network');
        default:
            return __('It could not be uploaded.', 'iarf-network');
    }
}

export default function GroupDocuments() {
    const { group } = useOutletContext<GroupDocumentsOutletContext>();
    const location = useLocation();
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    // Constants
    const ROOT = window.IARF_Settings?.app_root || '/network';

    // UI State
    const [isDragOver, setIsDragOver] = useState(false);
    const [isFullscreen, setIsFullscreen] = useState(false);
    const [viewMode, setViewMode] = useState<FileBrowserViewMode>('list');
    const [sortBy, setSortBy] = useState<FileBrowserSort>('name');
    const [choiceTarget, setChoiceTarget] = useState<ChoiceTarget | null>(null);

    // Folder State (bypass React Router splat param caching)
    const currentFolderId = useMemo(() => {
        const parts = location.pathname.split('/documents/');
        if (parts.length > 1 && parts[1].trim() !== '') {
            return parts[1].replace(/\/+$/, '');
        }
        return null;
    }, [location.pathname]);
    const [breadcrumbHint, setBreadcrumbHint] = useState<DocLocation[]>(() => [
        { id: null, name: __('Home', 'iarf-network') },
    ]);

    // 1. Fetch current folder contents
    const {
        data: docsData,
        isLoading,
        isError,
        isFetching: isDocsFetching,
        error: docsError,
        refetch: refetchDocs,
    } = useQuery({
        queryKey: ['group-docs', group.id, currentFolderId],
        queryFn: () => getGroupDocs(group.id, currentFolderId),
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    // 2. Fetch root structure for Sidebar Tree (Independent of navigation)
    const { data: rootsData } = useQuery({
        queryKey: ['group-docs-roots', group.id],
        queryFn: () => getGroupDocs(group.id, null),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    // Robustly handle docsData whether it's the expected object or a legacy/corrupt array
    const files = Array.isArray(docsData) ? docsData : docsData?.files || [];
    const docsResponse: GroupDocsResponse | undefined =
        docsData && !Array.isArray(docsData) ? (docsData as GroupDocsResponse) : undefined;
    const currentFolderMeta = docsResponse?.current || { id: currentFolderId, name: '...' };
    // The server says whether this person may decide who opens the files and who changes them.
    const canAdminister = Boolean(docsResponse?.can_administer);
    // The Drive hint is for those who can change the group's settings, not for every member.
    const canSeeDriveHint = Boolean(
        group.user_status?.is_admin || window.IARF_Settings?.is_site_admin,
    );
    const openTo = docsResponse?.open_to;

    const breadcrumbs = (() => {
        const home: DocLocation = { id: null, name: __('Home', 'iarf-network') };
        if (!currentFolderId) return [home];

        if (docsResponse?.ancestry?.length) {
            const path = [
                home,
                ...docsResponse.ancestry.map((ancestor) => ({
                    id: ancestor.id,
                    name: ancestor.name,
                })),
            ];
            if (
                currentFolderMeta.name &&
                currentFolderMeta.name !== '...' &&
                path[path.length - 1]?.id !== currentFolderId
            ) {
                path.push({ id: currentFolderId, name: currentFolderMeta.name });
            }
            return path;
        }

        const hintedIndex = breadcrumbHint.findIndex((crumb) => crumb.id === currentFolderId);
        if (hintedIndex >= 0) {
            const path = breadcrumbHint.slice(0, hintedIndex + 1);
            if (currentFolderMeta.name && currentFolderMeta.name !== '...') {
                path[path.length - 1] = { id: currentFolderId, name: currentFolderMeta.name };
            }
            return path;
        }

        return currentFolderMeta.name && currentFolderMeta.name !== '...'
            ? [home, { id: currentFolderId, name: currentFolderMeta.name }]
            : [home];
    })();
    const activePath = useMemo(
        () =>
            breadcrumbs
                .map((breadcrumb) => breadcrumb.id)
                .filter((id): id is string => id !== null),
        [breadcrumbs],
    );

    // Calculate Tree Roots from API
    const treeRoots: DocItem[] = (() => {
        if (!rootsData) return [];
        if (Array.isArray(rootsData)) {
            return rootsData.filter((file) => file.type === 'folder');
        }
        // If 'current.id' is present in root fetch, it means we have a Single Root configured
        if (rootsData.current && rootsData.current.id) {
            return [{ id: rootsData.current.id, name: rootsData.current.name, type: 'folder' }];
        }
        // Otherwise 'current.id' is null (Virtual Home), so files are the roots
        else if (rootsData.files) {
            return rootsData.files.filter((f) => f.type === 'folder');
        }
        return [];
    })();

    const refresh = () => {
        queryClient.invalidateQueries({ queryKey: ['group-docs', group.id] });
        queryClient.invalidateQueries({ queryKey: ['group-docs-roots', group.id] });
    };

    const createFolderMutation = useMutation({
        mutationFn: (name: string) => createGroupFolder(group.id, name, currentFolderId),
        onSuccess: refresh,
    });

    const createFileMutation = useMutation({
        mutationFn: ({ name, type }: CreateFileVariables) =>
            createGroupGoogleFile(group.id, name, type, currentFolderId),
        onSuccess: (response) => {
            refresh();
            if (response.webViewLink) {
                window.open(response.webViewLink, '_blank', 'noopener,noreferrer');
            }
        },
        onError: () => toast.error(__('Failed to create file', 'iarf-network')),
    });

    // Only those who may write to the documents see the controls to add to them, as the server requires.
    const mayUpload = Boolean(
        group.user_status?.is_member ||
        group.user_status?.is_mod ||
        group.user_status?.is_admin ||
        window.IARF_Settings?.is_site_admin,
    );
    const uploadLimit = window.IARF_Settings?.upload_max_bytes || undefined;
    const [uploadProgress, setUploadProgress] = useState<{ current: number; total: number } | null>(
        null,
    );
    const [uploadFailures, setUploadFailures] = useState<UploadFailure[]>([]);
    const uploading = uploadProgress !== null;

    // The server stores one file per request. Files go one after another, so the progress is true and each
    // file that is not stored can be named with its reason.
    const uploadFiles = async (picked: File[]) => {
        if (picked.length === 0) return;
        const failures: UploadFailure[] = [];
        let sequence = 0;
        const refuse = (name: string, reason: string) => {
            sequence += 1;
            failures.push({ id: sequence, name, reason });
        };
        const sendable = picked.filter((file) => {
            if (uploadLimit !== undefined && file.size > uploadLimit) {
                refuse(file.name, uploadReason('upload_too_large', uploadLimit));
                return false;
            }
            return true;
        });
        let stored = 0;
        for (const [index, file] of sendable.entries()) {
            setUploadProgress({ current: index + 1, total: sendable.length });
            try {
                const answer = await uploadGroupDoc(group.id, file, currentFolderId);
                stored += answer.uploaded.length;
                for (const refused of answer.failed) {
                    refuse(refused.name, uploadReason(refused.code, uploadLimit));
                }
            } catch (error: unknown) {
                refuse(file.name, uploadReason(getApiErrorCode(error), uploadLimit));
            }
        }
        setUploadProgress(null);
        setUploadFailures(failures);
        if (stored > 0) {
            refresh();
            toast.success(
                sprintf(
                    _n('%d file uploaded.', '%d files uploaded.', stored, 'iarf-network'),
                    stored,
                ),
            );
        }
    };

    const deleteMutation = useMutation({
        mutationFn: (fileId: string) => deleteGroupDoc(group.id, fileId),
        onSuccess: refresh,
        onError: () => toast.error(__('Failed to delete item', 'iarf-network')),
    });

    const renameMutation = useMutation({
        mutationFn: ({ fileId, name }: RenameVariables) => renameGroupDoc(group.id, fileId, name),
        onSuccess: refresh,
        onError: () => toast.error(__('Failed to rename item', 'iarf-network')),
    });

    const retrySharingMutation = useMutation({
        mutationFn: (userId: number) => retryGroupDocsSharing(group.id, userId),
        onSuccess: () => {
            toast.success(__('Google will be asked again.', 'iarf-network'));
            refresh();
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Failed to ask Google again', 'iarf-network')),
            ),
    });

    const moveMutation = useMutation({
        mutationFn: ({ fileId, newParentId }: MoveVariables) =>
            moveGroupDoc(group.id, fileId, newParentId),
        onSuccess: refresh,
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Failed to move item', 'iarf-network'))),
    });

    const accessMutation = useMutation({
        mutationFn: (value: DocsOpenTo | '') => setGroupDocsAccess(group.id, value),
        onSuccess: () => {
            refresh();
            toast.success(__('Saved', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to save the setting', 'iarf-network')),
    });

    const policyMutation = useMutation({
        mutationFn: ({ folderId, choice }: PolicyVariables) =>
            setGroupDocsChangePolicy(group.id, folderId, choice),
        onSuccess: () => {
            setChoiceTarget(null);
            refresh();
            toast.success(__('Saved', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to save who may change the items', 'iarf-network')),
    });

    const unshareMutation = useMutation({
        mutationFn: (fileId: string) => unshareGroupDoc(group.id, fileId),
        onSuccess: () => {
            refresh();
            toast.success(__('Public link removed', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to remove the public link', 'iarf-network')),
    });

    const shareMutation = useMutation({
        mutationFn: (fileId: string) => shareGroupDoc(group.id, fileId),
        onSuccess: (response) => {
            const link = response.webViewLink;

            if (!link) {
                toast.error(__('Failed to generate sharing link', 'iarf-network'));
                return;
            }

            if (navigator.clipboard?.writeText) {
                navigator.clipboard
                    .writeText(link)
                    .then(() => {
                        toast.success(__('Read-only link copied to clipboard!', 'iarf-network'));
                    })
                    .catch(() => {
                        void promptDialog({
                            title: __('Copy public link', 'iarf-network'),
                            message: __('Copy the link below.', 'iarf-network'),
                            inputLabel: __('Public link', 'iarf-network'),
                            initialValue: link,
                        });
                    });
            } else {
                void promptDialog({
                    title: __('Copy public link', 'iarf-network'),
                    message: __('Copy the link below.', 'iarf-network'),
                    inputLabel: __('Public link', 'iarf-network'),
                    initialValue: link,
                });
            }
        },
        onError: () => toast.error(__('Failed to generate sharing link', 'iarf-network')),
    });

    // Anything can be dropped on a folder, selected text included. Only an item of this list that its person may change moves.
    const handleMove = (fileId: string, newParentId: string | null) => {
        if (!files.some((file) => file.id === fileId && file.can_change)) return;
        moveMutation.mutate({ fileId, newParentId });
    };

    // A public link opens the file to people outside the group, so it is asked for each time. A link to members is
    // only the file's own address, which adds no permission.
    const handleShare = async (file: DocItem) => {
        if (
            openTo === 'anyone' &&
            !(await confirmDialog({
                title: __('Create a public link?', 'iarf-network'),
                message: __(
                    'Anyone with the link can open this file, including people outside the group. You can remove the link later.',
                    'iarf-network',
                ),
                confirmLabel: __('Create link', 'iarf-network'),
            }))
        )
            return;
        shareMutation.mutate(file.id);
    };

    const changeAccess = async (value: DocsOpenTo | '') => {
        const after = value === '' ? docsResponse?.site_open_to : value;
        if (
            membersSwitchNeedsConfirmation(openTo, after) &&
            !(await confirmDialog({
                title: __('Switch to members only?', 'iarf-network'),
                message: __(
                    'Google will receive the e-mail address of each member so that they can open these folders. Members need a Google account.',
                    'iarf-network',
                ),
                confirmLabel: __('Switch', 'iarf-network'),
            }))
        ) {
            return;
        }
        accessMutation.mutate(value);
    };

    const handleUnshare = async (file: DocItem) => {
        if (
            await confirmDialog({
                title: __('Remove public link?', 'iarf-network'),
                message: removingLinkStopsMembers(openTo)
                    ? __(
                          'The link stops working for everyone, members of the group included. You can create a new link later.',
                          'iarf-network',
                      )
                    : __(
                          'The link stops working for people outside the group. Members keep their access.',
                          'iarf-network',
                      ),
                confirmLabel: __('Remove link', 'iarf-network'),
                tone: 'danger',
            })
        )
            unshareMutation.mutate(file.id);
    };

    const handleChoose = (folder: DocItem) => {
        setChoiceTarget({
            id: folder.id,
            name: folder.name,
            policy: folder.change_policy,
            effective: folder.change_effective ?? 'admins',
            canFollow: !treeRoots.some((root) => root.id === folder.id),
        });
    };

    const handleNavigate = (folder: DocLocation, pathFromTree: DocLocation[] | null = null) => {
        setChoiceTarget(null);
        // 1. Update URL
        if (folder.id === null) {
            navigate(`${ROOT}/groups/${group.slug}/documents`);
        } else {
            navigate(`${ROOT}/groups/${group.slug}/documents/${folder.id}`);
        }

        // 2. Breadcrumbs
        if (pathFromTree) {
            setBreadcrumbHint(pathFromTree);
        } else {
            setBreadcrumbHint((prev) => {
                const index = prev.findIndex((b) => b.id === folder.id);
                if (index >= 0) {
                    return prev.slice(0, index + 1);
                }
                return [...prev, folder];
            });
        }
    };

    const handleDrop = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        setIsDragOver(false);
        if (mayUpload) void uploadFiles(Array.from(e.dataTransfer.files || []));
    };

    const handleDelete = async (file: DocItem) => {
        if (
            await confirmDialog({
                title: __('Delete file?', 'iarf-network'),
                message: sprintf(
                    /* translators: %s: file name. */
                    __('Delete "%s"?', 'iarf-network'),
                    file.name,
                ),
                confirmLabel: __('Delete', 'iarf-network'),
                tone: 'danger',
            })
        )
            deleteMutation.mutate(file.id);
    };

    const handleRename = async (file: DocItem) => {
        const newName = await promptDialog({
            title: __('Rename item', 'iarf-network'),
            message: __('Enter a new name.', 'iarf-network'),
            inputLabel: __('Name', 'iarf-network'),
            initialValue: file.name,
            required: true,
        });
        if (newName && newName !== file.name)
            renameMutation.mutate({ fileId: file.id, name: newName });
    };

    // A reload that fails keeps the listing on screen, unless the server refuses it to this member.
    if (isError && (!docsData || [403, 404].includes(Number(getApiErrorStatus(docsError)))))
        return (
            <LoadFailed
                query={{ error: docsError, isFetching: isDocsFetching, refetch: refetchDocs }}
                message={
                    canSeeDriveHint
                        ? __(
                              'The documents could not be loaded. Check Group Settings or GDrive Connection.',
                              'iarf-network',
                          )
                        : __('The documents could not be loaded.', 'iarf-network')
                }
            />
        );

    const content = (
        <div
            className={`flex flex-col md:flex-row gap-6 animate-fade-in ${isFullscreen ? 'fixed inset-0 z-[10030] bg-gray-100 p-2 md:p-4 h-full' : 'h-[600px]'}`}
        >
            {/* Desktop Tree Sidebar */}
            {treeRoots.length > 0 && (
                <div className="hidden md:flex w-64 flex-col bg-white border border-gray-200 rounded-xl overflow-y-auto custom-scrollbar py-4 shrink-0 animate-fade-in-left">
                    <FolderTree
                        groupId={group.id}
                        currentFolderId={currentFolderId}
                        roots={treeRoots}
                        onSelect={handleNavigate}
                        activePath={activePath}
                        onMove={handleMove}
                    />
                </div>
            )}

            {/* Main Content */}
            <div
                className={`flex-1 bg-white border border-gray-200 rounded-xl flex flex-col relative transition-all ${isDragOver ? 'ring-2 ring-primary bg-blue-50/50' : ''}`}
                onDragOver={(e) => {
                    // Only files from outside the page are uploads; a dragged item is moved by its folder.
                    if (!mayUpload || !e.dataTransfer.types.includes('Files')) return;
                    e.preventDefault();
                    setIsDragOver(true);
                }}
                onDragLeave={() => setIsDragOver(false)}
                onDrop={handleDrop}
            >
                {/* Drag Overlay */}
                {isDragOver && (
                    <div className="absolute inset-0 z-50 flex items-center justify-center bg-blue-100/80 backdrop-blur-sm border-2 border-dashed border-primary m-2 rounded-lg pointer-events-none">
                        <div className="text-center text-primary font-bold">
                            <Icon name="cloud-upload-alt" className="text-4xl mb-2" />
                            <p>{__('Drop files to upload', 'iarf-network')}</p>
                        </div>
                    </div>
                )}

                {(uploadProgress || uploadFailures.length > 0) && (
                    <div className="px-4 pt-3 text-sm">
                        {uploadProgress && (
                            <p role="status" className="text-gray-700">
                                {sprintf(
                                    __('Uploading %1$d of %2$d.', 'iarf-network'),
                                    uploadProgress.current,
                                    uploadProgress.total,
                                )}
                            </p>
                        )}
                        {uploadFailures.length > 0 && (
                            <div
                                role="alert"
                                className="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800"
                            >
                                <ul className="list-disc pl-5">
                                    {uploadFailures.map((item) => (
                                        <li key={item.id}>
                                            {sprintf(
                                                __('%1$s was not uploaded. %2$s', 'iarf-network'),
                                                item.name,
                                                item.reason,
                                            )}
                                        </li>
                                    ))}
                                </ul>
                                <button
                                    type="button"
                                    onClick={() => setUploadFailures([])}
                                    className="mt-2 text-sm font-bold underline"
                                >
                                    {__('Close', 'iarf-network')}
                                </button>
                            </div>
                        )}
                    </div>
                )}

                {/* Toolbar */}
                <div className="p-4 border-b border-gray-200 bg-gray-50 flex justify-between items-center flex-wrap gap-2 rounded-t-xl">
                    <div className="flex items-center gap-2 text-sm text-gray-600 overflow-x-auto whitespace-nowrap">
                        {breadcrumbs.map((crumb, i) => (
                            <React.Fragment key={crumb.id || 'root'}>
                                {i > 0 && (
                                    <Icon name="chevron-right" className="text-xs text-gray-400" />
                                )}
                                <button
                                    onClick={() => handleNavigate(crumb)}
                                    className={`hover:text-primary hover:underline ${i === breadcrumbs.length - 1 ? 'font-bold text-gray-800' : ''}`}
                                >
                                    {crumb.name}
                                </button>
                            </React.Fragment>
                        ))}
                    </div>
                    <div className="flex gap-2 shrink-0 items-center">
                        {canAdminister && currentFolderId && docsResponse?.current && (
                            <button
                                onClick={() =>
                                    handleChoose({
                                        id: currentFolderId,
                                        name: currentFolderMeta.name,
                                        type: 'folder',
                                        change_policy: docsResponse.current?.change_policy,
                                        change_effective: docsResponse.current?.change_effective,
                                    })
                                }
                                className="text-xs bg-white border border-gray-300 px-3 h-8 rounded hover:bg-gray-50 flex items-center gap-2 transition-colors"
                            >
                                <Icon name="user-lock" />{' '}
                                <span className="sr-only sm:not-sr-only">
                                    {__('Who can change', 'iarf-network')}
                                </span>
                            </button>
                        )}
                        <div className="flex bg-gray-200 rounded p-0.5 h-8 items-center">
                            <button
                                onClick={() => setViewMode('grid')}
                                className={`w-7 h-7 flex items-center justify-center rounded text-xs transition-colors ${viewMode === 'grid' ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500 hover:text-gray-700'}`}
                                title={__('Grid View', 'iarf-network')}
                            >
                                <Icon name="th-large" />
                            </button>
                            <button
                                onClick={() => setViewMode('list')}
                                className={`w-7 h-7 flex items-center justify-center rounded text-xs transition-colors ${viewMode === 'list' ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500 hover:text-gray-700'}`}
                                title={__('List View', 'iarf-network')}
                            >
                                <Icon name="list" />
                            </button>
                        </div>

                        <DocumentSortMenu sortBy={sortBy} onSort={setSortBy} />

                        <div className="w-px h-6 bg-gray-300 mx-1"></div>

                        {mayUpload && (currentFolderId || treeRoots.length <= 1) && (
                            <>
                                <DocumentCreateMenu
                                    onCreateFolder={(name) => createFolderMutation.mutate(name)}
                                    onCreateFile={(file) => createFileMutation.mutate(file)}
                                />

                                <label
                                    className={`text-xs bg-primary text-white px-3 h-8 rounded flex items-center gap-2 shadow-sm transition-opacity ${uploading ? 'opacity-60 cursor-wait' : 'hover:opacity-90 cursor-pointer'}`}
                                >
                                    <Icon
                                        name={uploading ? 'spinner' : 'upload'}
                                        className={uploading ? 'animate-spin' : undefined}
                                    />{' '}
                                    <span className="sr-only sm:not-sr-only">
                                        {__('Upload', 'iarf-network')}
                                    </span>
                                    <input
                                        type="file"
                                        className="hidden"
                                        multiple
                                        disabled={uploading}
                                        onChange={(e) => {
                                            const picked = Array.from(e.target.files || []);
                                            // Cleared so that choosing the same file again is still a choice.
                                            e.target.value = '';
                                            void uploadFiles(picked);
                                        }}
                                    />
                                </label>
                            </>
                        )}

                        <button
                            onClick={() => setIsFullscreen(!isFullscreen)}
                            className="text-xs bg-white border border-gray-300 w-8 h-8 rounded hover:bg-gray-50 text-gray-500 flex items-center justify-center transition-colors"
                            title={
                                isFullscreen
                                    ? __('Exit Fullscreen', 'iarf-network')
                                    : __('Fullscreen', 'iarf-network')
                            }
                        >
                            <Icon name={isFullscreen ? 'compress' : 'expand'} />
                        </button>
                    </div>
                </div>

                {/* Who may open these files, and what Google refused */}
                {openTo && (
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-gray-100 px-4 py-2 text-xs text-gray-500">
                        <span>
                            {openTo === 'anyone'
                                ? __(
                                      'Anyone who has the link can open these files.',
                                      'iarf-network',
                                  )
                                : __(
                                      'Only members of this group can open these files, with a Google account.',
                                      'iarf-network',
                                  )}
                        </span>
                        {canAdminister && (
                            <>
                                <label className="flex items-center gap-2">
                                    <span className="font-bold text-gray-600">
                                        {__('Who can open these files', 'iarf-network')}
                                    </span>
                                    <select
                                        value={docsResponse?.open_to_group ?? ''}
                                        disabled={accessMutation.isPending}
                                        onChange={(e) =>
                                            changeAccess(e.target.value as DocsOpenTo | '')
                                        }
                                        className="h-8 rounded border border-gray-300 bg-white px-2 text-xs text-gray-700"
                                    >
                                        <option value="">
                                            {__('Follow the site setting', 'iarf-network')}
                                        </option>
                                        <option value="anyone">
                                            {__('Anyone with the link', 'iarf-network')}
                                        </option>
                                        <option value="members">
                                            {__(
                                                "The group's members, by e-mail address",
                                                'iarf-network',
                                            )}
                                        </option>
                                    </select>
                                </label>
                                <span>
                                    {__(
                                        'Changing this does not change files that are already shared. Access given to members by name stays for as long as they remain members.',
                                        'iarf-network',
                                    )}
                                </span>
                            </>
                        )}
                    </div>
                )}

                {canAdminister && docsResponse?.sharing_problems?.length ? (
                    <div
                        role="alert"
                        className="mx-4 mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900"
                    >
                        <p className="font-bold">
                            {__(
                                'Some members cannot be given access to these folders yet.',
                                'iarf-network',
                            )}
                        </p>
                        <ul className="mt-1 list-disc pl-5">
                            {docsResponse.sharing_problems.map((problem) => (
                                <li key={`${problem.user_id}-${problem.reason}`}>
                                    {problemText(problem)}
                                    {canAskGoogleAgain(problem) && (
                                        <button
                                            type="button"
                                            className="ml-2 font-bold underline"
                                            disabled={retrySharingMutation.isPending}
                                            onClick={() =>
                                                retrySharingMutation.mutate(problem.user_id)
                                            }
                                        >
                                            {__('Try again', 'iarf-network')}
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {/* File List */}
                <div className="flex-1 p-4 overflow-y-auto custom-scrollbar rounded-b-xl">
                    {choiceTarget && (
                        <FolderChoicePanel
                            policy={choiceTarget.policy}
                            effective={choiceTarget.effective}
                            canFollow={choiceTarget.canFollow}
                            saving={policyMutation.isPending}
                            onSave={(choice) =>
                                policyMutation.mutate({ folderId: choiceTarget.id, choice })
                            }
                            onClose={() => setChoiceTarget(null)}
                        />
                    )}
                    {isLoading ? (
                        <div className="h-full flex flex-col items-center justify-center text-gray-500">
                            <Icon name="spinner" className="animate-spin text-2xl mb-2" />
                            <p>{__('Loading contents...', 'iarf-network')}</p>
                        </div>
                    ) : (
                        <FileBrowser
                            files={files}
                            viewMode={viewMode}
                            sortBy={sortBy}
                            onFolderClick={handleNavigate}
                            onDelete={handleDelete}
                            onRename={handleRename}
                            onMove={handleMove}
                            onShare={handleShare}
                            onUnshare={handleUnshare}
                            onChoose={canAdminister ? handleChoose : undefined}
                        />
                    )}
                </div>
            </div>
        </div>
    );

    if (isFullscreen) {
        return <ScopedPortal>{content}</ScopedPortal>;
    }

    return content;
}
