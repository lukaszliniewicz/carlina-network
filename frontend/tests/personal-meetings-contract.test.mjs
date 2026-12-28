import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const api = read('src/api/meetings.ts');
const workspace = read('src/features/directory/components/member-tabs/MemberMeetings.tsx');

test('private meeting creation remains idempotent while making a real accessible modal', () => {
    assert.match(workspace, /export function CreatePrivateMeetingModal/);
    assert.match(workspace, /useModalDialog\(/);
    assert.match(workspace, /Discard private meeting draft/);
    assert.match(workspace, /idempotencyKey \|\| crypto\.randomUUID\(\)/);
    assert.match(workspace, /setIdempotencyKey\(''\)/);
    assert.match(workspace, /<TimezoneCombobox/);
    assert.match(workspace, /Generate Zoom/);
    assert.match(workspace, /!draft\.generateZoom/);
});

test('private meeting people are selected with the member picker and visible as removable chips', () => {
    assert.match(workspace, /<UserSearchModal/);
    assert.match(workspace, /onUsersSelected=\{selectParticipants\}/);
    assert.match(workspace, /initialSelectedUsers=\{participants\}/);
    assert.match(workspace, /Selected participants/);
    assert.match(workspace, /__\('Remove %s', 'iarf-network'\),[\s\S]{0,120}?person\.name/);
    assert.doesNotMatch(workspace, /comma-separated/);
});

test('private details are fetched only after their summary row is opened', () => {
    assert.match(api, /export const getPersonalMeeting/);
    assert.match(api, /members\/me\/personal-meetings\/\$\{meetingId\}/);
    assert.match(workspace, /function PrivateMeetingDetailModal/);
    assert.match(workspace, /enabled: meetingId > 0/);
    assert.match(workspace, /label=(?:"View details"|\{__\('View details', 'iarf-network'\)\})/);
    assert.match(workspace, /meeting\?\.zoom_join_url/);
    assert.match(workspace, /Private meeting · You own this/);
});

test('personal meeting creation pairs its body key with the explicit request header', () => {
    const personalCreateStart = api.indexOf('export const createPersonalMeeting');
    const nextStart = api.indexOf('export const updateGroupMeeting', personalCreateStart);
    assert.ok(personalCreateStart >= 0 && nextStart > personalCreateStart);
    const personalCreate = api.slice(personalCreateStart, nextStart);
    assert.match(
        personalCreate,
        /client\s*\.post[\s\S]*?data,[\s\S]*?headers:[\s\S]*?['"]Idempotency-Key['"]:[\s\S]*?data\.idempotency_key/,
    );
});

test('a planned-meetings reply without items or meta stays inside the tab', () => {
    assert.match(workspace, /if \(!page \|\| !Array\.isArray\(page\.items\)\)\s*throw new Error/);
    assert.match(workspace, /meta: page\.meta \?\? \{\}/);
    assert.match(
        workspace,
        /planned\.isError \?[\s\S]{0,800}?Try again[\s\S]{0,120}?planned\.refetch\(\)/,
    );
});
