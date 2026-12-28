import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const meetings = [
    'src/features/groups/pages/GroupMeetings.tsx',
    'src/features/groups/components/meetings/meetingModels.ts',
    'src/features/groups/components/meetings/MeetingCollection.tsx',
    'src/features/groups/components/meetings/MeetingFormModal.tsx',
    'src/features/groups/components/meetings/MeetingParticipantsField.tsx',
    ...[
        'MeetingDraftWorkspace',
        'MeetingDraftFields',
        'MeetingDraftOptions',
        'MeetingDraftPollOptions',
        'useMeetingDraft',
    ].map(
        (name) =>
            `src/features/groups/components/meetings/drafts/${name}.${name === 'useMeetingDraft' ? 'ts' : 'tsx'}`,
    ),
    'src/features/groups/components/meetings/drafts/meetingDraftValues.ts',
    'src/features/groups/components/meetings/MeetingDetailModal.tsx',
    'src/features/groups/components/meetings/MeetingArtifacts.tsx',
    'src/features/groups/components/meetings/MeetingArtifactCreator.tsx',
    'src/features/groups/components/meetings/MeetingDraftDocuments.tsx',
    'src/features/groups/components/meetings/MeetingDocumentsPanel.tsx',
    'src/features/groups/components/meetings/MeetingEditors.tsx',
    'src/features/groups/components/meetings/MeetingSettingsPanel.tsx',
]
    .map((file) => fs.readFileSync(path.join(frontendRoot, file), 'utf8'))
    .join('\n');
const meetingsController = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php',
    ),
    'utf8',
);
const meetingsService = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php',
    ),
    'utf8',
);
const meetingReadStore = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/services/class-meeting-read-store.php',
    ),
    'utf8',
);
const schedulingEditor = fs.readFileSync(
    path.join(frontendRoot, 'src/features/polls/components/SchedulingPollOptionsEditor.tsx'),
    'utf8',
);
const standalonePoll = fs.readFileSync(
    path.join(frontendRoot, 'src/features/polls/components/PollCreateModal.tsx'),
    'utf8',
);
const legacyMeetingFormExport = fs.readFileSync(
    path.join(frontendRoot, 'src/features/groups/components/meetings/MeetingFormModal.tsx'),
    'utf8',
);
const meetingCreateModal = [
    'MeetingDraftWorkspace',
    'MeetingDraftFields',
    'MeetingDraftOptions',
    'useMeetingDraft',
]
    .map((name) =>
        fs.readFileSync(
            path.join(
                frontendRoot,
                `src/features/groups/components/meetings/drafts/${name}.${name === 'useMeetingDraft' ? 'ts' : 'tsx'}`,
            ),
            'utf8',
        ),
    )
    .join('\n');
const meetingDetailModal =
    fs.readFileSync(
        path.join(frontendRoot, 'src/features/groups/components/meetings/MeetingDetailModal.tsx'),
        'utf8',
    ) +
    fs.readFileSync(
        path.join(frontendRoot, 'src/features/groups/components/meetings/MeetingEditors.tsx'),
        'utf8',
    );
