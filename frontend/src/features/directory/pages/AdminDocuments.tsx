import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import React, { useState, useId } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    adminGetGroupsDrive,
    adminSetDocsAccess,
    adminUpdateGroupDrive,
    searchGroupDriveFolders,
    setGroupDocsAccess,
    type DocsOpenTo,
    type GroupDrive,
    type GroupDriveFolder,
    type GroupDriveSearchResult,
} from '@/api';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import { LoadFailed, TextField } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { useLmsConnectionsQuery } from '@/features/lms/useLmsConnections';
import { effectiveOpenTo, membersSwitchNeedsConfirmation } from '../../groups/utils/documentAccess';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface FolderPickerProps {
    groupId: number;
    onAdd: (folder: GroupDriveFolder) => void;
    onClose: () => void;
}

function FolderPicker({ groupId, onAdd, onClose }: FolderPickerProps) {
    const [search, setSearch] = useState('');
    const [results, setResults] = useState<GroupDriveSearchResult[]>([]);
    const [loading, setLoading] = useState(false);

    const handleSearch = async () => {
        if (!search) return;
        setLoading(true);
        try {
            const res = await searchGroupDriveFolders(groupId, search);
            setResults(res || []);
        } catch (err) {
            console.error(err);
            toast.error(__('Error searching folders', 'iarf-network'));
        } finally {
            setLoading(false);
        }
    };

    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 bg-black/50 z-[10050] flex items-center justify-center p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white rounded-xl shadow-2xl max-w-lg w-full overflow-hidden"
                >
                    <div className="p-4 border-b border-gray-100 flex justify-between items-center bg-gray-50">
                        <h4 id={titleId} className="font-bold">
                            {__('Add Google Drive Folder', 'iarf-network')}
                        </h4>
                        <button
                            aria-label={__('Close', 'iarf-network')}
                            onClick={onClose}
                            className="bg-transparent border-none shadow-none"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                    <div className="p-4">
                        <div className="flex gap-2 mb-4">
                            <TextField
                                icon="search"
                                shellClassName="flex-1"
                                placeholder={__('Search folders in Drive...', 'iarf-network')}
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && handleSearch()}
                            />
                            <button
                                onClick={handleSearch}
                                disabled={loading}
                                className="bg-primary text-white px-4 rounded"
                            >
                                {loading ? (
                                    <Icon name="spinner" className="animate-spin" />
                                ) : (
                                    __('Search', 'iarf-network')
                                )}
                            </button>
                        </div>

                        <div className="max-h-[300px] overflow-y-auto">
                            {results.map((folder) => (
                                <div
                                    key={folder.id}
                                    className="flex justify-between items-center p-2 hover:bg-gray-50 border-b"
                                >
                                    <div className="truncate flex-1 pr-2">
                                        <div className="font-bold text-sm truncate">
                                            {folder.name}
                                        </div>
                                        {folder.webViewLink && (
                                            <div className="text-xs text-gray-500">
                                                <a
                                                    href={folder.webViewLink}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="hover:underline"
                                                >
                                                    {__('View in Drive', 'iarf-network')}
                                                </a>
                                            </div>
                                        )}
                                    </div>
                                    <button
                                        onClick={() => onAdd({ id: folder.id, name: folder.name })}
                                        className="text-xs bg-green-50 text-green-600 border border-green-200 px-2 py-1 rounded hover:bg-green-100"
                                    >
                                        {__('Add', 'iarf-network')}
                                    </button>
                                </div>
                            ))}
                            {results.length === 0 && !loading && (
                                <div className="text-center text-gray-500 text-sm">
                                    {__('No results found.', 'iarf-network')}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}

interface GroupDriveEditorProps {
    group: GroupDrive;
}

/** The question before files move to members only: Google then receives each member's address. */
function confirmMembersSwitch(): Promise<boolean> {
    return confirmDialog({
        title: __('Switch to members only?', 'iarf-network'),
        message: __(
            'Google will receive the e-mail address of each member so that they can open these folders. Members need a Google account.',
            'iarf-network',
        ),
        confirmLabel: __('Switch', 'iarf-network'),
    });
}

/** Who may open the files of groups that follow the site. Changing it leaves the files already shared as they are. */
function SiteDocsAccess({ value }: { value: DocsOpenTo }) {
    const queryClient = useQueryClient();
    const mutation = useMutation({
        mutationFn: (openTo: DocsOpenTo) => adminSetDocsAccess(openTo),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin-groups-drive'] });
            toast.success(__('Saved!', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to save', 'iarf-network')),
    });

    const changeSite = async (openTo: DocsOpenTo) => {
        if (membersSwitchNeedsConfirmation(value, openTo) && !(await confirmMembersSwitch()))
            return;
        mutation.mutate(openTo);
    };

    return (
        <div className="bg-white border border-gray-200 rounded-lg shadow-sm p-4 mb-6">
            <label className="flex flex-wrap items-center gap-3">
                <span className="font-bold text-gray-800">
                    {__('Who can open group documents', 'iarf-network')}
                </span>
                <select
                    value={value}
                    disabled={mutation.isPending}
                    onChange={(e) => changeSite(e.target.value as DocsOpenTo)}
                    className="h-9 rounded border border-gray-300 bg-white px-2 text-sm text-gray-700"
                >
                    <option value="anyone">{__('Anyone with the link', 'iarf-network')}</option>
                    <option value="members">
                        {__("The group's members, by e-mail address", 'iarf-network')}
                    </option>
                </select>
            </label>
            <p className="text-xs text-gray-500 mt-2">
                {__(
                    'Groups that follow the site use this setting. Changing it does not change files that are already shared. Access given to members by name stays for as long as they remain members.',
                    'iarf-network',
                )}
            </p>
        </div>
    );
}

function GroupDriveEditor({ group }: GroupDriveEditorProps) {
    const [folders, setFolders] = useState<GroupDriveFolder[]>(group.gdrive_folders || []);
    const [enabled, setEnabled] = useState(group.docs_enabled !== false);
    const [showPicker, setShowPicker] = useState(false);
    const [isDirty, setIsDirty] = useState(false);
    const queryClient = useQueryClient();

    const mutation = useMutation({
        mutationFn: () => adminUpdateGroupDrive(group.id, folders, enabled),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin-groups-drive'] });
            setIsDirty(false);
            toast.success(__('Saved!', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to save', 'iarf-network')),
    });

    const accessMutation = useMutation({
        mutationFn: (openTo: DocsOpenTo | '') => setGroupDocsAccess(group.id, openTo),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin-groups-drive'] });
            toast.success(__('Saved!', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to save', 'iarf-network')),
    });

    const changeAccess = async (value: DocsOpenTo | '') => {
        const siteSetting = group.site_docs_open_to ?? 'members';
        const before = effectiveOpenTo(group.docs_open_to, siteSetting);
        const after = effectiveOpenTo(value, siteSetting);
        if (membersSwitchNeedsConfirmation(before, after) && !(await confirmMembersSwitch()))
            return;
        accessMutation.mutate(value);
    };

    const addFolder = (folder: GroupDriveFolder) => {
        setFolders((current) => [...current, folder]);
        setIsDirty(true);
        setShowPicker(false);
    };

    const removeFolder = (index: number) => {
        setFolders((current) => current.filter((_, itemIndex) => itemIndex !== index));
        setIsDirty(true);
    };

    const updateFolderName = (index: number, name: string) => {
        setFolders((current) =>
            current.map((folder, itemIndex) =>
                itemIndex === index ? { ...folder, name } : folder,
            ),
        );
        setIsDirty(true);
    };

    return (
        <div className="bg-gray-50 border border-gray-200 rounded p-4 mb-4">
            <label className="flex flex-wrap items-center gap-3 mb-4">
                <span className="text-sm font-bold text-gray-700">
                    {__('Who can open these files', 'iarf-network')}
                </span>
                <select
                    value={group.docs_open_to ?? ''}
                    disabled={accessMutation.isPending}
                    onChange={(e) => changeAccess(e.target.value as DocsOpenTo | '')}
                    className="h-9 rounded border border-gray-300 bg-white px-2 text-sm text-gray-700"
                >
                    <option value="">{__('Follow the site', 'iarf-network')}</option>
                    <option value="anyone">{__('Anyone with the link', 'iarf-network')}</option>
                    <option value="members">
                        {__("The group's members, by e-mail address", 'iarf-network')}
                    </option>
                </select>
            </label>
            <div className="flex justify-between items-center mb-4">
                <h4 className="font-bold text-sm text-gray-700">
                    {__('Drive Configuration', 'iarf-network')}
                </h4>
                <label className="flex items-center gap-2 cursor-pointer">
                    <input
                        type="checkbox"
                        checked={enabled}
                        onChange={(e) => {
                            setEnabled(e.target.checked);
                            setIsDirty(true);
                        }}
                        className="text-primary rounded focus:ring-primary"
                    />
                    <span className="text-sm font-bold text-gray-700">
                        {__('Enable Documents', 'iarf-network')}
                    </span>
                </label>
            </div>

            <div className={`space-y-2 mb-3 ${!enabled ? 'opacity-50 pointer-events-none' : ''}`}>
                {folders.map((f, i) => (
                    <div key={f.id} className="flex items-center gap-2">
                        <input
                            value={f.name}
                            onChange={(e) => updateFolderName(i, e.target.value)}
                            className="flex-1 p-2 border border-gray-300 rounded text-sm"
                            placeholder={__('Display Name', 'iarf-network')}
                        />
                        <div className="text-xs text-gray-500 font-mono p-2 bg-white border border-gray-200 rounded">
                            {f.id}
                        </div>
                        <button
                            aria-label={sprintf(
                                /* translators: %s: the name of a Google Drive folder that is being removed from the list. */
                                __('Remove %s', 'iarf-network'),
                                f.name || f.id,
                            )}
                            onClick={() => removeFolder(i)}
                            className="text-red-500 hover:text-red-700 px-2 bg-transparent border-none"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                ))}
                {folders.length === 0 && (
                    <p className="text-xs text-gray-500 italic">
                        {__('No folders connected.', 'iarf-network')}
                    </p>
                )}
            </div>

            <div className="flex justify-between items-center">
                <button
                    onClick={() => setShowPicker(true)}
                    className="text-xs bg-white border border-gray-300 text-gray-700 px-3 py-1.5 rounded hover:bg-gray-100"
                >
                    <Icon name="google-drive" /> {__('Add Folder', 'iarf-network')}
                </button>

                {isDirty && (
                    <button
                        onClick={() => mutation.mutate()}
                        disabled={mutation.isPending}
                        className="bg-primary text-white px-4 py-1.5 rounded text-sm hover:opacity-90"
                    >
                        {mutation.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Save Changes', 'iarf-network')}
                    </button>
                )}
            </div>

            {showPicker && (
                <FolderPicker
                    groupId={group.id}
                    onAdd={addFolder}
                    onClose={() => setShowPicker(false)}
                />
            )}
        </div>
    );
}

export default function AdminDocuments() {
    const groupsQuery = useQuery({
        queryKey: ['admin-groups-drive'],
        queryFn: () => adminGetGroupsDrive(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const { data: groups, isLoading } = groupsQuery;
    // Group documents are kept in Google Drive, so the screen is offered only when that connection is there.
    const connections = useLmsConnectionsQuery();

    const [expandedGroup, setExpandedGroup] = useState<number | null>(null);
    // Groups opened once keep their editor mounted, hidden while closed, so unsaved edits survive.
    const [openedGroups, setOpenedGroups] = useState<number[]>([]);
    const [filter, setFilter] = useState('');
    const toggleGroup = (groupId: number) => {
        setExpandedGroup(expandedGroup === groupId ? null : groupId);
        setOpenedGroups((opened) => (opened.includes(groupId) ? opened : [...opened, groupId]));
    };

    if (isLoading || connections.isPending)
        return <div className="p-8">{__('Loading groups...', 'iarf-network')}</div>;
    // Only an answer that says Drive is not connected reads as "not connected"; a read that failed is shown as failed.
    const driveConnected = connections.data?.connections?.google_drive;
    if (connections.isLoadingError || typeof driveConnected !== 'boolean') {
        return (
            <div className="max-w-4xl mx-auto py-8">
                <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                    {__('Manage Group Documents', 'iarf-network')}
                </h1>
                <LoadFailed
                    query={connections}
                    message={__(
                        'The site settings could not be read, so group documents cannot be shown.',
                        'iarf-network',
                    )}
                />
            </div>
        );
    }
    if (!driveConnected) {
        return (
            <div className="max-w-4xl mx-auto py-8">
                <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                    {__('Manage Group Documents', 'iarf-network')}
                </h1>
                <p className="text-gray-600">
                    {__(
                        'Group documents are kept in Google Drive, which is not connected on this site.',
                        'iarf-network',
                    )}
                </p>
            </div>
        );
    }

    if (groupsQuery.isLoadingError) {
        return (
            <div className="max-w-4xl mx-auto py-8">
                <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                    {__('Manage Group Documents', 'iarf-network')}
                </h1>
                <LoadFailed query={groupsQuery} />
            </div>
        );
    }
    const filtered = (groups || []).filter((group) =>
        group.name.toLowerCase().includes(filter.toLowerCase()),
    );

    return (
        <div className="max-w-4xl mx-auto py-8">
            <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                {__('Manage Group Documents', 'iarf-network')}
            </h1>

            {groups && groups.length > 0 && (
                <SiteDocsAccess value={groups[0].site_docs_open_to ?? 'members'} />
            )}

            <TextField
                icon="search"
                shellClassName="mb-6"
                placeholder={__('Search groups...', 'iarf-network')}
                value={filter}
                onChange={(e) => setFilter(e.target.value)}
            />

            <div className="space-y-4">
                {filtered.map((group) => (
                    <div
                        key={group.id}
                        className="bg-white border border-gray-200 rounded-lg shadow-sm overflow-hidden"
                    >
                        <div
                            role="button"
                            tabIndex={0}
                            aria-expanded={expandedGroup === group.id}
                            className="p-4 flex justify-between items-center cursor-pointer hover:bg-gray-50"
                            onClick={() => toggleGroup(group.id)}
                            onKeyDown={(event) => {
                                if (event.key !== 'Enter' && event.key !== ' ') return;
                                event.preventDefault();
                                toggleGroup(group.id);
                            }}
                        >
                            <div>
                                <h3 className="font-bold text-gray-800">{group.name}</h3>
                                <p className="text-xs text-gray-500">
                                    {sprintf(
                                        __('%1$s folder(s) connected', 'iarf-network'),
                                        group.gdrive_folders.length,
                                    )}
                                </p>
                            </div>
                            <Icon
                                name={expandedGroup === group.id ? 'chevron-up' : 'chevron-down'}
                                className="text-gray-400"
                            />
                        </div>

                        {openedGroups.includes(group.id) && (
                            <div
                                hidden={expandedGroup !== group.id}
                                className="p-4 border-t border-gray-100 animate-fade-in"
                            >
                                <GroupDriveEditor group={group} />
                            </div>
                        )}
                    </div>
                ))}
            </div>
        </div>
    );
}
