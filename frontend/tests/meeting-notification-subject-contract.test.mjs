import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const core = read('../wp-content/plugins/iarf-network/inc/meetings-core.php');
const meetingsController = read(
    '../wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php',
);
const pollsController = read(
    '../wp-content/plugins/iarf-network/inc/api/class-polls-controller.php',
);
const facadeService = read(
    '../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php',
);
const pollsService = read(
    '../wp-content/plugins/iarf-network/inc/services/class-polls-service.php',
);
const meetingsService =
    facadeService +
    read(
        '../wp-content/plugins/iarf-network/inc/services/class-meeting-activity-publication-service.php',
    );
const outbox = read(
    '../wp-content/plugins/iarf-network/inc/services/class-poll-completion-outbox.php',
);
const delivery = read('../wp-content/plugins/iarf-network/inc/notifications/delivery.php');
const handler = read('../wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php');
const mcpServer = read('../wp-content/plugins/iarf-network/inc/class-mcp-server.php');
const meetingsApi = read('src/api/meetings.ts');
const pollsApi = read('src/api/polls.ts');
const createDraft = read('src/features/groups/components/meetings/drafts/meetingDraftValues.ts');
const form = read('src/features/groups/components/meetings/drafts/MeetingDraftOptions.tsx');
const detail = [
    read('src/features/groups/components/meetings/MeetingDetailModal.tsx'),
    read('src/features/groups/components/meetings/MeetingEditors.tsx'),
    read('src/features/groups/components/meetings/MeetingSettingsPanel.tsx'),
    read('src/features/groups/components/meetings/useMeetingWorkspaceCommands.ts'),
].join('\n');
const pollVote = read('src/features/polls/components/PollVote.tsx');
const pollCreate = read('src/features/polls/components/PollCreateModal.tsx');

test('meeting email subjects share the 160-character plain-text contract', () => {
    assert.match(core, /IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH = 160/);
    assert.match(core, /function iarf_normalize_meeting_notification_subject\( \$subject \)/);
    assert.match(core, /invalid_notification_subject/);
    assert.match(core, /notification_subject_too_long/);
    assert.match(
        meetingsController,
        /'notification_subject' => \[ 'type' => 'string', 'maxLength' => 160/,
    );
    assert.match(pollsController, /'notification_subject' => \[/);
    assert.match(pollsController, /IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH/);
});

test('meeting subjects travel immutably with the queued occurrence and are never persisted', () => {
    assert.match(
        delivery,
        /function iarf_meeting_occurrence_notification_subject\( \$occurrence_context \)/,
    );
    assert.match(
        delivery,
        /function iarf_notification_meeting_email_subject\( \$occurrence_context, \$activity_id, \$fallback \)/,
    );
    assert.match(
        delivery,
        /function iarf_meeting_occurrence_identity_with_subject\( \$identity, \$occurrence_context \)/,
    );
    assert.match(meetingsService, /'occurrence_kind' => 'meeting_publish'/);
    assert.match(
        meetingsService,
        /\$occurrence_context\['notification_subject'\] = \$notification_subject/,
    );
    assert.match(
        meetingsService,
        /\$republish_occurrence_context\['notification_subject'\] = \$notification_subject/,
    );
    assert.doesNotMatch(meetingsService, /iarf_notification_subject', \$notification_subject/);
    assert.match(
        outbox,
        /'notification_subject' => \( isset\( \$options\['notification_subject'\] \)/,
    );
    assert.match(
        pollsService,
        /iarf_normalize_meeting_notification_subject\( \$options\['notification_subject'\] \)/,
    );
    assert.match(
        pollsService,
        /\$republish_params\['notification_subject'\] = \$reschedule_notification_subject/,
    );
});

test('meeting subject overrides only the email inbox subject, never push titles or body headings', () => {
    assert.match(handler, /'meeting_publish' === \$context_kind/);
    assert.match(handler, /'source_type' => 'activity',/);
    assert.match(
        handler,
        /iarf_notification_meeting_email_subject\(\s*\$notification_identity \?\? \$occurrence_context,/,
    );
    assert.match(handler, /\$email_subject = \$meeting_occurrence_email_subject/);
    assert.doesNotMatch(handler, /\$email_display_title = \$meeting_occurrence_email_subject/);
    assert.doesNotMatch(handler, /\$push_title_override = \$meeting_occurrence_email_subject/);
    assert.match(handler, /\$push_title_override = __\( 'Meeting scheduled', 'iarf-network' \)/);
    assert.match(handler, /\$email_display_title = __\( 'Meeting scheduled', 'iarf-network' \)/);
});

test('meeting composers offer an optional per-send subject and omit it when blank', () => {
    assert.match(meetingsApi, /notification_subject\?: string/);
    assert.match(pollsApi, /notification_subject\?: string/);
    assert.match(meetingsApi, /notification_subject\?: string/);
    assert.match(createDraft, /notification_subject: '',/);
    assert.match(form, /Optional email subject/);
    assert.match(form, /maxLength=\{160\}/);
    assert.match(detail, /meeting-republish-subject-help/);
    assert.match(detail, /email subject only for “Republish and email”/);
    assert.match(detail, /scheduling update only/);
    assert.match(detail, /notification_subject: draft\.notification_subject\.trim\(\)/);
    assert.match(pollVote, /notificationSubject: string/);
    assert.match(pollVote, /notificationSubject: '',/);
    assert.match(
        pollVote,
        /sendScheduleNotification && notificationSubject\.trim\(\)\s*\?\s*\{\s*notification_subject: notificationSubject\.trim\(\)\s*\}\s*:\s*\{\}/,
    );
    assert.match(pollVote, /Email subject for this update \(optional\)/);
    assert.match(pollCreate, /notification_subject: string/);
    assert.match(
        pollCreate,
        /data\.notification_subject\.trim\(\)\s*\?\s*\{\s*notification_subject: data\.notification_subject\.trim\(\)\s*\}\s*:\s*\{\}/,
    );
    assert.match(mcpServer, /An optional per-send `notification_subject` plain-text override/);
});
