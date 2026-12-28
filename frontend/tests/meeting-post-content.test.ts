import assert from 'node:assert/strict';
import test from 'node:test';
import {
    meetingPostEditorValue,
    meetingPostIsValid,
} from '../src/features/groups/components/meetings/meetingPostContent.ts';

test('opening a legacy plain-text post preserves lines and escapes literal markup', () => {
    assert.equal(
        meetingPostEditorValue('Hello & welcome\r\n2 < 3\nSee you'),
        '<p>Hello &amp; welcome<br>2 &lt; 3<br>See you</p>',
    );
    const html = '<p><strong>Agenda</strong></p><ul><li>First item</li></ul>';
    assert.equal(meetingPostEditorValue(html), html);
    assert.equal(meetingPostEditorValue(''), '');
});

test('the existing server limit includes markup and counts Unicode characters', () => {
    assert.equal(meetingPostIsValid('😀'.repeat(5000)), true);
    assert.equal(meetingPostIsValid('😀'.repeat(5001)), false);
    assert.equal(meetingPostIsValid('<p>' + 'a'.repeat(4993) + '</p>'), true);
    assert.equal(meetingPostIsValid('<p>' + 'a'.repeat(4994) + '</p>'), false);
});
