import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    artifactEditorValues,
    artifactPayload,
} from '../src/features/groups/components/meetings/drafts/meetingDraftValues.ts';
import type { MeetingArtifactCreateInput } from '../src/api/meetings.ts';

// A material saved over MCP keeps its Google type and origin when the editor rebuilds it, so that a
// moderator who adds another material does not turn a Google Sheet into a document.

test('a Google Sheet requested over MCP stays a sheet when the editor sends the materials again', () => {
    const saved: MeetingArtifactCreateInput[] = [
        {
            kind: 'agenda',
            title: 'Budget sheet',
            provider: 'gdrive',
            create_google_file: true,
            google_type: 'sheet',
            origin: 'mcp',
            shared_with_calendar: false,
        },
        { kind: 'other', title: 'Minutes', provider: 'gdrive', link_existing: true },
    ];
    const sent = artifactPayload(artifactEditorValues(saved));
    assert.equal(sent[0].google_type, 'sheet');
    assert.equal(sent[0].origin, 'mcp');
    assert.equal(sent[0].create_google_file, true);
    assert.equal(sent[1].google_type, undefined, 'a linked file has no Google type');
    assert.equal(sent[1].link_existing, true);
});

test('a material that is no longer a new Google file does not keep the Google type', () => {
    const edited = artifactEditorValues([
        {
            kind: 'agenda',
            title: 'Budget sheet',
            provider: 'gdrive',
            create_google_file: true,
            google_type: 'sheet',
        },
    ]);
    edited[0].source = 'drive_link';
    const sent = artifactPayload(edited);
    assert.equal(sent[0].google_type, undefined);
    assert.equal(sent[0].link_existing, true);
});
