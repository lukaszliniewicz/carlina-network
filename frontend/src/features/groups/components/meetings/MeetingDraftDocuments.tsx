import { useState, type Dispatch, type SetStateAction } from 'react';
import type {
    GroupSettings,
    MeetingArtifactKind,
    MeetingDriveSearchResult,
    MeetingStorageProvider,
} from '@/api';
import Icon from '@/shared/components/Icon';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { useLmsConnections } from '@/features/lms/useLmsConnections';
import {
    artifactKinds,
    getArtifactIcon,
    kindLabels,
    kindTitles,
    type MeetingArtifactDraft,
    type MeetingArtifactSource,
} from './meetingModels';
import { useMeetingDriveSearch } from './useMeetingDriveSearch';
import { useTypeSharing } from './useTypeSharing';

interface Props {
    groupId: number;
    typeId?: number;
    storageProvider: MeetingStorageProvider;
    gdriveParentId: string;
    createAgenda: boolean;
    folders: NonNullable<GroupSettings['gdrive_folders']>;
    artifacts: MeetingArtifactDraft[];
    setArtifacts: Dispatch<SetStateAction<MeetingArtifactDraft[]>>;
    onDirty: () => void;
    onStorageProviderChange: (provider: MeetingStorageProvider) => void;
    onParentFolderChange: (id: string) => void;
    onCreateAgendaChange: (create: boolean) => void;
}

