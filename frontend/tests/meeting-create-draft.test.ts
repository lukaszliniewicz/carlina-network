import test from 'node:test';
import assert from 'node:assert/strict';
import {
    emptyMeetingEditor,
    artifactPayload,
    artifactEditorValues,
} from '../src/features/groups/components/meetings/drafts/meetingDraftValues.ts';
import {
    editorValues,
    savedOptions,
} from '../src/features/groups/components/meetings/drafts/meetingDraftPollValues.ts';

test('empty preparation permits undecided dates and keeps publication intent', () => {
    const draft = emptyMeetingEditor();
    assert.equal(draft.schedule_mode, 'undecided');
    assert.equal(draft.start_at, null);
    assert.equal(draft.notification_audience, 'group');
    assert.deepEqual(draft.participant_user_ids, []);
    assert.equal(draft.notification_subject, '');
    assert.equal(draft.publish_activity, true);
});
test('document creation and linking remain intents across a saved draft', () => {
    const intents = artifactPayload([
        { kind: 'agenda', title: 'Agenda', source: 'google_doc', gdrive_file_id: '', url: '' },
        {
            kind: 'other',
            title: 'Original',
            source: 'drive_link',
            gdrive_file_id: 'existing-id',
            url: '',
        },
        {
            kind: 'other',
            title: 'Web',
            source: 'external',
            gdrive_file_id: '',
            url: 'https://example.invalid/doc',
        },
    ]);
    assert.equal(intents[0].create_google_file, true);
    assert.equal(intents[1].link_existing, true);
    assert.equal(intents[2].provider, 'external');
    assert.deepEqual(artifactPayload(artifactEditorValues(intents)), intents);
    const privateMaterial = [
        {
            kind: 'agenda' as const,
            title: 'Draft agenda',
            provider: 'gdrive' as const,
            gdrive_file_id: 'created-doc',
            link_existing: true,
            shared_with_calendar: false,
        },
    ];
    assert.equal(
        artifactPayload(artifactEditorValues(privateMaterial))[0].shared_with_calendar,
        false,
    );
});
test('poll round trip preserves times, partial dates and invalid tokens', () => {
    for (const options of [
        ['2027-01-02 10:00', '2027-01-02 14:00', '2027-01-03 10:00', '2027-01-03 14:00'],
        ['2027-01-02'],
        ['2027-01-02 10:00', '2027-01-02 wrong', '2027-01-03'],
    ])
        assert.deepEqual(savedOptions(editorValues(options)).sort(), options.sort());
});
