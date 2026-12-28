import test from 'node:test';
import assert from 'node:assert/strict';
import { createPictureChoices } from '../src/features/groups/utils/eventPicture.ts';

test('the newest picture choice is the only one current, so an earlier upload cannot overwrite it', () => {
    const choices = createPictureChoices();
    const firstUpload = choices.begin();
    const secondUpload = choices.begin();

    assert.equal(choices.isLatest(firstUpload), false);
    assert.equal(choices.isLatest(secondUpload), true);
});

test('a library pick or a removal makes an upload that is still running stale', () => {
    const choices = createPictureChoices();
    const upload = choices.begin();
    choices.begin();

    assert.equal(choices.isLatest(upload), false);
});

test('a choice stays current until a later one begins', () => {
    const choices = createPictureChoices();
    const token = choices.begin();
    assert.equal(choices.isLatest(token), true);

    choices.begin();
    assert.equal(choices.isLatest(token), false);
});
