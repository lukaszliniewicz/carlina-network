import assert from 'node:assert/strict';
import test from 'node:test';
import { getGuideUrl } from '../src/shared/navigation/guideUrl.ts';

const origin = 'https://iarf.test';

test('the guide link uses the address PHP supplies, in the reader language', () => {
    assert.equal(
        getGuideUrl('https://iarf.test/pl/network-guide/', origin),
        'https://iarf.test/pl/network-guide/',
    );
    assert.equal(getGuideUrl('/network-guide/', origin), 'https://iarf.test/network-guide/');
});

test('without a guide, or with an unsafe address, there is no link', () => {
    assert.equal(getGuideUrl('', origin), '');
    assert.equal(getGuideUrl(null, origin), '');
    assert.equal(getGuideUrl('javascript:alert(1)', origin), '');
});