const groupMeetingsPage = fs.readFileSync(
    path.join(frontendRoot, 'src/features/groups/pages/GroupMeetings.tsx'),
    'utf8',
);
const groupManageMeetings = fs.readFileSync(
    path.join(frontendRoot, 'src/features/groups/components/GroupManageMeetings.tsx'),
    'utf8',
);
const groupService = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/services/class-group-service.php',
    ),
    'utf8',
);
const pollCompletionOutbox = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/services/class-poll-completion-outbox.php',
    ),
    'utf8',
);
const meetingsCore = fs.readFileSync(
    path.join(frontendRoot, '../wp-content/plugins/iarf-network/inc/meetings-core.php'),
    'utf8',
);
const pollsService = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/services/class-polls-service.php',
    ),
    'utf8',
);
const topicAccess = fs.readFileSync(
    path.join(frontendRoot, '../wp-content/plugins/iarf-network/inc/topic-access-core.php'),
    'utf8',
);
const activityNotifications = fs.readFileSync(
    path.join(
        frontendRoot,
        '../wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php',
    ),
    'utf8',
);
const notificationCore = fs.readFileSync(
    path.join(frontendRoot, '../wp-content/plugins/iarf-network/inc/notifications/core.php'),
    'utf8',
);
const activityCard = fs.readFileSync(
    path.join(frontendRoot, 'src/shared/components/ActivityCardFactory.tsx'),
    'utf8',
);
const pollVote = fs.readFileSync(
    path.join(frontendRoot, 'src/features/polls/components/PollVote.tsx'),
    'utf8',
);
const pluginRoot = fs.readFileSync(
    path.join(frontendRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
    'utf8',
);
const routeInventory = JSON.parse(
    fs.readFileSync(
        path.join(
            frontendRoot,
            '../wp-content/plugins/iarf-network/config/route-policy-inventory.json',
        ),
        'utf8',
    ),
);

test('existing meetings open in one large tabbed workspace', () => {
    assert.match(
        meetings,
        /type MeetingWorkspaceTab = 'overview' \| 'participants' \| 'documents' \| 'scheduling' \| 'settings'/,
    );
    assert.match(meetings, /label: (?:__\()?'Participants'/);
    assert.match(meetings, /useModalDialog\([\s\S]*max-w-5xl/);
    assert.match(meetings, /role="tablist"/);
    assert.match(meetings, /label: (?:__\()?'Overview'/);
    assert.match(meetings, /label: (?:__\()?'Documents'/);
    assert.match(meetings, /label: (?:__\()?'Scheduling'/);
    assert.match(meetings, /label: (?:__\()?'Settings'/);
    assert.doesNotMatch(meetings, /onEdit=\{/);
});

test('meeting-specific participants are first-class without granting group membership', () => {
    assert.match(meetingsCore, /iarf_group_meeting_participants/);
    assert.match(meetingsCore, /UNIQUE KEY meeting_user \(meeting_id, user_id\)/);
    assert.match(meetingsController, /meetings.*participants/);
    assert.match(meetingsController, /\$args\['participant_user_ids'\] =/);
    assert.match(meetingsService, /function can_view_meeting/);
    assert.match(meetingsService, /function replace_participants/);
    assert.match(meetings, /Who receives meeting notifications\?/);
    assert.match(meetings, /Choose meeting participants/);
    assert.match(pollsService, /is_exact_linked_meeting_participant/);
    assert.match(
        pollsService,
        /\$meetings->can_view_meeting\( \$group_id, \$meeting_id, \(int\) \$user_id \)/,
    );
    assert.match(
        topicAccess,
        /\$meeting_id = \(int\) bp_activity_get_meta\( \(int\) \$root->id, 'iarf_meeting_id'/,
    );
    assert.match(
        activityNotifications,
        /iarf_meetings_get_participant_user_ids\( \$meeting_id, \$group_id \)/,
    );
    const participantPolicies = routeInventory.routes.filter(
        (entry) => entry.path.includes('/meetings/') && entry.path.endsWith('/participants'),
    );
    assert.equal(participantPolicies.length, 2);
    assert.ok(
        participantPolicies.some(
            (entry) => entry.methods.includes('GET') && entry.action === 'list',
        ),
    );
    assert.ok(
        participantPolicies.some(
            (entry) => entry.methods.includes('PUT') && entry.action === 'edit',
        ),
    );
    assert.match(meetingsController, /Replace the meeting-specific participant set/);
});

test('documents are read-only until explicit management mode', () => {
    assert.match(meetings, /Manage documents/);
    assert.match(meetings, /manageMode=\{manageDocuments\}/);
    assert.match(meetings, /manageDocuments &&[\s\S]*?<ArtifactCreator/);
    assert.match(
        meetings,
        /Management mode is on\. You can rename, classify,\s+share, add, or delete\s+meeting documents/,
    );
    assert.match(meetings, /Save document/);
});

test('existing Drive files can be linked without a copy or shortcut', () => {
    assert.match(meetings, /value="drive_link">\s*(?:\{__\()?'Link Drive file \(no copy\)'/);
    assert.match(meetings, /art\.source === 'drive_link'/);
    assert.match(meetings, /draft\.source === 'drive_link'[\s\S]*payload\.link_existing = true/);
    assert.match(
        meetings,
        /original\s+Drive\s+file[\s\S]*not\s+copied\s+or\s+added\s+to\s+the\s+meeting\s+folder/,
    );
    assert.match(meetings, /file keeps its current Drive permissions/);
});

test('meeting editing is contextual and settings own administrative operations', () => {
    assert.match(meetings, /function MeetingOverviewEditor/);
    assert.match(meetings, /function MeetingSchedulingEditor/);
    assert.match(meetings, /function MeetingSettingsEditor/);
    assert.match(meetings, /Calendar publishing/);
    assert.match(meetings, /Group feed/);
    assert.match(meetings, /Delete meeting/);
    assert.match(meetings, /sticky bottom-0/);
});

test('meeting history remains visible and paging has a dedicated query owner', () => {
    assert.match(meetings, /title=\{__\('Upcoming meetings', 'iarf-network'\)\}/);
    assert.match(meetings, /title=\{__\('Past meetings', 'iarf-network'\)\}/);
    assert.match(meetings, /useGroupMeetingPages/);
    assert.doesNotMatch(meetings, /pastLimit|pastPagination/);
    assert.match(meetings, /Load 5 more past meetings/);
    assert.doesNotMatch(meetings, /const \[scope, setScope\]/);
    assert.match(
        meetingsController,
        /'per_page' => \[ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100/,
    );
    assert.match(
        meetingsService,
        /new IARF_Meeting_Read_Store\(\) \)->page\( \$group_id, \$params \)/,
    );
    assert.match(meetingReadStore, /LIMIT %d OFFSET %d/);
});

test('meetings page supports group-managed rich introductory text', () => {
    assert.match(groupManageMeetings, /Meetings Page Introduction/);
    assert.match(groupManageMeetings, /<RichTextEditor/);
    assert.match(groupMeetingsPage, /settings\?\.meetings_intro/);
    assert.match(groupMeetingsPage, /<SafeHtml/);
    assert.match(groupService, /iarf_meetings_intro/);
});

test('meeting creation can suppress feed publication and activity notifications durably', () => {
    assert.match(meetingsCore, /publish_activity tinyint\(1\) DEFAULT 1/);
    assert.match(
        meetingsController,
        /\$args\['publish_activity'\] = \[ 'type' => 'boolean', 'default' => true/,
    );
    assert.match(
        meetingsController,
        /\$args\['send_notifications'\] = \[ 'type' => 'boolean', 'default' => true/,
    );
    assert.match(
        fs.readFileSync(
            path.join(
                frontendRoot,
                '../wp-content/plugins/iarf-network/inc/services/class-meeting-creation-service.php',
            ),
            'utf8',
        ),
        /if \( ! empty\( \$payload\['publish_activity'\] \) \)/,
    );
    assert.match(
        fs.readFileSync(
            path.join(
                frontendRoot,
                '../wp-content/plugins/iarf-network/inc/services/class-meeting-activity-publication-service.php',
            ),
            'utf8',
        ),
        /_iarf_notification_mode_requested', 'none'/,
    );
    assert.match(
        activityNotifications,
        /add_action\( 'iarf_async_group_notification'[\s\S]*iarf_notification_activity_is_suppressed\( \$activity(?:, \$occurrence_context)? \)/,
    );
    assert.match(pollCompletionOutbox, /'activity' => \$publish_activity/);
    assert.match(
        pollCompletionOutbox,
        /'notification' => \$publish_activity && ! empty\( \$options\['send_schedule_notification'\] \)/,
    );
});

test('standalone and meeting scheduling polls share pointer-paint date and per-day time editing', () => {
    assert.match(meetings, /<SchedulingPollOptionsEditor/);
    assert.match(standalonePoll, /<SchedulingPollOptionsEditor/);
    assert.match(schedulingEditor, /onPointerDown=\{\(event\) => beginPainting/);
    assert.match(schedulingEditor, /onPointerMove=\{continuePainting\}/);
    assert.match(schedulingEditor, /data-scheduling-date/);
    assert.match(schedulingEditor, /Start on a\s+selected date to erase/);
    assert.match(schedulingEditor, /Different times per day/);
    assert.match(meetings, /requireTimes/);
    assert.doesNotMatch(meetings, /PollCalendarPicker/);
    assert.doesNotMatch(meetings, /pollRangeStart/);
});

test('meeting preparation has a private saved draft and review flow', () => {
    assert.match(legacyMeetingFormExport, /const Workspace = lazy\(/);
    assert.match(legacyMeetingFormExport, /import\('\.\/drafts\/MeetingDraftWorkspace'\)/);
    assert.match(legacyMeetingFormExport, /<Workspace\s+key=/);
    assert.match(meetingCreateModal, /useModalDialog\(requestClose/);
    for (const label of [
        'Decide later',
        'Set a date and time',
        'Find a time with a poll',
        'Save draft',
        'Review and publish',
    ])
        assert.ok(meetingCreateModal.includes(label));
    assert.match(meetings, /Optional: storage and materials/);
    assert.match(meetingCreateModal, /Publication and notifications/);
    assert.match(meetingCreateModal, /if \(draft\.busy\) return/);
    assert.match(meetingCreateModal, /disabled=\{draft\.busy\}/);
    assert.match(meetingCreateModal, /overflow-y-auto min-h-0/);
    assert.match(meetingCreateModal, /previewMeetingDraft/);
    assert.match(meetingCreateModal, /publishMeetingDraft/);
    assert.doesNotMatch(meetingCreateModal, /meeting: GroupMeeting/);
});

test('an open linked poll owns all date-dependent scheduling edits', () => {
    assert.match(
        meetingDetailModal,
        /const timezoneControlledByPoll =\s*Boolean\(meeting\.scheduling_poll_id\)/,
    );
    assert.match(
        meetingDetailModal,
        /!timezoneControlledByPoll\s*\?\s*\{[\s\S]*?zoom_join_url:\s*draft\.zoom_join_url/,
    );
    assert.match(
        meetingDetailModal,
        /\{!timezoneControlledByPoll && \([\s\S]*Auto-generate a Zoom meeting/,
    );
    assert.match(
        meetingDetailModal,
        /Call a winning\s+option before changing its schedule or video-call details/,
    );
    assert.match(
        meetingDetailModal,
        /timezoneControlledByPoll\s*\?\s*\([\s\S]*?type="button"[\s\S]*?>\s*(?:\{__\()?'Close'/,
    );
});

test('meeting scheduling notifications and feed cards deep-link into the scheduling workspace', () => {
    assert.match(
        meetings,
        /const selectedWorkspaceTab = meetingRouteParts\[1\] === 'scheduling' \? 'scheduling' : 'overview'/,
    );
    assert.match(meetings, /initialTab=\{selectedWorkspaceTab\}/);
    assert.match(meetingDetailModal, /initialTab\?: MeetingWorkspaceTab/);
    assert.match(meetingDetailModal, /useState<MeetingWorkspaceTab>\(initialTab\)/);
    assert.match(activityNotifications, /\$poll_link = \$meeting_link \. '\/scheduling'/);
    assert.match(notificationCore, /\/meetings\/.*\/scheduling/);
    assert.match(activityCard, /meetings\/\$\{meetingId\}\/scheduling/);
});

test('public scheduling poll links stay public and authenticated reads avoid guest query identity', () => {
    assert.match(pluginRoot, /function iarf_network_is_public_poll_route\(\)/);
    assert.match(pluginRoot, /#\^\/network\/poll\/\[\^\/\]\+\/\[\^\/\]\+\/\?\$#/);
    assert.match(pluginRoot, /\$is_public_page = iarf_network_is_public_poll_route\(\)/);
    assert.match(pluginRoot, /! \$is_course_catalogue && ! \$is_public_page/);
    assert.match(
        pollVote,
        /const publicParticipantKey = Number\(settings\.user_id \|\| 0\) > 0 \? '' : participantKey/,
    );
    assert.match(pollVote, /getPublicSchedulerPoll\(pollSlug, pollToken, publicParticipantKey\)/);
});

test('meeting emails keep only essential meeting utilities and resources in the message body', () => {
    assert.match(activityNotifications, /\$activity->type !== 'new_group_meeting'/);
    assert.match(
        activityNotifications,
        /<strong>" \. esc_html\( __\( 'Add to calendar', 'iarf-network' \) \) \. "<\/strong>/,
    );
    assert.match(
        activityNotifications,
        /<strong>" \. esc_html\( __\( 'Meeting resources', 'iarf-network' \) \) \. "<\/strong>/,
    );
    assert.match(activityNotifications, /foreach \( \$meeting\['artifacts'\] as \$artifact \)/);
    assert.doesNotMatch(activityNotifications, />Meeting folder<\/a>/);
    assert.doesNotMatch(activityNotifications, /<strong>Quick links<\/strong>/);
    assert.doesNotMatch(activityNotifications, /<strong>Materials<\/strong>/);
    assert.match(activityNotifications, /'cta_placement' => 'bottom'/);
});

test('the shared artifact defaults are a labelled group whose toggles say which are on', () => {
    assert.match(groupManageMeetings, /id="group-manage-meetings-shared-artifacts"/);
    assert.match(
        groupManageMeetings,
        /role="group"\s+aria-labelledby="group-manage-meetings-shared-artifacts"/,
    );
    assert.match(
        groupManageMeetings,
        /aria-pressed=\{\s*draft\.default_shared_artifacts\?\.includes\(kind\) \?\? false\s*\}/,
    );
});

test('the meeting sections are a tab list: the open one is in the tab order, and the arrow keys move along the list', () => {
    assert.match(meetingDetailModal, /role="tablist"[\s\S]*?onKeyDown=\{onTabListKeyDown\}/);
    assert.match(meetingDetailModal, /tabIndex=\{activeTab === tab\.id \? 0 : -1\}/);
    assert.match(
        meetingDetailModal,
        /aria-controls=\{activeTab === tab\.id \? panelId\(tab\.id\) : undefined\}/,
    );
});
