import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const api = read('src/api/polls.ts');
const vote = read('src/features/polls/components/PollVote.tsx');
const followUp = read('src/features/polls/components/SchedulingPollFollowUp.tsx');
const pollService = read('../wp-content/plugins/iarf-network/inc/services/class-polls-service.php');
const outbox = read(
    '../wp-content/plugins/iarf-network/inc/services/class-poll-completion-outbox.php',
);
const pollCore = read('../wp-content/plugins/iarf-network/inc/polls-core.php');
const controller = read('../wp-content/plugins/iarf-network/inc/api/class-polls-controller.php');

test('called scheduling polls expose durable per-effect follow-up state', () => {
    assert.match(
        api,
        /SchedulerPollCompletionEffectStatus =\s*'queued' \| 'running' \| 'succeeded' \| 'retryable' \| 'dead_letter' \| 'cancelled'/,
    );
    assert.match(api, /completion\?: SchedulerPollCompletion/);
    assert.match(api, /retrySchedulerPollCompletion/);
    assert.match(vote, /SchedulingPollFollowUp/);
    assert.match(followUp, /Meeting follow-up/);
    assert.match(followUp, /Retry follow-up actions/);
});

test('calling a date persists intent before commit and never runs providers in the request', () => {
    assert.match(pollService, /IARF_Poll_Completion_Outbox::enqueue_call_intents/);
    assert.match(pollService, /'COMMIT'/);
    assert.match(pollService, /IARF_Poll_Completion_Outbox::wake_poll/);
    assert.doesNotMatch(
        pollService,
        /\$meetings->complete_scheduled_from_poll\( \(int\) \$poll->meeting_id, \$options \)/,
    );
    assert.match(pollCore, /UNIQUE KEY call_effect/);
    assert.match(outbox, /ON DUPLICATE KEY UPDATE id = id/);
    assert.match(outbox, /RETRY_DELAYS = \[ 30, 120, 600, 1800, 7200 \]/);
    assert.match(outbox, /worker_lease_expired/);
});

test('retry is object-authorized and only resets eligible requested effects', () => {
    assert.match(controller, /\/completion\/retry/);
    assert.match(controller, /can_retry_scheduler_poll_completion/);
    assert.match(
        pollService,
        /can_retry_scheduler_poll_completion\( \(int\) \$poll->poll_id, \(int\) \$user_id \)/,
    );
    assert.match(pollService, /can_manage_calendar_source/);
    assert.match(outbox, /state, \[ 'retryable', 'dead_letter' \]/);
    assert.match(outbox, /empty\( \$row->requested \)/);
    assert.match(outbox, /lease_token/);
});
