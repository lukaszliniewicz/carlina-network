import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { after, test } from 'node:test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const windows = [];
after(() => windows.forEach((window) => window.close()));

const bundle = (
    await build({
        stdin: {
            contents: `
import { createRoot } from 'react-dom/client';
import { flushSync } from 'react-dom';
import { AxiosError } from 'axios';
import LoadFailed from './src/shared/components/ui/LoadFailed';
window.show = (status, refused) => {
    const error = new AxiosError('failed', 'ERR', undefined, undefined, status ? { status } : undefined);
    window.asked = 0;
    flushSync(() =>
        createRoot(document.getElementById('root')).render(
            <LoadFailed refused={refused} query={{ error, isFetching: false, refetch: () => { window.asked += 1; } }} />,
        ),
    );
};`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'iife',
        write: false,
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    })
).outputFiles[0].text;

function show(status, refused) {
    const dom = new JSDOM('<!doctype html><div id="root"></div>', {
        runScripts: 'outside-only',
        url: 'https://network.invalid/',
    });
    windows.push(dom.window);
    dom.window.eval(wpI18nStubScript);
    dom.window.eval(bundle);
    dom.window.show(status, refused);
    return dom.window;
}

test('a failed list says so and can be asked for again', () => {
    const window = show(0);
    const notice = window.document.querySelector('[role="alert"]');
    assert.match(notice.textContent, /could not be loaded/);
    notice.querySelector('button').click();
    assert.equal(window.asked, 1);
});

test('what the reader may not see is not offered again', () => {
    const window = show(403, 'Not open to you.');
    assert.match(window.document.body.textContent, /Not open to you\./);
    assert.equal(window.document.querySelector('button'), null);
    assert.ok(show(500, 'Not open to you.').document.querySelector('button'), 'a fault can pass');
});

test('lists that can be empty say when they could not be loaded', () => {
    for (const file of [
        'features/directory/components/member-tabs/MemberActivity.tsx',
        'features/directory/components/member-tabs/MemberFriends.tsx',
        'features/directory/components/member-tabs/MemberLibrary.tsx',
        'features/directory/components/member-tabs/MemberNotifications.tsx',
        'features/messaging/components/ChatArea.tsx',
        'features/messaging/components/QuickMessagesWidget.tsx',
        'features/messaging/pages/Messages.tsx',
        'shared/members/UserSearchModal.tsx',
    ])
        assert.match(
            readFileSync(path.join(root, 'src', file), 'utf8'),
            /isLoadingError[\s\S]*<LoadFailed/,
            file,
        );
    for (const panel of ['BookmarksPanel', 'NotificationsPanel', 'ToursPanel'])
        assert.match(
            readFileSync(path.join(root, `src/shared/components/sidebar/${panel}.tsx`), 'utf8'),
            /isLoadingError[\s\S]*<PanelFailed/,
            panel,
        );
});
