import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const readSource = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');

const schedulingPollEditor = readSource(
    '../src/features/polls/components/SchedulingPollOptionsEditor.tsx',
);
const meetingForm = readSource(
    '../src/features/groups/components/meetings/drafts/MeetingDraftFields.tsx',
);
const meetingDetail = readSource('../src/features/groups/components/meetings/MeetingEditors.tsx');

test('all scheduling write surfaces use the shared strict timezone combobox', () => {
    for (const source of [schedulingPollEditor, meetingForm, meetingDetail]) {
        assert.match(source, /TimezoneCombobox/);
        assert.doesNotMatch(source, /getTimezones/);
    }
    assert.match(schedulingPollEditor, /onChange=\{onTimezoneChange\}/);
    assert.match(meetingForm, /value=\{v\.timezone\}[\s\S]+onChange=\{\(timezone\)/);
    assert.match(
        meetingDetail,
        /value=\{draft\.timezone\}[\s\S]+disabled=\{timezoneControlledByPoll\}/,
    );
});

test('an open meeting-owned poll prevents timezone and duration drift', () => {
    assert.match(
        meetingDetail,
        /Boolean\(meeting\.scheduling_poll_id\)[\s\S]+meeting\.status === 'polling'/,
    );
    assert.match(
        meetingDetail,
        /\.\.\.\(!timezoneControlledByPoll\s*\?\s*\{[\s\S]+?timezone:\s*draft\.timezone,[\s\S]+?duration_minutes:/,
    );
    assert.match(
        meetingDetail,
        /disabled=\{timezoneControlledByPoll\}[\s\S]+open scheduling poll owns the timezone and duration/,
    );
});
