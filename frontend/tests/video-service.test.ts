import assert from 'node:assert/strict';
import { test } from 'node:test';
import { videoServiceName } from '../src/shared/utils/videoService.ts';

// A meeting's link is named for the service it points to. A host that is only like one of them has no name.
test('a link is named for the service its host belongs to', () => {
    assert.equal(videoServiceName('https://us02web.zoom.us/j/123456789'), 'Zoom');
    assert.equal(videoServiceName('https://zoom.us/j/1'), 'Zoom');
    assert.equal(videoServiceName('https://meet.google.com/abc-defg-hij'), 'Google Meet');
    assert.equal(
        videoServiceName('https://teams.microsoft.com/l/meetup-join/19%3ameeting'),
        'Teams',
    );
    assert.equal(videoServiceName('https://teams.live.com/meet/9'), 'Teams');
    assert.equal(videoServiceName('https://meet.jit.si/room'), 'Jitsi');
    assert.equal(videoServiceName('https://example.webex.com/meet/room'), 'Webex');
});

test('a link to any other host, or to a host that only looks like a service, has no name', () => {
    assert.equal(videoServiceName('https://video.example.org/room'), '');
    assert.equal(videoServiceName('https://zoom.us.example.org/j/1'), '');
    assert.equal(videoServiceName('https://notzoom.us/j/1'), '');
});

test('text that is not an address has no name', () => {
    assert.equal(videoServiceName('zoom.us/j/1'), '');
    assert.equal(videoServiceName(''), '');
});
