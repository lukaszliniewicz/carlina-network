import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');

test('the sidebar warms group avatars on opening and before the groups panel', () => {
    const frame = read('src/shared/components/sidebar/SidebarFrame.tsx');
    assert.match(frame, /useSidebarGroups/);
    assert.match(frame, /onFocusCapture=\{refreshGroups\}/);
    assert.match(frame, /if \(next === 'groups'\) refreshGroups\(\)/);
    const groups = read('src/shared/hooks/useSidebarGroups.ts');
    assert.match(groups, /shellRestGet<T\[\]>\('iarf\/v1\/sidebar\/groups'\)/);
    assert.match(groups, /if \(mobileOpen\) refreshGroups\(\)/);
});

test('group and shared avatars replace failed images with accessible, stable fallbacks', () => {
    const avatar = read('src/shared/components/Avatar.tsx');
    const groupAvatar = read('src/shared/components/GroupAvatar.tsx');
    const panel = read('src/shared/components/sidebar/GroupsPanel.tsx');

    assert.match(avatar, /withFailedAvatarUrl\(current, source\)/);
    assert.match(avatar, /role="img"[\s\S]*aria-label=\{imageAlt\}/);
    assert.match(groupAvatar, /shouldRenderAvatarImage\(source, failedUrls\)/);
    assert.match(
        groupAvatar,
        /onError=\{\(\) => setFailedUrls\(\(current\) => withFailedAvatarUrl\(current, source\)\)\}/,
    );
    assert.match(groupAvatar, /aria-hidden=\{alt === '' \? true : undefined\}/);
    assert.match(panel, /<GroupAvatar[\s\S]*fallbackClassName=/);
});
