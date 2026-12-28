import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const api = read('src/api/meetings.ts');
const modal = [
    read('src/features/groups/components/meetings/MeetingDetailModal.tsx'),
    read('src/features/groups/components/meetings/MeetingEditors.tsx'),
    read('src/features/groups/components/meetings/MeetingSettingsPanel.tsx'),
    read('src/features/groups/components/meetings/useMeetingWorkspaceCommands.ts'),
].join('\n');
const controller = read('../wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php');
const pollsController = read(
    '../wp-content/plugins/iarf-network/inc/api/class-polls-controller.php',
);
const mcpServer = read('../wp-content/plugins/iarf-network/inc/class-mcp-server.php');
const service = read('../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php');
const delivery = read('../wp-content/plugins/iarf-network/inc/notifications/delivery.php');
const handler = read('../wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php');

test('Republish + email creates one browser occurrence key in mutation variables', () => {
    assert.match(
        api,
        /interface RepublishGroupMeetingActivityInput[\s\S]*notification_occurrence_key\?: string/,
    );
    assert.match(api, /function createMeetingRepublishNotificationOccurrenceKey\(\): string/);
    assert.match(api, /globalThis\.crypto\?\.randomUUID/);
    assert.match(api, /globalThis\.crypto\?\.getRandomValues/);
    assert.match(
        modal,
        /case 'republish':[\s\S]*republishGroupMeetingActivity\(groupId, meetingId, command\.payload\)/,
    );
    assert.match(
        modal,
        /send_email_notifications: true,[\s\S]*?notification_occurrence_key:\s*createMeetingRepublishNotificationOccurrenceKey\(\),[\s\S]*?\.\.\.\(republishSubject\.trim\(\)/,
    );
    assert.match(modal, /send_email_notifications: false/);
});

test('Republish email API validates and queues a meeting-bound republish occurrence', () => {
    assert.match(
        controller,
        /'notification_occurrence_key' => \[ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128/,
    );
    assert.match(delivery, /function iarf_meeting_republish_delivery_identity/);
    assert.match(delivery, /'source_type'\s*=> 'meeting_republish'/);
    assert.match(delivery, /function iarf_resolve_meeting_notification_occurrence_identity/);
    assert.match(service, /iarf_normalize_meeting_republish_occurrence_key/);
    assert.match(service, /wp_generate_uuid4\(\)/);
    assert.match(
        service,
        /\$this->dispatch_meeting_activity_notification\( \$activity_id, \$republish_occurrence_context \)/,
    );
    assert.match(handler, /'meeting_republish' === \$meeting_notification_occurrence_kind/);
    assert.match(handler, /Meeting reminder:/);
    assert.match(handler, /\$email_display_title = __\( 'Meeting reminder', 'iarf-network' \)/);
    assert.match(modal, /reminder email requested/);
    assert.match(
        handler,
        /iarf_notification_deliver_once\( \$delivery_source_type, \$delivery_source_id, \$recipient_id, 'email'/,
    );
});

test('MCP call-date contract keeps announcement and notification side effects in one explicit workflow', () => {
    assert.match(pollsController, /'option_value' => \[[\s\S]*'required' => true/);
    assert.match(pollsController, /'generate_zoom' => \[[\s\S]*'type' => 'boolean'/);
    assert.match(
        pollsController,
        /'send_schedule_notification' => \[[\s\S]*omission means no schedule notification/,
    );
    assert.match(
        pollsController,
        /'announcement' => \[[\s\S]*save on the linked meeting before its scheduled activity and notification payloads are produced/,
    );
    assert.match(
        pollsController,
        /'workflow' => 'Read the poll first; POST option_value plus announcement\/generate_zoom\/send_schedule_notification in this single call; then inspect completion\.effects/,
    );
    assert.match(
        mcpServer,
        /POST `\/iarf-polls\/v1\/polls\/\{poll_id\}\/call-date` once with the exact `option_value`/,
    );
    assert.match(
        mcpServer,
        /Read the returned `completion\.effects` to verify requested follow-ups/,
    );
    assert.match(
        mcpServer,
        /Republishing `\/activity` with `send_email_notifications: true` is a separate reminder occurrence/,
    );
});

test('deliberate meeting occurrences allow a fresh in-app notification without weakening ledger idempotency', () => {
    assert.match(
        handler,
        /\$allow_occurrence_duplicate = in_array\([\s\S]*'meeting_schedule'[\s\S]*'meeting_republish'[\s\S]*true[\s\S]*\);/,
    );
    assert.match(handler, /'allow_duplicate'\s*=> \$allow_occurrence_duplicate/);
    assert.match(
        handler,
        /iarf_notification_deliver_once\( \$delivery_source_type, \$delivery_source_id, \$recipient_id, 'in_app'/,
    );
});
