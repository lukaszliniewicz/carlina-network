import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    meetingEditorStart,
    newDraftStorageFor,
} from '../src/features/groups/components/meetings/drafts/newDraftStoragePolicy.ts';

const answered = <T>(data: T) => ({
    data,
    isLoadingError: false,
    isFetching: false,
    refetch: () => undefined,
});
const waiting = () => ({
    data: undefined,
    isLoadingError: false,
    isFetching: true,
    refetch: () => undefined,
});
const unreadable = () => ({
    data: undefined,
    isLoadingError: true,
    error: new Error('unreadable'),
    isFetching: false,
    refetch: () => undefined,
});
const groupWithFolder = answered({
    meeting_gdrive_parent: { id: 'folder-42' },
    gdrive_folders: [],
});
const driveConnected = answered({ connections: { google_drive: true } });
const driveNotConnected = answered({ connections: { google_drive: false } });

test('without Drive connected a new draft keeps its files on this site, folder or not', () => {
    assert.equal(
        newDraftStorageFor({ driveConnected: false, meetingFolderId: 'folder-42' }),
        'local',
    );
    assert.equal(newDraftStorageFor({ driveConnected: false, meetingFolderId: '' }), 'local');
});

test('with Drive connected a new draft uses Drive only where the group has its meeting folder', () => {
    assert.equal(
        newDraftStorageFor({ driveConnected: true, meetingFolderId: 'folder-42' }),
        'gdrive',
    );
    assert.equal(newDraftStorageFor({ driveConnected: true, meetingFolderId: null }), 'local');
    assert.equal(newDraftStorageFor({ driveConnected: true, meetingFolderId: undefined }), 'local');
});

test('a new draft whose group settings cannot be read is reported as failed, with that read to retry', () => {
    const settings = unreadable();
    const start = meetingEditorStart({ settings, connections: driveConnected });
    assert.equal(start.status, 'failed');
    assert.equal(start.query, settings);
});

test('a new draft whose connections cannot be read is reported as failed, with that read to retry', () => {
    const connections = unreadable();
    const start = meetingEditorStart({ settings: groupWithFolder, connections });
    assert.equal(start.status, 'failed');
    assert.equal(start.query, connections);
});

test('a new draft waits while either answer is still on its way', () => {
    assert.equal(
        meetingEditorStart({ settings: waiting(), connections: driveNotConnected }).status,
        'pending',
    );
    assert.equal(
        meetingEditorStart({ settings: groupWithFolder, connections: waiting() }).status,
        'pending',
    );
});

test('a new draft opens with the storage its group and the connections give', () => {
    assert.deepEqual(
        meetingEditorStart({ settings: groupWithFolder, connections: driveConnected }),
        {
            status: 'open',
            newDraftStorage: 'gdrive',
        },
    );
    assert.deepEqual(
        meetingEditorStart({ settings: groupWithFolder, connections: driveNotConnected }),
        { status: 'open', newDraftStorage: 'local' },
    );
});

test('an existing draft opens at once, because it keeps the storage it was saved with', () => {
    const start = meetingEditorStart({
        draftId: 7,
        settings: unreadable(),
        connections: waiting(),
    });
    assert.deepEqual(start, { status: 'open' });
});
