import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

test('meeting invitation deep links remain a distinct, exact-route UI scope', () => {
    const groupView = read('src/features/groups/pages/GroupView.tsx');
    const meetings = read('src/features/groups/pages/GroupMeetings.tsx');
    const polls = read('src/features/groups/pages/GroupPolls.tsx');
    const groupOutletContext = read('src/features/groups/pages/groupOutletContext.ts');
    const detail = read('src/features/groups/components/meetings/MeetingDetailModal.tsx');

    assert.match(groupView, /'meeting_guest'/);
    assert.match(groupView, /if \(meetingAccessQuery\.data\) return 'meeting_guest';/);
    assert.match(groupView, /const isMeetingGuest = accessMode === 'meeting_guest';/);
    assert.match(groupView, /const isPollGuest = accessMode === 'poll_guest';/);
    assert.match(
        groupView,
        /const isScopedGuest = isTopicGuest \|\| isMeetingGuest \|\| isPollGuest;/,
    );
    assert.match(groupView, /!isMeetingGuest && !isPollGuest && routeUnavailable/);
    assert.match(groupView, /!isScopedGuest &&\s*parentGroups\.map/);
    assert.match(groupView, /!isScopedGuest && !!group\.subgroups\?\.length/);
    assert.doesNotMatch(groupView, /if \(meetingAccessQuery\.data\) return 'topic_guest';/);
    assert.match(groupView, /getSchedulerPoll\(requestedPollId\)/);
    assert.match(groupView, /return 'poll_guest';/);
    assert.match(groupView, /Number\(pollAccessQuery\.data\.bp_group_id \|\| 0\) === groupId/);
    assert.match(groupView, /Number\(pollAccessQuery\.data\.meeting_id \|\| 0\) > 0/);
    assert.match(groupView, /sharedPollContext: pollAccessQuery\.data \|\| null/);

    assert.match(polls, /const isPollGuest = accessMode === 'poll_guest';/);
    assert.match(polls, /enabled: !isPollGuest,/);
    assert.match(
        polls,
        /sharedPollContext && String\(sharedPollContext\.poll_id\) === String\(pollIdParam\)/,
    );
    assert.match(polls, /!isPollGuest && \(/);
    assert.match(groupOutletContext, /'poll_guest'/);

    assert.match(meetings, /const isMeetingGuest = accessMode === 'meeting_guest';/);
    assert.match(meetings, /if \(isMeetingGuest && selectedId <= 0\)/);
    assert.match(meetings, /enabled: !isMeetingGuest,/);
    assert.match(meetings, /enabled: selectedId > 0,/);
    assert.match(meetings, /Keep this after the hooks above/);
    assert.match(meetings, /canViewParticipants=\{!isMeetingGuest\}/);
    assert.doesNotMatch(meetings, /accessMode === 'topic_guest'/);
    assert.match(groupOutletContext, /'meeting_guest'/);
    assert.match(detail, /canViewParticipants = true/);
    assert.match(detail, /enabled: Boolean\(meeting\?\.id\) && canViewParticipants/);
    assert.match(detail, /canViewParticipants\s*\?\s*\[\s*\{\s*id: 'participants'/);
    assert.match(detail, /canViewParticipants && activeTab === 'participants'/);
});
