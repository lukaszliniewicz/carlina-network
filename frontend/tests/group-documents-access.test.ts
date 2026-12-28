import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    canAskGoogleAgain,
    documentMenuEntries,
    effectiveOpenTo,
    folderChoiceValues,
    initialFolderChoice,
    membersSwitchNeedsConfirmation,
    removingLinkStopsMembers,
    sharingProblemKind,
} from '../src/features/groups/utils/documentAccess.ts';

test('a member is offered only the actions the server says she may take', () => {
    assert.deepEqual(
        documentMenuEntries({ type: 'file', can_share: false, can_change: true }, false),
        ['open_in_drive', 'rename', 'delete'],
    );
    assert.deepEqual(
        documentMenuEntries({ type: 'file', can_share: false, can_change: false }, false),
        ['open_in_drive'],
    );
    assert.deepEqual(
        documentMenuEntries({ type: 'file', can_share: true, can_change: false }, false),
        ['open_in_drive', 'copy_link'],
    );
});

test('a folder never offers a link, and a group administrator may choose who changes its items', () => {
    assert.deepEqual(
        documentMenuEntries({ type: 'folder', can_share: true, can_change: false }, true),
        ['open_in_drive', 'who_can_change'],
    );
    assert.deepEqual(documentMenuEntries({ type: 'folder', can_change: true }, false), [
        'open_in_drive',
        'rename',
        'delete',
    ]);
});

test('the public link can be taken off only where the server says so', () => {
    assert.deepEqual(
        documentMenuEntries(
            { type: 'file', can_share: true, can_unshare: true, can_change: true },
            false,
        ),
        ['open_in_drive', 'copy_link', 'remove_link', 'rename', 'delete'],
    );
});

test('a sharing problem is told apart by whether it names a member', () => {
    assert.equal(sharingProblemKind({ name: '', reason: 'drive_unavailable' }), 'drive');
    assert.equal(sharingProblemKind({ name: 'Ann', reason: 'refused' }), 'refused');
    assert.equal(sharingProblemKind({ name: 'Bob', reason: 'no_address' }), 'no_address');
    assert.equal(sharingProblemKind({ name: 'Cy', reason: 'folder_unavailable' }), 'other');
});

test("a subfolder may follow the folder above, and one of the group's own folders may not", () => {
    assert.deepEqual(folderChoiceValues(true), ['admins', 'members_own', 'all_members', 'inherit']);
    assert.deepEqual(folderChoiceValues(false), ['admins', 'members_own', 'all_members']);
});

test("the choice panel opens on the folder's own choice, else on following the folder above", () => {
    assert.equal(initialFolderChoice('all_members', true, 'admins'), 'all_members');
    assert.equal(initialFolderChoice(null, true, 'members_own'), 'inherit');
    assert.equal(initialFolderChoice(null, false, 'members_own'), 'members_own');
    assert.equal(initialFolderChoice(undefined, false, 'admins'), 'admins');
});

test('an administrator may ask Google again only for a refused grant or removal, for a named member', () => {
    assert.equal(sharingProblemKind({ name: 'Ann', reason: 'removal_refused' }), 'removal');
    assert.equal(canAskGoogleAgain({ name: 'Ann', reason: 'refused', user_id: 7 }), true);
    assert.equal(canAskGoogleAgain({ name: 'Ann', reason: 'removal_refused', user_id: 7 }), true);
    assert.equal(canAskGoogleAgain({ name: 'Bob', reason: 'no_address', user_id: 8 }), false);
    assert.equal(canAskGoogleAgain({ name: '', reason: 'drive_unavailable', user_id: 0 }), false);
});

test('the access setting says that access given to members by name stays when the setting changes', () => {
    for (const file of [
        '../src/features/groups/pages/GroupDocuments.tsx',
        '../src/features/directory/pages/AdminDocuments.tsx',
    ]) {
        const source = readFileSync(new URL(file, import.meta.url), 'utf8').replace(/\s+/g, ' ');
        assert.match(
            source,
            /Access given to members by name stays for as long as they remain members\./,
            file,
        );
    }
});

test('only a switch to members is put to the administrator first', () => {
    assert.equal(membersSwitchNeedsConfirmation('anyone', 'members'), true);
    assert.equal(membersSwitchNeedsConfirmation(undefined, 'members'), true);
    assert.equal(membersSwitchNeedsConfirmation('anyone', undefined), true);
    assert.equal(membersSwitchNeedsConfirmation('members', 'anyone'), false);
    assert.equal(membersSwitchNeedsConfirmation('members', 'members'), false);
    assert.equal(membersSwitchNeedsConfirmation('anyone', 'anyone'), false);
});

test('a group that follows the site takes the site setting', () => {
    assert.equal(effectiveOpenTo('', 'anyone'), 'anyone');
    assert.equal(effectiveOpenTo('', 'members'), 'members');
    assert.equal(effectiveOpenTo(null, 'members'), 'members');
    assert.equal(effectiveOpenTo('members', 'anyone'), 'members');
});

test('removing a public link says who loses access in an open group', () => {
    assert.equal(removingLinkStopsMembers('anyone'), true);
    assert.equal(removingLinkStopsMembers('members'), false);
});

test('the access questions use the agreed wording on both screens', () => {
    const groupPage = readFileSync(
        new URL('../src/features/groups/pages/GroupDocuments.tsx', import.meta.url),
        'utf8',
    );
    const adminPage = readFileSync(
        new URL('../src/features/directory/pages/AdminDocuments.tsx', import.meta.url),
        'utf8',
    );
    const members =
        'Google will receive the e-mail address of each member so that they can open these folders. Members need a Google account.';
    assert.ok(groupPage.includes(members));
    assert.ok(adminPage.includes(members));
    assert.ok(
        groupPage.includes(
            'The link stops working for everyone, members of the group included. You can create a new link later.',
        ),
    );
    assert.ok(
        groupPage.includes(
            'The link stops working for people outside the group. Members keep their access.',
        ),
    );
});
