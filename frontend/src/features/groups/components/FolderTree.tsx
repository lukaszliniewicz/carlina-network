import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getGroupDocs, type DocItem, type DocLocation } from '@/api';
import Icon from '../../../shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

interface FolderItemProps {
    folder: DocItem;
    groupId: number;
    activeFolderId: string | null;
    onSelect: (folder: DocLocation, path: DocLocation[]) => void;
    defaultExpanded?: boolean;
    ancestors?: DocLocation[];
    activePath?: string[];
    onMove?: (fileId: string, newParentId: string | null) => void;
}

const FolderItem = ({
    folder,
    groupId,
    activeFolderId,
    onSelect,
    defaultExpanded = false,
    ancestors = [],
    activePath = [],
    onMove,
}: FolderItemProps) => {
    const [isManuallyExpanded, setIsManuallyExpanded] = useState(defaultExpanded);
    const [isDragOver, setIsDragOver] = useState(false);
    const isExpanded = isManuallyExpanded || activePath.includes(folder.id);

    const { data: children, isLoading } = useQuery({
        queryKey: ['group-docs', groupId, folder.id],
        queryFn: () => getGroupDocs(groupId, folder.id),
        select: (data): DocItem[] => {
            const files = Array.isArray(data) ? data : data?.files || [];
            return files.filter((f) => f.type === 'folder');
        },
        enabled: isExpanded && !!folder.id,
        staleTime: 5 * 60 * 1000,
    });

    const isActive = folder.id === activeFolderId || (!folder.id && !activeFolderId);

    const handleToggle = (e: React.MouseEvent<HTMLButtonElement>) => {
        e.stopPropagation();
        setIsManuallyExpanded(!isExpanded);
    };

    const handleClick = () => {
        onSelect(folder, [...ancestors, folder]);
        if (!isExpanded) setIsManuallyExpanded(true);
    };

    const handleDragOver = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        e.stopPropagation();
        if (!isDragOver) setIsDragOver(true);
    };

    const handleDragLeave = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragOver(false);
    };

    const handleDrop = (e: React.DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragOver(false);
        const draggedFileId = e.dataTransfer.getData('text/plain');
        if (draggedFileId && draggedFileId !== folder.id && folder.id !== null) {
            onMove?.(draggedFileId, folder.id);
        }
    };

    return (
        <div className="select-none">
            <div
                onDragOver={onMove ? handleDragOver : undefined}
                onDragLeave={onMove ? handleDragLeave : undefined}
                onDrop={onMove ? handleDrop : undefined}
                className={`flex items-center gap-2 px-3 py-2 cursor-pointer transition-colors rounded-md text-sm 
                    ${isDragOver ? 'bg-blue-100 ring-1 ring-primary' : ''} 
                    ${isActive && !isDragOver ? 'bg-blue-50 text-blue-700 font-bold' : 'text-gray-600 hover:bg-gray-100'}
                `}
                onClick={handleClick}
            >
                <button
                    aria-label={
                        isExpanded
                            ? __('Collapse folder', 'iarf-network')
                            : __('Expand folder', 'iarf-network')
                    }
                    aria-expanded={isExpanded}
                    onClick={handleToggle}
                    className="w-4 h-4 flex items-center justify-center text-gray-500 hover:text-gray-600 relative before:absolute before:-inset-1 before:content-['']"
                >
                    <Icon
                        name={isExpanded ? 'chevron-down' : 'chevron-right'}
                        className="text-[10px]"
                    />
                </button>
                <Icon
                    name={isExpanded || isActive ? 'folder-open' : 'folder'}
                    className={`${isActive ? 'text-blue-500' : 'text-gray-400'}`}
                />
                <span className="truncate">{folder.name}</span>
            </div>

            {isExpanded && (
                <div className="ml-2.5 pl-2 border-l border-gray-200">
                    {isLoading && (
                        <div className="pl-4 py-1 text-xs text-gray-500">
                            {__('Loading...', 'iarf-network')}
                        </div>
                    )}
                    {children?.map((child) => (
                        <FolderItem
                            key={child.id}
                            folder={child}
                            groupId={groupId}
                            activeFolderId={activeFolderId}
                            onSelect={onSelect}
                            ancestors={[...ancestors, folder]}
                            activePath={activePath}
                            onMove={onMove}
                        />
                    ))}
                    {!isLoading && (!children || children.length === 0) && (
                        <div className="pl-4 py-1 text-xs text-gray-500 italic">
                            {__('No folders', 'iarf-network')}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
};

interface FolderTreeProps {
    groupId: number;
    currentFolderId: string | null;
    onSelect: (folder: DocLocation, path: DocLocation[]) => void;
    roots: DocItem[];
    activePath?: string[];
    onMove?: (fileId: string, newParentId: string | null) => void;
}

export default function FolderTree({
    groupId,
    currentFolderId,
    onSelect,
    roots,
    activePath = [],
    onMove,
}: FolderTreeProps) {
    if (!roots || roots.length === 0) return null;

    const rootAncestors: DocLocation[] = [{ id: null, name: __('Home', 'iarf-network') }];

    return (
        <div className="w-full">
            <h4 className="text-xs font-bold text-gray-500 uppercase tracking-wider mb-2 px-3">
                {__('Folders', 'iarf-network')}
            </h4>
            {roots.map((root) => (
                <FolderItem
                    key={root.id}
                    folder={root}
                    groupId={groupId}
                    activeFolderId={currentFolderId}
                    onSelect={onSelect}
                    defaultExpanded={roots.length === 1}
                    ancestors={rootAncestors}
                    activePath={activePath}
                    onMove={onMove}
                />
            ))}
        </div>
    );
}