export function MeetingDraftDocuments({
    groupId,
    typeId,
    storageProvider,
    gdriveParentId,
    createAgenda,
    folders,
    artifacts: modalArtifacts,
    setArtifacts: setModalArtifacts,
    onDirty,
    onStorageProviderChange,
    onParentFolderChange,
    onCreateAgendaChange,
}: Props) {
    // Drive is the Library's connection: without it the Drive storage is not offered, and a draft that already uses it says so.
    const driveConnected = useLmsConnections().google_drive;
    const [newArtState, setNewArtState] = useState<MeetingArtifactDraft>(() => ({
        kind: 'agenda',
        title: '',
        source: storageProvider === 'gdrive' ? 'google_doc' : 'external',
        gdrive_file_id: '',
        url: '',
    }));
    const newArt = newArtState;
    // The box follows the meeting's type until somebody sets it.
    const sharedByType = useTypeSharing(groupId, typeId);
    const shared = newArt.shared_with_calendar ?? sharedByType(newArt.kind);
    const setNewArt: Dispatch<SetStateAction<MeetingArtifactDraft>> = (next) => {
        onDirty();
        setNewArtState(next);
    };
    const [selectedNewArtFile, setSelectedNewArtFile] = useState<MeetingDriveSearchResult | null>(
        null,
    );
    const driveSearch = useMeetingDriveSearch(
        groupId,
        `${groupId}|${storageProvider}|${newArt.source}`,
    );
    const {
        query: modalSearchQuery,
        results: modalSearchResults,
        searching: isModalSearching,
        changeQuery: setModalSearchQuery,
        search: handleModalDriveSearch,
    } = driveSearch;
    const resetSelection = () => {
        setSelectedNewArtFile(null);
        driveSearch.reset();
    };
    const changeStorageProvider = (provider: MeetingStorageProvider) => {
        onStorageProviderChange(provider);
        setNewArt((current) => ({
            ...current,
            source: provider === 'gdrive' ? 'google_doc' : 'external',
            gdrive_file_id: '',
            url: '',
        }));
        resetSelection();
        if (provider === 'local')
            setModalArtifacts((current) =>
                current.filter((art) => art.source === 'external' || art.source === 'drive_link'),
            );
    };
    const changeNewArtifactSource = (source: MeetingArtifactSource) => {
        setNewArt((current) => ({ ...current, source, gdrive_file_id: '', url: '' }));
        resetSelection();
    };
    const handleAddModalArtifact = () => {
        const title =
            newArt.title ||
            kindTitles[newArt.kind] ||
            newArt.kind.charAt(0).toUpperCase() + newArt.kind.slice(1);
        setModalArtifacts((current) => [
            ...current,
            { ...newArt, title, shared_with_calendar: shared },
        ]);
        if (newArt.kind === 'agenda') onCreateAgendaChange(false);
        setNewArt((current) => ({
            ...current,
            title: '',
            gdrive_file_id: '',
            url: '',
            shared_with_calendar: undefined,
        }));
        resetSelection();
    };
    return (
        <details className="group rounded-xl border border-meeting-line bg-meeting-surface">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 font-bold text-meeting-strong">
                <span>{__('Optional: storage and materials', 'iarf-network')}</span>
                <span className="text-xs font-normal text-meeting-muted group-open:hidden">
                    {__('Add agenda or documents', 'iarf-network')}
                </span>
                <span className="hidden text-xs font-normal text-meeting-muted group-open:inline">
                    {__('Hide', 'iarf-network')}
                </span>
            </summary>
            <div className="space-y-4 border-t border-meeting-line-soft p-4">
                <div className="border border-meeting-line rounded-xl p-4 bg-meeting-inset/30 space-y-4">
                    <h4 className="text-sm font-bold text-meeting-heading border-b border-meeting-line-soft pb-2">
                        {__('Documents & Materials', 'iarf-network')}
                    </h4>

                    {modalArtifacts.length > 0 && (
                        <div className="space-y-2 max-h-48 overflow-y-auto">
                            {modalArtifacts.map((art) => (
                                <div
                                    key={`${art.source}:${art.gdrive_file_id || art.url || art.kind}:${art.title}`}
                                    className="flex items-center justify-between p-2 bg-meeting-surface border border-meeting-line rounded-lg text-sm shadow-sm"
                                >
                                    <div className="flex items-center gap-2 truncate">
                                        <Icon
                                            name={getArtifactIcon(art.kind)}
                                            className="text-meeting-faint"
                                        />
                                        <span className="font-bold truncate">{art.title}</span>
                                        {art.url && (
                                            <a
                                                href={art.url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="text-xs font-bold underline shrink-0"
                                            >
                                                {_x(
                                                    'Open',
                                                    'action to open a file',
                                                    'iarf-network',
                                                )}
                                            </a>
                                        )}
                                        <span className="text-xs font-bold text-meeting-faint bg-meeting-raised px-2 py-0.5 rounded-full font-normal">
                                            {kindLabels()[art.kind] || art.kind}
                                        </span>
                                        {art.source === 'drive_shortcut' && (
                                            <span className="text-xs text-blue-600 bg-meeting-info-surface px-2 py-0.5 rounded-full font-bold">
                                                {__('Shortcut', 'iarf-network')}
                                            </span>
                                        )}
                                        {art.source === 'drive_copy' && (
                                            <span className="text-xs text-amber-600 bg-meeting-warning-surface px-2 py-0.5 rounded-full font-bold">
                                                {_x(
                                                    'Copy',
                                                    'noun: a copied Drive file',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        )}
                                        {art.source === 'drive_link' && (
                                            <span className="text-xs text-violet-700 bg-violet-50 px-2 py-0.5 rounded-full font-bold">
                                                {__('Linked', 'iarf-network')}
                                            </span>
                                        )}
                                        {art.source === 'google_doc' && (
                                            <span className="text-xs text-green-600 bg-green-50 px-2 py-0.5 rounded-full font-bold">
                                                {__('New Doc', 'iarf-network')}
                                            </span>
                                        )}
                                        {art.source === 'external' && (
                                            <span className="text-xs text-meeting-secondary bg-meeting-raised px-2 py-0.5 rounded-full font-bold">
                                                {_x(
                                                    'Link',
                                                    'noun: a linked external file',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        )}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setModalArtifacts((current) =>
                                                current.filter((item) => item !== art),
                                            )
                                        }
                                        className="text-red-500 hover:text-red-700 text-xs font-bold bg-transparent border-none shadow-none"
                                    >
                                        {__('Remove', 'iarf-network')}
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="p-3 border border-meeting-line rounded-lg bg-meeting-surface space-y-3">
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <label className="block text-xs font-bold text-meeting-secondary">
                                {__('Kind', 'iarf-network')}
                                <select
                                    value={newArt.kind}
                                    onChange={(event) =>
                                        setNewArt({
                                            ...newArt,
                                            kind: event.target.value as MeetingArtifactKind,
                                        })
                                    }
                                    className="mt-1 w-full p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-xs font-medium"
                                >
                                    {artifactKinds.map((kind) => (
                                        <option key={kind} value={kind}>
                                            {kindLabels()[kind] || kind}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block text-xs font-bold text-meeting-secondary">
                                {__('Title (Optional)', 'iarf-network')}
                                <input
                                    value={newArt.title}
                                    onChange={(e) =>
                                        setNewArt({
                                            ...newArt,
                                            title: e.target.value,
                                        })
                                    }
                                    placeholder={__('e.g. Meeting Agenda', 'iarf-network')}
                                    className="mt-1 w-full p-2 border border-meeting-outline rounded-lg text-xs"
                                />
                            </label>
                            <label className="block text-xs font-bold text-meeting-secondary">
                                {__('Source', 'iarf-network')}
                                <select
                                    value={newArt.source}
                                    onChange={(event) =>
                                        changeNewArtifactSource(
                                            event.target.value as MeetingArtifactSource,
                                        )
                                    }
                                    className="mt-1 w-full p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-xs font-medium"
                                >
                                    {storageProvider === 'gdrive' && (
                                        <option value="google_doc">
                                            {__('Create on Drive', 'iarf-network')}
                                        </option>
                                    )}
                                    <option value="drive_link">
                                        {__('Link Drive file (no copy)', 'iarf-network')}
                                    </option>
                                    {storageProvider === 'gdrive' && (
                                        <option value="drive_shortcut">
                                            {__('Add Drive shortcut', 'iarf-network')}
                                        </option>
                                    )}
                                    {storageProvider === 'gdrive' && (
                                        <option value="drive_copy">
                                            {__('Copy Drive file', 'iarf-network')}
                                        </option>
                                    )}
                                    <option value="external">
                                        {__('External link', 'iarf-network')}
                                    </option>
                                </select>
                            </label>
                        </div>

                        {(newArt.source === 'drive_link' ||
                            newArt.source === 'drive_shortcut' ||
                            newArt.source === 'drive_copy') && (
                            <div className="space-y-2">
                                {newArt.source === 'drive_link' && (
                                    <p className="text-xs text-meeting-muted">
                                        {__(
                                            'Links the original Drive file to this meeting. It is not copied or added to the meeting folder, and its existing Drive permissions remain in effect.',
                                            'iarf-network',
                                        )}
                                    </p>
                                )}
                                {!selectedNewArtFile ? (
                                    <div className="flex gap-2">
                                        <input
                                            value={modalSearchQuery}
                                            onChange={(e) => setModalSearchQuery(e.target.value)}
                                            aria-label={__(
                                                'Search Google Drive files',
                                                'iarf-network',
                                            )}
                                            placeholder={__(
                                                'Search Google Drive files...',
                                                'iarf-network',
                                            )}
                                            className="flex-1 p-2 border border-meeting-outline rounded-lg text-xs bg-meeting-surface"
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    handleModalDriveSearch();
                                                }
                                            }}
                                        />
                                        <button
                                            type="button"
                                            onClick={handleModalDriveSearch}
                                            disabled={isModalSearching}
                                            className="px-3 py-1 bg-primary text-white font-bold rounded-lg text-xs hover:opacity-90 disabled:opacity-50"
                                        >
                                            {isModalSearching
                                                ? '...'
                                                : __('Search', 'iarf-network')}
                                        </button>
                                    </div>
                                ) : (
                                    <div className="flex items-center justify-between p-2 bg-green-50 border border-green-200 rounded-lg text-xs text-green-800">
                                        <span className="font-bold truncate">
                                            {sprintf(
                                                /* translators: %s: name of the selected Drive file. */
                                                __('Selected: %s', 'iarf-network'),
                                                selectedNewArtFile.name,
                                            )}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSelectedNewArtFile(null);
                                                setNewArt({
                                                    ...newArt,
                                                    gdrive_file_id: '',
                                                    title: '',
                                                });
                                            }}
                                            className="text-xs font-bold text-red-600 hover:underline bg-transparent border-none shadow-none"
                                        >
                                            {__('Change', 'iarf-network')}
                                        </button>
                                    </div>
                                )}

                                {modalSearchResults.length > 0 && !selectedNewArtFile && (
                                    <div className="max-h-32 overflow-y-auto border border-meeting-line rounded-lg divide-y divide-meeting-line-soft bg-meeting-surface">
                                        {modalSearchResults.map((file) => (
                                            <div
                                                key={file.id}
                                                className="p-2 flex items-center justify-between gap-2 text-xs hover:bg-meeting-inset"
                                            >
                                                <span className="font-medium text-meeting-heading truncate flex-1">
                                                    {file.name}
                                                </span>
                                                <div className="flex items-center gap-1.5 shrink-0">
                                                    {file.url && (
                                                        <a
                                                            href={file.url}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="px-2 py-0.5 text-xs font-semibold bg-meeting-inset border border-meeting-line text-meeting-secondary rounded hover:bg-meeting-raised hover:text-meeting-heading inline-flex items-center gap-1"
                                                            title={__(
                                                                'Preview file in new tab',
                                                                'iarf-network',
                                                            )}
                                                        >
                                                            <Icon name="eye" />{' '}
                                                            {__('View', 'iarf-network')}
                                                        </a>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setSelectedNewArtFile(file);
                                                            setNewArt({
                                                                ...newArt,
                                                                gdrive_file_id: file.id,
                                                                title: newArt.title || file.name,
                                                            });
                                                            driveSearch.clearResults();
                                                        }}
                                                        className="px-2 py-0.5 text-xs font-bold bg-green-50 border border-green-200 text-green-700 rounded hover:bg-green-100"
                                                    >
                                                        {__('Select', 'iarf-network')}
                                                    </button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        {newArt.source === 'external' && (
                            <input
                                value={newArt.url}
                                onChange={(e) =>
                                    setNewArt({
                                        ...newArt,
                                        url: e.target.value,
                                    })
                                }
                                placeholder="https://..."
                                className="w-full p-2 border border-meeting-outline rounded-lg text-xs bg-meeting-surface"
                            />
                        )}

                        <label className="flex items-center gap-2 text-xs font-medium text-meeting-secondary">
                            <input
                                type="checkbox"
                                checked={shared}
                                onChange={(e) =>
                                    setNewArt({
                                        ...newArt,
                                        shared_with_calendar: e.target.checked,
                                    })
                                }
                            />
                            {__('Share with calendar export', 'iarf-network')}
                        </label>

                        <button
                            type="button"
                            onClick={handleAddModalArtifact}
                            disabled={
                                (!newArt.gdrive_file_id &&
                                    (newArt.source === 'drive_link' ||
                                        newArt.source === 'drive_shortcut' ||
                                        newArt.source === 'drive_copy')) ||
                                (!newArt.url && newArt.source === 'external')
                            }
                            className="w-full py-2 bg-meeting-raised hover:bg-gray-200 text-meeting-body font-bold text-xs rounded-lg transition-colors"
                        >
                            {__('Add Document to List', 'iarf-network')}
                        </button>
                    </div>
                </div>
                <div>
                    <label
                        htmlFor="meeting-draft-documents-storage"
                        className="block text-sm font-bold text-meeting-body mb-1"
                    >
                        {__('Storage', 'iarf-network')}
                    </label>
                    <select
                        id="meeting-draft-documents-storage"
                        value={storageProvider}
                        onChange={(e) =>
                            changeStorageProvider(e.target.value as typeof storageProvider)
                        }
                        className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                    >
                        {(driveConnected || storageProvider === 'gdrive') && (
                            <option value="gdrive" disabled={!driveConnected}>
                                {__('Google Drive meeting folder', 'iarf-network')}
                            </option>
                        )}
                        <option value="local">{__('Private local storage', 'iarf-network')}</option>
                    </select>
                    <p className="text-xs text-meeting-muted mt-1">
                        {__(
                            'Local storage keeps uploads outside normal WP media URLs and serves them through permission-checked downloads.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                {storageProvider !== 'local' && driveConnected && folders.length > 0 && (
                    <div>
                        <label
                            htmlFor="meeting-draft-documents-meeting-drive-parent"
                            className="block text-sm font-bold text-meeting-body mb-1"
                        >
                            {__('Meeting Drive parent', 'iarf-network')}
                        </label>
                        <select
                            id="meeting-draft-documents-meeting-drive-parent"
                            value={gdriveParentId}
                            onChange={(e) => onParentFolderChange(e.target.value)}
                            className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                        >
                            <option value="">{__('Use group default', 'iarf-network')}</option>
                            {folders.map((folder) => (
                                <option key={folder.id} value={folder.id}>
                                    {folder.name}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
                {storageProvider !== 'local' &&
                    !modalArtifacts.some((art) => art.kind === 'agenda') && (
                        <div className="rounded-xl border border-blue-100 bg-meeting-info-surface/50 p-4">
                            <label className="flex items-start gap-3 text-sm font-medium text-meeting-strong">
                                <input
                                    type="checkbox"
                                    checked={createAgenda}
                                    onChange={(e) => onCreateAgendaChange(e.target.checked)}
                                    className="mt-0.5"
                                />
                                <span>
                                    <span className="block font-bold">
                                        {__(
                                            'Create an agenda document on publication',
                                            'iarf-network',
                                        )}
                                    </span>
                                    <span className="block text-xs font-normal text-meeting-secondary mt-1">
                                        {__(
                                            'Optional. An agenda or any other document can be added later from the meeting details.',
                                            'iarf-network',
                                        )}
                                    </span>
                                </span>
                            </label>
                        </div>
                    )}
            </div>
        </details>
    );
}
