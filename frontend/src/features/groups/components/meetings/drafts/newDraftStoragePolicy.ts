/**
 * Where a new meeting draft keeps its files: Google Drive only when Drive is connected and the group has its
 * meeting folder, otherwise this site. The server applies the same rule when a draft arrives without a choice.
 */
export function newDraftStorageFor({
    driveConnected,
    meetingFolderId,
}: {
    driveConnected: boolean;
    meetingFolderId: string | null | undefined;
}): 'gdrive' | 'local' {
    return driveConnected && Boolean(meetingFolderId) ? 'gdrive' : 'local';
}

/** The part of a query's answer that the editor's start reads. */
export type EditorRead<T> = {
    data: T | undefined;
    isLoadingError: boolean;
    error?: unknown;
    isFetching: boolean;
    refetch: () => unknown;
};

export type MeetingEditorStart =
    | { status: 'pending' }
    | { status: 'failed'; query: Pick<EditorRead<unknown>, 'error' | 'isFetching' | 'refetch'> }
    | { status: 'open'; newDraftStorage?: 'gdrive' | 'local' };

/**
 * Whether the meeting editor can open. An existing draft keeps the storage it was saved with, so it opens at once.
 * A new draft opens when both answers that decide its storage have arrived, and names the read that failed otherwise.
 */
export function meetingEditorStart({
    draftId,
    settings,
    connections,
}: {
    draftId?: number;
    settings: EditorRead<{
        meeting_gdrive_parent?: { id: string } | null;
        gdrive_folders?: Array<{ id: string }> | null;
    }>;
    connections: EditorRead<{ connections?: { google_drive?: boolean } }>;
}): MeetingEditorStart {
    if (draftId) return { status: 'open' };
    if (settings.isLoadingError) return { status: 'failed', query: settings };
    if (connections.isLoadingError) return { status: 'failed', query: connections };
    if (!settings.data || !connections.data) return { status: 'pending' };
    return {
        status: 'open',
        newDraftStorage: newDraftStorageFor({
            driveConnected: Boolean(connections.data.connections?.google_drive),
            meetingFolderId:
                settings.data.meeting_gdrive_parent?.id || settings.data.gdrive_folders?.[0]?.id,
        }),
    };
}
