import type { SchedulerPoll } from '../../src/api/polls.ts';

export const schedulingPollFixture: SchedulerPoll = {
    id: 90,
    poll_id: 90,
    meeting_id: 72,
    bp_group_id: 9,
    title: 'Schedule the next garden meeting (Nov–Dec 2026)',
    description:
        'Please tick every date that suits you. Each option begins at 12:30 UTC and lasts 90 minutes.',
    status: 'open',
    timezone: 'UTC',
    settings: {
        require_login: true,
        allow_vote_editing: true,
        timezone: 'UTC',
        duration_minutes: 90,
    },
    poll_options: Array.from({ length: 13 }, (_, index) => {
        const day = new Date(Date.UTC(2026, 10, 23 + index)).toISOString().slice(0, 10);
        return {
            value: `${day} 12:30`,
            label: `${day} 12:30`,
            start_at: `${day}T12:30:00Z`,
            timezone: 'UTC',
            date_only: false,
        };
    }),
    options_revision: '1'.repeat(64),
    responses: [],
    current_user_response: null,
    response_count: 5,
};
schedulingPollFixture.responses = [
    'Alex Martin',
    'Robin Taylor',
    'Sam Morgan',
    'Jamie Lee',
    'Charlie Brown',
].map((name, index) => ({
    response_id: index + 1,
    participant_name: name,
    selected_options: schedulingPollFixture.poll_options
        .filter((_, dateIndex) => (dateIndex + index) % 3 !== 0)
        .map((option) => (typeof option === 'string' ? option : option.value)),
}));

export const calledPollFixture: SchedulerPoll = {
    ...schedulingPollFixture,
    id: 91,
    poll_id: 91,
    status: 'called',
    selected_option: '2026-11-25 12:30',
    selected_start_at: '2026-11-25T12:30:00Z',
    completion: {
        status: 'processing',
        effects: [{ effect: 'zoom', requested: true, status: 'queued', attempts: 0 }],
    },
};

export const attentionPollFixture: SchedulerPoll = {
    ...calledPollFixture,
    id: 92,
    poll_id: 92,
    completion: {
        status: 'needs_attention',
        effects: [
            {
                effect: 'zoom',
                requested: true,
                status: 'retryable',
                attempts: 1,
                retry_eligible: true,
            },
            { effect: 'activity', requested: true, status: 'succeeded', attempts: 1 },
            { effect: 'calendar', requested: true, status: 'running', attempts: 1 },
            {
                effect: 'notification',
                requested: true,
                status: 'dead_letter',
                attempts: 1,
                retry_eligible: true,
            },
        ],
    },
};

export const completedPollFixture: SchedulerPoll = {
    ...calledPollFixture,
    id: 93,
    poll_id: 93,
    completion: {
        status: 'completed',
        effects: [
            { effect: 'zoom', requested: true, status: 'succeeded', attempts: 1 },
            { effect: 'activity', requested: true, status: 'succeeded', attempts: 1 },
            { effect: 'calendar', requested: false, status: 'cancelled', attempts: 0 },
            { effect: 'notification', requested: true, status: 'succeeded', attempts: 1 },
        ],
    },
};

export const notRequestedPollFixture: SchedulerPoll = {
    ...calledPollFixture,
    id: 94,
    poll_id: 94,
    completion: { status: 'not_requested', effects: [] },
};
