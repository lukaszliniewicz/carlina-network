import React, { useMemo, useState } from 'react';
import ContextMenu, { type ContextMenuAction } from '@/shared/components/ContextMenu';
import type { DocItem, DocLocation } from '@/api';
import Icon from '../../../shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { documentMenuEntries } from '../utils/documentAccess';

export type FileBrowserViewMode = 'list' | 'grid';
export type FileBrowserSort = 'name' | 'modified';

interface FileBrowserProps {
    files: DocItem[];
    viewMode?: FileBrowserViewMode;
    sortBy?: FileBrowserSort;
    onFolderClick: (folder: DocLocation) => void;
    onDelete: (file: DocItem) => void;
    onRename: (file: DocItem) => void;
    onMove: (fileId: string, newParentId: string | null) => void;
    onShare: (file: DocItem) => void;
    onUnshare: (file: DocItem) => void;
    /** Only a group administrator is offered to choose who may change a folder's items. */
    onChoose?: (folder: DocItem) => void;
}

interface ContextMenuState {
    visible: boolean;
    x: number;
    y: number;
    file: DocItem | null;
}

export default function FileBrowser({
    files,
    viewMode = 'list',
    sortBy = 'name',
    onFolderClick,
    onDelete,
    onRename,
    onMove,
    onShare,
    onUnshare,
    onChoose,
}: FileBrowserProps) {
    const [contextMenu, setContextMenu] = useState<ContextMenuState>({
        visible: false,
        x: 0,
        y: 0,
        file: null,
    });
    const [dragOverId, setDragOverId] = useState<string | null>(null);

    const sortedFiles = useMemo(() => {
        if (!files) return [];
        return [...files].sort((a, b) => {
            if (a.type === 'folder' && b.type !== 'folder') return -1;
            if (a.type !== 'folder' && b.type === 'folder') return 1;

            if (sortBy === 'modified') {
                const dateA = new Date(a.modifiedTime || 0);
                const dateB = new Date(b.modifiedTime || 0);
                return dateB.getTime() - dateA.getTime();
            }
            return a.name.localeCompare(b.name);
        });
    }, [files, sortBy]);

    const handleDragStart = (e: React.DragEvent<HTMLElement>, file: DocItem) => {
        e.dataTransfer.setData('text/plain', file.id);
        e.dataTransfer.effectAllowed = 'move';
    };

    const handleDragOver = (e: React.DragEvent<HTMLElement>, folderId: string) => {
        e.preventDefault();
        e.stopPropagation();
        if (dragOverId !== folderId) setDragOverId(folderId);
    };

    const handleDragLeave = (e: React.DragEvent<HTMLElement>) => {
        e.preventDefault();
        e.stopPropagation();
        setDragOverId(null);
    };

    const handleDrop = (e: React.DragEvent<HTMLElement>, targetFolderId: string) => {
        e.preventDefault();
        e.stopPropagation();
        setDragOverId(null);
        const draggedFileId = e.dataTransfer.getData('text/plain');
        if (draggedFileId && draggedFileId !== targetFolderId) {
            onMove(draggedFileId, targetFolderId);
        }
    };

    const handleContextMenu = (e: React.MouseEvent<HTMLElement>, file: DocItem) => {
        e.preventDefault();
        // A press of Enter on the button has no pointer position: the menu opens under the button.
        const button = e.currentTarget.getBoundingClientRect();
        const byKeyboard = !e.clientX && !e.clientY;
        setContextMenu({
            visible: true,
            x: byKeyboard ? button.left : e.clientX,
            y: byKeyboard ? button.bottom : e.clientY,
            file,
        });
    };

    const closeContextMenu = () => {
        setContextMenu((prev) => ({ ...prev, visible: false }));
    };

    if (!files || files.length === 0) {
        return (
            <div className="h-full flex flex-col items-center justify-center text-gray-500">
                <Icon name="folder-open" className="text-4xl mb-2" />
                <p>{__('This folder is empty.', 'iarf-network')}</p>
            </div>
        );
    }

    const openInDrive = (file: DocItem) => {
        if (file.webViewLink) window.open(file.webViewLink, '_blank', 'noopener,noreferrer');
    };
    const openItem = (file: DocItem) =>
        file.type === 'folder' ? onFolderClick(file) : openInDrive(file);
    /** The whole row or tile opens on a click; for the keyboard its name is the button. */
    const nameProps = (file: DocItem) => ({
        type: 'button' as const,
        onClick: (event: React.MouseEvent) => {
            event.stopPropagation();
            openItem(file);
        },
    });
    const actionsLabel = (file: DocItem) =>
        sprintf(
            /* translators: %s: the name of the file or folder. */
            __('Actions for %s', 'iarf-network'),
            file.name,
        );

    // Each entry says what this person may do with it; the menu shows only those.
    const renderActions = (file: DocItem): ContextMenuAction[] => {
        const actions: ContextMenuAction[] = [];
        for (const entry of documentMenuEntries(file, Boolean(onChoose))) {
            switch (entry) {
                case 'open_in_drive':
                    actions.push({
                        label: __('Open in Drive', 'iarf-network'),
                        icon: 'external-link-alt',
                        onClick: () => openInDrive(file),
                    });
                    break;
                case 'copy_link':
                    actions.push({
                        label: __('Copy Read-only Link', 'iarf-network'),
                        icon: 'link',
                        onClick: () => onShare(file),
                    });
                    break;
                case 'remove_link':
                    actions.push({
                        label: __('Remove public link', 'iarf-network'),
                        icon: 'times',
                        onClick: () => onUnshare(file),
                    });
                    break;
                case 'who_can_change':
                    actions.push({
                        label: __('Who can change', 'iarf-network'),
                        icon: 'user-lock',
                        onClick: () => onChoose?.(file),
                    });
                    break;
                case 'rename':
                    actions.push(
                        { divider: true },
                        {
                            label: __('Rename', 'iarf-network'),
                            icon: 'pen',
                            onClick: () => onRename(file),
                        },
                    );
                    break;
                case 'delete':
                    actions.push({
                        label: __('Delete', 'iarf-network'),
                        icon: 'trash',
                        danger: true,
                        onClick: () => onDelete(file),
                    });
                    break;
            }
        }
        return actions;
    };

    // Dragging moves an item, so only an item its person may change can be dragged. Folders take drops.
    const dragProps = (file: DocItem) => {
        if (!file.can_change) return {};
        const isFolder = file.type === 'folder';
        return {
            draggable: true,
            onDragStart: (e: React.DragEvent<HTMLElement>) => handleDragStart(e, file),
            onDragOver: isFolder
                ? (e: React.DragEvent<HTMLElement>) => handleDragOver(e, file.id)
                : undefined,
            onDragLeave: isFolder ? handleDragLeave : undefined,
            onDrop: isFolder
                ? (e: React.DragEvent<HTMLElement>) => handleDrop(e, file.id)
                : undefined,
        };
    };

    if (viewMode === 'list') {
        return (
            <div className="w-full">
                <div className="grid grid-cols-12 gap-4 px-3 py-2 text-xs font-bold text-gray-500 border-b border-gray-100 uppercase tracking-wider">
                    <div className="col-span-6 sm:col-span-7">{__('Name', 'iarf-network')}</div>
                    <div className="col-span-4 sm:col-span-3">
                        {__('Last Modified', 'iarf-network')}
                    </div>
                    <div className="col-span-2 text-right">{__('Actions', 'iarf-network')}</div>
                </div>
                {sortedFiles.map((file) => {
                    const isFolder = file.type === 'folder';
                    const date = file.modifiedTime
                        ? new Date(file.modifiedTime).toLocaleDateString(displayLocale())
                        : '-';
                    const isHovered = dragOverId === file.id;

                    return (
                        <div
                            key={file.id}
                            {...dragProps(file)}
                            onContextMenu={(e) => handleContextMenu(e, file)}
                            onClick={() => openItem(file)}
                            className={`grid grid-cols-12 gap-4 px-3 py-3 border-b hover:bg-blue-50/50 cursor-pointer items-center group transition-colors ${isHovered ? 'bg-blue-50 border-primary ring-1 ring-primary' : 'border-gray-50'}`}
                        >
                            <div className="col-span-6 sm:col-span-7 flex items-center gap-3 overflow-hidden pointer-events-none">
                                <div className="w-6 flex-shrink-0 text-center">
                                    <Icon
                                        name={isFolder ? 'folder-open' : 'file'}
                                        className="text-lg"
                                    />
                                </div>
                                <button
                                    {...nameProps(file)}
                                    className="pointer-events-auto min-w-0 truncate border-none bg-transparent p-0 text-left text-sm font-medium text-gray-700 group-hover:text-primary"
                                >
                                    {file.name}
                                </button>
                            </div>
                            <div className="col-span-4 sm:col-span-3 text-xs text-gray-500 pointer-events-none">
                                {date}
                            </div>
                            <div className="col-span-2 flex justify-end gap-2 reveal-on-hover group-hover:opacity-100 transition-opacity">
                                <button
                                    type="button"
                                    aria-label={actionsLabel(file)}
                                    aria-haspopup="menu"
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        handleContextMenu(e, file);
                                    }}
                                    className="text-gray-500 hover:text-primary p-1"
                                >
                                    <Icon name="ellipsis-v" />
                                </button>
                            </div>
                        </div>
                    );
                })}
                <ContextMenu
                    {...contextMenu}
                    onClose={closeContextMenu}
                    actions={contextMenu.file ? renderActions(contextMenu.file) : []}
                />
            </div>
        );
    }

    return (
        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-4">
            {sortedFiles.map((file) => {
                const isFolder = file.type === 'folder';
                const isHovered = dragOverId === file.id;
                return (
                    <div
                        key={file.id}
                        {...dragProps(file)}
                        onContextMenu={(e) => handleContextMenu(e, file)}
                        onClick={() => openItem(file)}
                        className={`relative group rounded-lg p-3 transition-all cursor-pointer flex flex-col items-center text-center 
                            ${isFolder ? 'bg-blue-50/30' : 'bg-white'} 
                            ${isHovered ? 'border-primary ring-2 ring-primary shadow-md' : 'border border-gray-100 hover:shadow-md hover:border-blue-200'}`}
                        title={file.name}
                    >
                        <div className="h-16 w-full flex items-center justify-center mb-2 overflow-hidden relative pointer-events-none">
                            {file.thumbnailLink && !isFolder ? (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={file.thumbnailLink}
                                    className="max-h-full max-w-full object-contain"
                                    alt=""
                                />
                            ) : (
                                <Icon
                                    name={isFolder ? 'folder-open' : 'file'}
                                    className="text-4xl"
                                />
                            )}
                        </div>

                        <button
                            {...nameProps(file)}
                            className="w-full truncate border-none bg-transparent px-1 py-0 text-xs font-medium text-gray-700 group-hover:text-primary"
                        >
                            {file.name}
                        </button>

                        <div className="absolute top-1 right-1 reveal-on-hover group-hover:opacity-100 transition-opacity flex flex-col gap-1 z-10">
                            <button
                                type="button"
                                aria-label={actionsLabel(file)}
                                aria-haspopup="menu"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    handleContextMenu(e, file);
                                }}
                                className="w-6 h-6 flex items-center justify-center bg-white rounded-full shadow-sm text-gray-500 hover:text-primary"
                            >
                                <Icon name="ellipsis-v" className="text-[10px]" />
                            </button>
                        </div>
                    </div>
                );
            })}
            <ContextMenu
                {...contextMenu}
                onClose={closeContextMenu}
                actions={contextMenu.file ? renderActions(contextMenu.file) : []}
            />
        </div>
    );
}
