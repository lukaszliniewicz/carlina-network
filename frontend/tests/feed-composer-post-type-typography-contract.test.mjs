import { readAppearanceSource } from './helpers/appearance-source.mjs';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const read = (relativePath) => readFileSync(path.join(root, relativePath), 'utf8');

test('canonical composer buttons resolve to 13px semibold body-family treatment', () => {
    const css =
        read('src/index.css') +
        readAppearanceSource(path.join(root, 'src/shared/components/ui/controls.scss'));

    assert.match(
        css,
        /\.iarf-ui-button\s*{[\s\S]*font-family:\s*var\(--iarf-ui-font-body\)\s*!important/,
        'canonical buttons must pin the shared body font family',
    );
    assert.match(
        css,
        /\.iarf-ui-button\s*{[\s\S]*font-weight:\s*600\s*!important/,
        'canonical buttons must pin semibold weight',
    );
    assert.match(
        css,
        /\.iarf-ui-button--sm\s*{[\s\S]*--iarf-ui-button-font-size:\s*0\.8125rem/,
        'canonical sm buttons must resolve to 13px',
    );
});

test('every page that takes posts uses the one post box', () => {
    for (const page of [
        'src/features/activity/pages/ActivityFeed.tsx',
        'src/features/activity/pages/FeedView.tsx',
        'src/features/groups/pages/GroupDiscussion.tsx',
        'src/features/directory/components/member-tabs/MemberActivity.tsx',
    ]) {
        const source = read(page);
        assert.match(source, /<ComposerPrompt\s/, `${page} has the shared post box`);
        assert.doesNotMatch(source, /user_avatar/, `${page} draws no picture of its own`);
    }
});
