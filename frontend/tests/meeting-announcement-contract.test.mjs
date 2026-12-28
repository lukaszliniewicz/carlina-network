import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const core = read('../wp-content/plugins/iarf-network/inc/meetings-core.php');
const controller = read('../wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php');
const meetingsService =
    read('../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php') +
    read(
        '../wp-content/plugins/iarf-network/inc/services/class-meeting-activity-publication-service.php',
    ) +
    read('../wp-content/plugins/iarf-network/inc/services/class-meeting-creation-service.php');
const pollsService = read(
    '../wp-content/plugins/iarf-network/inc/services/class-polls-service.php',
);
const delivery = read('../wp-content/plugins/iarf-network/inc/notifications/delivery.php');
const handler = read('../wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php');
const emails = read('../wp-content/plugins/iarf-network/inc/notifications/emails.php');
const meetingsApi = read('src/api/meetings.ts');
const pollsApi = read('src/api/polls.ts');
const createDraft = read('src/features/groups/components/meetings/drafts/meetingDraftValues.ts');
const form = ['MeetingDraftWorkspace', 'MeetingDraftFields', 'MeetingDraftOptions']
    .map((name) => read(`src/features/groups/components/meetings/drafts/${name}.tsx`))
    .join('\n');
const detail = [
    read('src/features/groups/components/meetings/MeetingDetailModal.tsx'),
    read('src/features/groups/components/meetings/MeetingEditors.tsx'),
    read('src/features/groups/components/meetings/MeetingSettingsPanel.tsx'),
    read('src/features/groups/components/meetings/useMeetingWorkspaceCommands.ts'),
].join('\n');
const pollVote = read('src/features/polls/components/PollVote.tsx');
const activityCard = read('src/shared/components/ActivityCardFactory.tsx');

test('announcement is a separate bounded meeting field across schema, API, and activity cards', () => {
    assert.match(core, /IARF_GROUP_MEETINGS_DB_VERSION = '1\.1\.10'/);
    assert.match(core, /announcement longtext/);
    assert.match(core, /IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH = 5000/);
    assert.match(controller, /'announcement' => \[ 'type' => 'string', 'maxLength' => 5000/);
    assert.match(meetingsApi, /announcement\?: string/);
    assert.match(
        meetingsService,
        /'announcement' => IARF_Meeting_Publication_Plan::post_text\( \$payload \)/,
    );
    assert.match(meetingsService, /'content' => \$meeting->announcement \?\? ''/);
    assert.match(meetingsService, /\$activity->content = \$meeting->announcement \?\? ''/);
    assert.match(activityCard, /const announcementHtml = meeting\.announcement \|\| ''/);
    assert.match(activityCard, /announcementHtml && \([\s\S]*html=\{announcementHtml\}/);
    assert.match(activityCard, /const descriptionHtml = meeting\.description \|\| ''/);
});

test('create, edit, and call-date interfaces keep post text distinct from factual description', () => {
    assert.match(createDraft, /MeetingEditorValues = MeetingDraftPayload/);
    assert.match(createDraft, /announcement: '',/);
    assert.match(read('src/api/meetings.ts'), /announcement\?: string/);
    assert.match(form, /<MeetingPostEditor\s/);
    assert.match(
        read('src/features/groups/components/meetings/MeetingPostEditor.tsx'),
        />\s*(?:\{__\()?'Post text'/,
    );
    assert.match(form, />\s*(?:\{__\()?'Description'/);
    assert.match(detail, /announcement: meeting\.announcement \|\| ''/);
    assert.match(detail, /<MeetingPostEditor\s/);
    assert.match(pollsApi, /announcement\?: string/);
    assert.match(pollVote, /'The meeting date and time have been confirmed\.',\s*'iarf-network',/);
    assert.match(pollVote, /Post text for this update/);
    assert.match(pollsService, /array_key_exists\( 'announcement', \$options \)/);
    assert.match(pollsService, /meeting_options = array_merge\( \(array\) \$options/);
    assert.match(meetingsService, /array_key_exists\( 'announcement', \$options \)/);
});

test('call-date post text preserves an existing announcement unless the organizer supplies one', () => {
    assert.match(pollVote, /announcement: '',/);
    assert.match(pollVote, /Leave this blank to keep the linked\s+meeting/);
    assert.match(
        pollVote,
        /placeholder=\{__\(\s*'The meeting date and time have been confirmed\.',\s*'iarf-network',\s*\)\}/,
    );
    assert.match(pollVote, /maxLength=\{5000\}/);
    assert.match(
        pollVote,
        /const buildCallDateOptions = \(\{[\s\S]*?\.\.\.\(announcement\.trim\(\) \? \{ announcement \} : \{\}\),[\s\S]*?\}\);/,
    );
    assert.match(
        pollVote,
        /buildCallDateOptions\(\{\s*generateZoom,\s*sendScheduleNotification,\s*announcement,\s*notificationSubject,\s*\}\)/,
    );
    assert.doesNotMatch(pollVote, /announcement: scheduledAnnouncementSuggestion/);
});

test('scheduled and republish emails preserve a sanitized snapshot and keep meeting CTAs below content', () => {
    assert.match(
        delivery,
        /function iarf_meeting_schedule_delivery_identity\( \$meeting_id, \$start_at, \$announcement = null, \$occurrence_key = '' \)/,
    );
    assert.match(delivery, /'meeting_schedule', 'v2'/);
    assert.match(delivery, /hash\( 'sha256', \$announcement_snapshot \)/);
    assert.match(delivery, /\$identity\['announcement_snapshot'\] = \$announcement_snapshot/);
    assert.match(
        delivery,
        /function iarf_meeting_republish_delivery_identity\( \$meeting_id, \$occurrence_key, \$announcement = null \)/,
    );
    assert.match(handler, /IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION = 3/);
    assert.match(handler, /\$meeting_announcement_snapshot/);
    assert.match(handler, /\$announcement_block/);
    assert.match(handler, /'cta_placement' => 'bottom'/);
    assert.match(
        handler,
        /\$email_display_title = __\( 'Choose a meeting time', 'iarf-network' \)/,
    );
    assert.match(handler, /\$email_display_title = __\( 'Meeting scheduled', 'iarf-network' \)/);
    assert.match(handler, /\$email_header_label = __\( 'Meeting', 'iarf-network' \)/);
    assert.match(
        handler,
        /<strong>\" \. esc_html\( __\( 'Meeting resources', 'iarf-network' \) \) \. \"<\/strong>/,
    );
    assert.match(emails, /function iarf_build_html_email_cta_row/);
    assert.match(emails, /\$cta_placement = 'bottom'/);
    assert.match(
        emails,
        /'after_title'\s*=> 'after_title' === \$cta_placement \? \$cta_html \. \$reply_html : ''/,
    );
});
