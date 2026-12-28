import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const source = path.join(path.dirname(path.dirname(fileURLToPath(import.meta.url))), 'src');
const files = fs
    .readdirSync(source, { recursive: true })
    .filter((file) => file.endsWith('.tsx'))
    .map((file) => ({
        file: file.split(path.sep).join('/'),
        text: fs.readFileSync(path.join(source, file), 'utf8'),
    }));

// What covers the screen without being a dialog, and why.
const NOT_DIALOGS = {
    'features/activity/components/ActivityEditModal.tsx':
        'an editor in the page, full screen on a phone',
    'features/activity/components/ForumSidebar.tsx': 'the shade behind a side panel',
    'features/groups/pages/GroupDiscussion.tsx': 'a notice while an editor loads',
    'features/groups/pages/GroupDocuments.tsx': 'the page itself in full screen, and a menu shade',
    'features/lms/pages/CourseManagementWorkspace/components/WorkspaceNavigation.tsx':
        'the shade behind the navigation on a phone',
    'features/lms/pages/CourseManagementWorkspace/components/WorkspaceViewport.tsx': 'a page',
    'features/lms/pages/CourseWizard/components/TranslationWorkspace.tsx': 'a page',
    'features/lms/pages/CourseWizard/components/translationWorkspace/WorkspaceUnavailable.tsx':
        'a page that says it could not open',
    'features/messaging/pages/Messages.tsx': 'the page itself on a phone',
    'shared/components/sidebar/SidebarFrame.tsx': 'the shade behind the navigation on a phone',
};

test('whatever covers the screen is a shared dialog, a native one, or listed with a reason', () => {
    const covering = files.filter(({ text }) => text.includes('fixed inset-0'));
    const unknown = covering
        .filter(({ text }) => !/useModalDialog\(|<dialog\b/.test(text))
        .map(({ file }) => file);
    assert.deepEqual(unknown.sort(), Object.keys(NOT_DIALOGS).sort());
});

test('no window lies above the questions the app asks', () => {
    const layer = (text) =>
        [
            ...text.matchAll(/fixed inset-0[^'"`]*?z-\[(\d+)\]|z-\[(\d+)\][^'"`]*?fixed inset-0/g),
        ].map((match) => Number(match[1] ?? match[2]));
    const questions = layer(
        files.find(({ file }) => file === 'shared/feedback/FeedbackHost.tsx').text,
    );
    assert.deepEqual(questions, [10200]);
    const above = files
        .filter(
            ({ file }) =>
                !['shared/feedback/FeedbackHost.tsx', 'shared/components/Lightbox.tsx'].includes(
                    file,
                ),
        )
        .flatMap(({ file, text }) =>
            layer(text)
                .filter((value) => value >= 10100)
                .map((value) => `${file}: ${value}`),
        );
    assert.deepEqual(above, []);
});
