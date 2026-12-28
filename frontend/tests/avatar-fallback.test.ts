import assert from 'node:assert/strict';
import test from 'node:test';
import {
    hasUploadedAvatar,
    normalizeAvatarUrl,
    shouldRenderAvatarImage,
    withFailedAvatarUrl,
} from '../src/shared/components/avatarFallback.ts';

test('only a photo the member uploaded is offered for removal', () => {
    assert.equal(
        hasUploadedAvatar({
            id: 7,
            avatar: 'https://example.test/wp-content/uploads/avatars/7/avatar-bpfull.jpg?1',
        }),
        true,
    );
    assert.equal(
        hasUploadedAvatar({
            id: 7,
            avatar: 'https://example.test/wp-content/uploads/avatars/70/avatar-bpfull.jpg',
        }),
        false,
    );
    assert.equal(
        hasUploadedAvatar({
            id: 7,
            avatar: 'https://example.test/wp-content/plugins/buddypress/mystery-man.jpg',
        }),
        false,
    );
    assert.equal(hasUploadedAvatar({ id: 7 }), false);
});

test('failed avatar URLs switch immediately to a fallback without retrying the same source', () => {
    const source = normalizeAvatarUrl(' https://example.test/avatar.webp ');
    const failed = withFailedAvatarUrl(new Set(), source);

    assert.equal(shouldRenderAvatarImage(source, failed), false);
    assert.equal(shouldRenderAvatarImage(source, withFailedAvatarUrl(failed, source)), false);
});

test('a fresh avatar URL can render after a previous URL failed', () => {
    const failed = withFailedAvatarUrl(new Set(), 'https://example.test/expired.webp');

    assert.equal(shouldRenderAvatarImage('https://example.test/fresh.webp', failed), true);
    assert.equal(normalizeAvatarUrl('   '), '');
});
