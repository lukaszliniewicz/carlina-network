import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The privacy tab opens without the notifications tab. Its switches once had their styles only in
// that tab's stylesheet, so here they were there for a screen reader and nought by nought to look at.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const entry = `
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Outlet, Route, Routes } from 'react-router';
import { PrivacySettings } from './src/features/directory/components/member-tabs/MemberSettingsTabs';
const member = { id: 7, is_self: true };
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter>
            <Routes>
                <Route element={<Outlet context={{ member, isOwnProfile: true, isSelf: true }} />}>
                    <Route path="*" element={<PrivacySettings />} />
                </Route>
            </Routes>
        </MemoryRouter>
    </QueryClientProvider>,
);`;
const api = `
let privacy = { show_message_text: true, show_online: true, read_receipts: true };
window.saved = [];
export const getNotificationPrefs = async () => ({ privacy });
export const updateNotificationPrefs = async (patch) => {
    window.saved.push(patch);
    await window.holdSave;
    privacy = { ...privacy, ...patch.privacy };
    return { privacy };
};`;
let server, browser, origin;

before(async () => {
    const result = await build({
        stdin: { contents: entry, resolveDir: root, loader: 'tsx' },
        bundle: true,
        format: 'esm',
        outdir: '/out',
        write: false,
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'api-stand-in',
                setup(context) {
                    context.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stub',
                    }));
                    context.onResolve(
                        { filter: /\/(?:AccountCredentials|PrivacyDataSection)$/ },
                        () => ({ path: 'empty', namespace: 'stub' }),
                    );
                    context.onLoad({ filter: /^api$/, namespace: 'stub' }, () => ({
                        contents: api,
                        loader: 'js',
                    }));
                    context.onLoad({ filter: /^empty$/, namespace: 'stub' }, () => ({
                        contents:
                            'export default () => null; export const PrivacyDataSection = () => null;',
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    const files = Object.fromEntries(
        result.outputFiles.map((file) => [path.extname(file.path), file.text]),
    );
    server = createServer((request, response) => {
        const kind = { '/main.js': ['.js', 'text/javascript'], '/main.css': ['.css', 'text/css'] }[
            request.url
        ];
        response.setHeader('Content-Type', kind ? kind[1] : 'text/html');
        response.end(
            kind
                ? files[kind[0]]
                : `<!doctype html><html lang="en"><head><meta charset="utf-8"><link rel="stylesheet" href="/main.css"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

test('the privacy tab shows switches that can be seen and used', async () => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        for (const [name, patch] of [
            ['Show when I am online', { privacy: { show_online: false } }],
            ['Send read receipts', { privacy: { read_receipts: false } }],
        ]) {
            const control = page.getByRole('switch', { name });
            await control.waitFor({ timeout: 5000 });
            const box = await control.boundingBox();
            assert.ok(
                box && box.width >= 40 && box.height >= 20,
                `“${name}” is visible, got ${JSON.stringify(box)}`,
            );
            await control.click();
            await page.getByRole('switch', { name, checked: false }).waitFor({ timeout: 5000 });
            assert.deepEqual(await page.evaluate(() => window.saved.at(-1)), patch);
        }
    } finally {
        await page.close();
    }
});

test('a switch keeps the keyboard focus while its change is being saved', async () => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        await page.evaluate(() => {
            window.holdSave = new Promise((release) => {
                window.releaseSave = release;
            });
        });
        const control = page.getByRole('switch', { name: 'Show when I am online' });
        await control.waitFor({ timeout: 5000 });
        await control.focus();
        await page.keyboard.press('Space');
        await page.waitForFunction(() => window.saved.length === 1);
        // The save is still running; a control that is disabled would drop the focus here.
        assert.equal(await control.evaluate((element) => element === document.activeElement), true);
        await page.evaluate(() => window.releaseSave());
        await page
            .getByRole('switch', { name: 'Show when I am online', checked: false })
            .waitFor({ timeout: 5000 });
        assert.equal(await control.evaluate((element) => element === document.activeElement), true);
    } finally {
        await page.close();
    }
});
