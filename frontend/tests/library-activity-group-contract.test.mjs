import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

test('main and member feeds render daily per-user Library groups', () => {
    const mainFeed = read('src/features/activity/pages/ActivityFeed.tsx');
    const memberFeed = read('src/features/directory/components/member-tabs/MemberActivity.tsx');
    const activityItem = read('src/features/activity/components/ActivityItem.tsx');

    for (const surface of [mainFeed, memberFeed]) {
        assert.match(surface, /groupDailyLibraryActivities/);
        assert.match(
            surface,
            /libraryActivityGroup=\{\s*group\.isLibraryGroup\s*\? group\.activities\s*:\s*undefined\s*\}/,
        );
    }
    assert.match(activityItem, /libraryActivityCount=\{libraryActivityGroup\.length\}/);
    assert.match(activityItem, /libraryActivityGroup=\{libraryActivityGroup\}/);
});

test('the Library group keeps the newest item prominent and older items in an accessible scroll region', () => {
    const content = read('src/features/activity/components/ActivityContent.tsx');
    const list = read('src/features/activity/components/LibraryActivityGroupList.tsx');
    const header = read('src/features/activity/components/ActivityHeader.tsx');
    const styles = read('src/index.css');

    assert.match(content, /Latest addition/);
    assert.match(content, /activities=\{libraryActivityGroup\.slice\(1\)\}/);
    assert.doesNotMatch(header, /Daily summary/);
    assert.match(header, /added %d items to the library/);
    assert.match(list, /max-h-64[^"]*overflow-y-auto/);
    assert.match(list, /<ul/);
    assert.match(list, /<li/);
    assert.match(list, /tabIndex=\{0\}/);
    assert.match(list, /focus-visible:outline-none/);
    assert.match(list, /Earlier additions/);
    assert.match(list, /\.fl-bp-card-link\[href\]/);
    assert.match(list, /href=\{item\.href\}/);
    assert.doesNotMatch(list, /rootPath.*activity/);
    // Hover or keyboard focus shows the bar (the shared .hover-scrollbar pattern).
    assert.match(list, /library-activity-scroll hover-scrollbar/);
    assert.match(styles, /\.hover-scrollbar:is\(:hover, :focus-within\)/);
    assert.match(styles, /@media \(hover: none\)/);
});
