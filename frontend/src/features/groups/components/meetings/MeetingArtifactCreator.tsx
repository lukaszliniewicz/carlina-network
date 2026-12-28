import { useLayoutEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { warnCalendarNotUpdated } from './calendarWarning';
import { createMeetingArtifact, getGroupDocs, uploadMeetingArtifact } from '@/api';
import type { GroupMeeting, MeetingArtifactCreateInput, MeetingArtifactKind } from '@/api';
import type { Group } from '@/types';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { artifactKinds, kindLabels, kindTitles } from './meetingModels';
import { useMeetingDriveSearch } from './useMeetingDriveSearch';
import { useTypeSharing } from './useTypeSharing';
import type {
    MeetingArtifactCreatorDraft,
    MeetingArtifactSource,
    SelectableDriveFile,
} from './meetingModels';

type ArtifactCreatorProps = { group: Group; meeting: GroupMeeting };
export function ArtifactCreator(props: ArtifactCreatorProps) {
    const { group, meeting } = props;
    return (
        <ArtifactCreatorDraft
            key={`${group.id}:${meeting.id}:${meeting.storage_provider}:${meeting.gdrive_folder_id || ''}`}
            {...props}
        />
    );
}
function ArtifactCreatorDraft({ group, meeting }: ArtifactCreatorProps) {
    const queryClient = useQueryClient();
    const fileRef = useRef<HTMLInputElement | null>(null);
    const [draft, setDraft] = useState<MeetingArtifactCreatorDraft>({
        kind: 'minutes',
        title: '',
        source: meeting.gdrive_folder_id ? 'google_doc' : 'upload',
        provider: meeting.storage_provider === 'gdrive' ? 'gdrive' : 'local',
        google_type: 'doc',
        gdrive_file_id: '',
        url: '',
    });

    // The box follows the meeting's type until somebody sets it.
    const sharedByType = useTypeSharing(group.id, meeting.type_id);
    const shared = draft.shared_with_calendar ?? sharedByType(draft.kind);

    const driveSearch = useMeetingDriveSearch(
        group.id,
        `${group.id}:${meeting.id}:${draft.source}`,
    );
    const {
        query: driveSearchQuery,
        results: driveSearchResults,
        searching: isDriveSearching,
        searchedQuery,
        changeQuery: setDriveSearchQuery,
        search: handleDriveSearch,
    } = driveSearch;
    const [selectedDriveFile, setSelectedDriveFile] = useState<SelectableDriveFile | null>(null);

    const { data: folderFiles = [], isLoading: isFolderLoading } = useQuery({
        queryKey: ['group-meeting-folder-files', group.id, meeting.gdrive_folder_id],
        queryFn: () => getGroupDocs(group.id, meeting.gdrive_folder_id),
        enabled: draft.source === 'folder_file' && Boolean(meeting.gdrive_folder_id),
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const filesList = Array.isArray(folderFiles) ? folderFiles : folderFiles.files;
    const filesOnly = filesList.filter((file) => file.type !== 'folder');

    const changeArtifactSource = (source: MeetingArtifactSource) => {
        setDraft((current) => ({
            ...current,
            source,
            gdrive_file_id: '',
            url: '',
        }));
        setSelectedDriveFile(null);
        driveSearch.reset();
    };

    const liveRef = useRef(false);
    const pendingRef = useRef(false);
    useLayoutEffect(() => {
        liveRef.current = true;
        return () => {
            liveRef.current = false;
        };
    }, []);
    type Target = { groupId: number; meetingId: number };
    const target: Target = { groupId: group.id, meetingId: meeting.id };
    const refresh = ({ groupId, meetingId }: Target) => {
        void queryClient.invalidateQueries({ queryKey: ['group-meeting', groupId, meetingId] });
        void queryClient.invalidateQueries({ queryKey: ['group-meetings', groupId] });
    };
    const createMutation = useMutation({
        mutationFn: ({
            target,
            payload,
        }: {
            target: Target;
            payload: MeetingArtifactCreateInput;
        }) => createMeetingArtifact(target.groupId, target.meetingId, payload),
        onSuccess: (created, { target }) => {
            refresh(target);
            if (created.calendar_warning)
                warnCalendarNotUpdated(created.calendar_warning, {
                    title: __('The calendar entry was not updated', 'iarf-network'),
                    groupId: target.groupId,
                    meetingId: target.meetingId,
                    onSynced: () => refresh(target),
                });
            if (!liveRef.current) return;
            setDraft((current) => ({ ...current, title: '', gdrive_file_id: '', url: '' }));
            setSelectedDriveFile(null);
            driveSearch.reset();
        },
        onError: (error: unknown) => {
            if (liveRef.current)
                toast.error(
                    getApiErrorMessage(error, __('Could not add artifact', 'iarf-network')),
                );
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const uploadMutation = useMutation({
        mutationFn: ({
            target,
            file,
            draft,
        }: {
            target: Target;
            file: File;
            draft: MeetingArtifactCreatorDraft;
        }) => uploadMeetingArtifact(target.groupId, target.meetingId, file, draft),
        onSuccess: (uploadedArtifact, { target, draft: uploaded }) => {
            refresh(target);
            if (uploadedArtifact.calendar_warning)
                warnCalendarNotUpdated(uploadedArtifact.calendar_warning, {
                    title: __('The calendar entry was not updated', 'iarf-network'),
                    groupId: target.groupId,
                    meetingId: target.meetingId,
                    onSynced: () => refresh(target),
                });
            if (!liveRef.current) return;
            setDraft((current) =>
                current.title === uploaded.title ? { ...current, title: '' } : current,
            );
        },
        onError: (error: unknown) => {
            if (liveRef.current)
                toast.error(getApiErrorMessage(error, __('Upload failed', 'iarf-network')));
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const isPending = createMutation.isPending || uploadMutation.isPending;
    const submitArtifact = () => {
        if (!liveRef.current || pendingRef.current) return;
        const payload: MeetingArtifactCreateInput = {
            kind: draft.kind,
            title:
                draft.title ||
                kindTitles[draft.kind] ||
                draft.kind.charAt(0).toUpperCase() + draft.kind.slice(1),
            shared_with_calendar: shared,
        };
        if (
            draft.source === 'drive_copy' ||
            draft.source === 'drive_shortcut' ||
            draft.source === 'drive_link' ||
            draft.source === 'folder_file'
        ) {
            payload.gdrive_file_id = draft.gdrive_file_id;
            if (draft.source === 'drive_shortcut') payload.create_shortcut = true;
            if (draft.source === 'drive_link' || draft.source === 'folder_file')
                payload.link_existing = true;
        } else if (draft.source === 'external') {
            payload.provider = 'external';
            payload.url = draft.url;
        } else {
            payload.create_google_file = true;
            payload.google_type = draft.google_type;
        }
        pendingRef.current = true;
        createMutation.mutate({ target, payload });
    };

    return (
        <fieldset
            disabled={isPending}
            className="min-w-0 p-4 bg-meeting-inset border-t border-meeting-line space-y-3"
        >
            <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
                <select
                    aria-label={__('New document type', 'iarf-network')}
                    value={draft.kind}
                    onChange={(event) =>
                        setDraft({
                            ...draft,
                            kind: event.target.value as MeetingArtifactKind,
                        })
                    }
                    className="p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-sm font-medium"
                >
                    {artifactKinds.map((kind) => (
                        <option key={kind} value={kind}>
                            {kindLabels()[kind] || kind.charAt(0).toUpperCase() + kind.slice(1)}
                        </option>
                    ))}
                </select>
                <input
                    aria-label={__('New document title', 'iarf-network')}
                    value={draft.title}
                    onChange={(e) => setDraft({ ...draft, title: e.target.value })}
                    placeholder={__('Title', 'iarf-network')}
                    className="p-2 border border-meeting-outline rounded-lg text-sm md:col-span-2"
                />
                <select
                    aria-label={__('Document source', 'iarf-network')}
                    value={draft.source}
                    onChange={(event) =>
                        changeArtifactSource(event.target.value as MeetingArtifactSource)
                    }
                    className="p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-sm font-medium"
                >
                    {meeting.gdrive_folder_id && (
                        <option value="google_doc">{__('Create on Drive', 'iarf-network')}</option>
                    )}
                    <option value="drive_link">
                        {__('Link Drive file (no copy)', 'iarf-network')}
                    </option>
                    {meeting.gdrive_folder_id && (
                        <option value="drive_shortcut">
                            {__('Add Drive shortcut', 'iarf-network')}
                        </option>
                    )}
                    {meeting.gdrive_folder_id && (
                        <option value="drive_copy">{__('Copy Drive file', 'iarf-network')}</option>
                    )}
                    {meeting.gdrive_folder_id && (
                        <option value="folder_file">
                            {__('Choose from meeting folder', 'iarf-network')}
                        </option>
                    )}
                    <option value="upload">{__('Upload', 'iarf-network')}</option>
                    <option value="external">{__('External link', 'iarf-network')}</option>
                </select>
            </div>

            {(draft.source === 'drive_link' ||
                draft.source === 'drive_shortcut' ||
                draft.source === 'drive_copy') && (
                <div className="space-y-2">
                    {draft.source === 'drive_link' && (
                        <p className="text-xs text-meeting-muted">
                            {__(
                                'Links the original Drive file in place. No copy or shortcut is created, and the file keeps its current Drive permissions.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {!selectedDriveFile ? (
                        <div className="flex gap-2">
                            <input
                                value={driveSearchQuery}
                                onChange={(e) => setDriveSearchQuery(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        handleDriveSearch();
                                    }
                                }}
                                aria-label={__('Search Google Drive files', 'iarf-network')}
                                placeholder={__('Search Google Drive files...', 'iarf-network')}
                                className="flex-1 p-2 border border-meeting-outline rounded-lg text-sm bg-meeting-surface"
                            />
                            <button
                                type="button"
                                onClick={handleDriveSearch}
                                disabled={isDriveSearching}
                                className="px-4 py-2 bg-primary text-white font-bold rounded-lg text-sm hover:opacity-90 disabled:opacity-50 flex items-center justify-center min-w-[80px]"
                            >
                                {isDriveSearching ? (
                                    <Icon name="spinner" className="animate-spin" />
                                ) : (
                                    __('Search', 'iarf-network')
                                )}
                            </button>
                        </div>
                    ) : (
                        <div className="flex items-center justify-between p-3 bg-green-50 border border-green-200 rounded-lg text-sm text-green-800">
                            <div className="flex items-center gap-2 truncate">
                                <Icon name="circle-check" className="text-green-600" />
                                <span className="font-bold truncate">
                                    {sprintf(
                                        /* translators: %s: name of the selected Drive file. */
                                        __('Selected: %s', 'iarf-network'),
                                        selectedDriveFile.name,
                                    )}
                                </span>
                                <span className="text-xs text-meeting-faint">
                                    ({selectedDriveFile.id})
                                </span>
                            </div>
                            <button
                                type="button"
                                onClick={() => {
                                    setSelectedDriveFile(null);
                                    setDraft({ ...draft, gdrive_file_id: '', title: '' });
                                }}
                                className="text-xs font-bold text-red-600 hover:underline bg-transparent border-none shadow-none"
                            >
                                {__('Change', 'iarf-network')}
                            </button>
                        </div>
                    )}

                    {driveSearchResults.length > 0 && !selectedDriveFile && (
                        <div className="max-h-48 overflow-y-auto border border-meeting-line rounded-lg divide-y divide-meeting-line-soft bg-meeting-surface">
                            {driveSearchResults.map((file) => (
                                <div
                                    key={file.id}
                                    className="p-2 flex items-center justify-between gap-3 text-sm hover:bg-meeting-inset"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="font-medium text-meeting-heading truncate">
                                            {file.name}
                                        </div>
                                        <div className="text-xs text-meeting-faint flex items-center gap-2">
                                            <span>
                                                {file.mime?.split('.').pop() ||
                                                    __('File', 'iarf-network')}
                                            </span>
                                            {file.modified && (
                                                <span>
                                                    {'• '}
                                                    {sprintf(
                                                        /* translators: %s: formatted date the file was last changed. */
                                                        __('Modified: %s', 'iarf-network'),
                                                        new Date(file.modified).toLocaleDateString(
                                                            displayLocale(),
                                                        ),
                                                    )}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2 shrink-0">
                                        {file.url && (
                                            <a
                                                href={file.url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="px-2.5 py-1 text-xs font-bold bg-meeting-inset border border-meeting-line text-meeting-secondary rounded hover:bg-meeting-raised hover:text-meeting-heading inline-flex items-center gap-1"
                                                title={__(
                                                    'Preview file in new tab',
                                                    'iarf-network',
                                                )}
                                            >
                                                <Icon name="eye" /> {__('View', 'iarf-network')}
                                            </a>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSelectedDriveFile(file);
                                                setDraft({
                                                    ...draft,
                                                    gdrive_file_id: file.id,
                                                    title: draft.title || file.name,
                                                });
                                                driveSearch.clearResults();
                                            }}
                                            className="px-2.5 py-1 text-xs font-bold bg-green-50 border border-green-200 text-green-700 rounded hover:bg-green-100"
                                        >
                                            {__('Select', 'iarf-network')}
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                    {searchedQuery !== null &&
                        driveSearchResults.length === 0 &&
                        !selectedDriveFile &&
                        !isDriveSearching && (
                            <p className="text-xs text-meeting-muted italic">
                                {sprintf(
                                    /* translators: %s: the Drive file search text the member typed. */
                                    __(
                                        'No files found matching "%s". Try a different name.',
                                        'iarf-network',
                                    ),
                                    searchedQuery,
                                )}
                            </p>
                        )}
                </div>
            )}

            {draft.source === 'folder_file' && (
                <div className="space-y-2">
                    {!selectedDriveFile ? (
                        <div>
                            {isFolderLoading ? (
                                <div className="flex items-center gap-2 text-sm text-meeting-muted p-2 bg-meeting-surface border border-meeting-line rounded-lg">
                                    <Icon name="spinner" className="animate-spin text-primary" />{' '}
                                    {__('Listing meeting folder files...', 'iarf-network')}
                                </div>
                            ) : filesOnly.length > 0 ? (
                                <div className="max-h-48 overflow-y-auto border border-meeting-line rounded-lg divide-y divide-meeting-line-soft bg-meeting-surface">
                                    {filesOnly.map((file) => (
                                        <div
                                            key={file.id}
                                            className="p-2 flex items-center justify-between gap-3 text-sm hover:bg-meeting-inset"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="font-medium text-meeting-heading truncate">
                                                    {file.name}
                                                </div>
                                                <div className="text-xs text-meeting-faint flex items-center gap-2">
                                                    <span>
                                                        {file.mimeType?.split('.').pop() ||
                                                            __('File', 'iarf-network')}
                                                    </span>
                                                    {file.modifiedTime && (
                                                        <span>
                                                            {'• '}
                                                            {sprintf(
                                                                /* translators: %s: formatted date the file was last changed. */
                                                                __('Modified: %s', 'iarf-network'),
                                                                new Date(
                                                                    file.modifiedTime,
                                                                ).toLocaleDateString(
                                                                    displayLocale(),
                                                                ),
                                                            )}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-2 shrink-0">
                                                {file.webViewLink && (
                                                    <a
                                                        href={file.webViewLink}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="px-2.5 py-1 text-xs font-bold bg-meeting-inset border border-meeting-line text-meeting-secondary rounded hover:bg-meeting-raised hover:text-meeting-heading inline-flex items-center gap-1"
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
                                                        setSelectedDriveFile({
                                                            id: file.id,
                                                            name: file.name,
                                                        });
                                                        setDraft({
                                                            ...draft,
                                                            gdrive_file_id: file.id,
                                                            title: draft.title || file.name,
                                                        });
                                                    }}
                                                    className="px-2.5 py-1 text-xs font-bold bg-green-50 border border-green-200 text-green-700 rounded hover:bg-green-100"
                                                >
                                                    {__('Select', 'iarf-network')}
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-xs text-meeting-muted italic p-3 bg-meeting-surface border border-meeting-line rounded-lg">
                                    {__(
                                        'No files found in the meeting folder. Upload files directly to the Google Drive folder, then refresh or choose a file here.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                        </div>
                    ) : (
                        <div className="flex items-center justify-between p-3 bg-green-50 border border-green-200 rounded-lg text-sm text-green-800">
                            <div className="flex items-center gap-2 truncate">
                                <Icon name="circle-check" className="text-green-600" />
                                <span className="font-bold truncate">
                                    {sprintf(
                                        /* translators: %s: name of the selected Drive file. */
                                        __('Selected: %s', 'iarf-network'),
                                        selectedDriveFile.name,
                                    )}
                                </span>
                                <span className="text-xs text-meeting-faint">
                                    ({selectedDriveFile.id})
                                </span>
                            </div>
                            <button
                                type="button"
                                onClick={() => {
                                    setSelectedDriveFile(null);
                                    setDraft({ ...draft, gdrive_file_id: '', title: '' });
                                }}
                                className="text-xs font-bold text-red-600 hover:underline bg-transparent border-none shadow-none"
                            >
                                {__('Change', 'iarf-network')}
                            </button>
                        </div>
                    )}
                </div>
            )}

            {draft.source === 'external' && (
                <input
                    value={draft.url}
                    onChange={(e) => setDraft({ ...draft, url: e.target.value })}
                    placeholder="https://..."
                    className="w-full p-2 border border-meeting-outline rounded-lg text-sm"
                />
            )}
            {draft.source === 'upload' && meeting.gdrive_folder_id && (
                <div>
                    <label
                        htmlFor="meeting-artifact-creator-upload-destination"
                        className="block text-xs font-bold text-meeting-secondary mb-1"
                    >
                        {__('Upload destination', 'iarf-network')}
                    </label>
                    <select
                        id="meeting-artifact-creator-upload-destination"
                        value={draft.provider}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                provider: event.target.value === 'local' ? 'local' : 'gdrive',
                            })
                        }
                        className="p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-sm"
                    >
                        <option value="gdrive">
                            {__('Meeting Google Drive folder', 'iarf-network')}
                        </option>
                        <option value="local">{__('Private local storage', 'iarf-network')}</option>
                    </select>
                </div>
            )}
            <div className="flex flex-wrap justify-between gap-3">
                <label className="flex items-center gap-2 text-xs font-medium text-meeting-secondary">
                    <input
                        type="checkbox"
                        checked={shared}
                        onChange={(e) =>
                            setDraft({ ...draft, shared_with_calendar: e.target.checked })
                        }
                    />
                    {__('Share with calendar export', 'iarf-network')}
                </label>
                <div className="flex gap-2">
                    <input
                        ref={fileRef}
                        type="file"
                        className="hidden"
                        onChange={(e) => {
                            const file = e.target.files?.[0];
                            if (file && liveRef.current && !pendingRef.current) {
                                pendingRef.current = true;
                                uploadMutation.mutate({
                                    target,
                                    file,
                                    draft: { ...draft, shared_with_calendar: shared },
                                });
                            }
                            if (e.target) e.target.value = '';
                        }}
                    />
                    {draft.source === 'upload' ? (
                        <button
                            onClick={() => fileRef.current?.click()}
                            className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90"
                        >
                            {__('Choose file', 'iarf-network')}
                        </button>
                    ) : (
                        <button
                            onClick={submitArtifact}
                            disabled={
                                (!draft.gdrive_file_id &&
                                    (draft.source === 'drive_link' ||
                                        draft.source === 'drive_shortcut' ||
                                        draft.source === 'drive_copy' ||
                                        draft.source === 'folder_file')) ||
                                createMutation.isPending
                            }
                            className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 disabled:opacity-50"
                        >
                            {__('Add material', 'iarf-network')}
                        </button>
                    )}
                </div>
            </div>
        </fieldset>
    );
}
