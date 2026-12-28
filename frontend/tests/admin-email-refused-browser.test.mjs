import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// When the server refuses email settings, each refused setting says why beside its own control,
// the control is marked invalid, and the first one takes the focus.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import AdminEmail from './src/features/directory/pages/AdminEmail.tsx';
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
createRoot(document.getElementById('root')).render(
    createElement(QueryClientProvider, { client }, createElement(AdminEmail)),
);
`;
const stubs = {
    '@/api': `
        const identity = (fromName) => ({ from_name: fromName, from_email: 'mail@example.test', reply_to: '' });
        const response = () => ({
            settings: {
                schema_version: 1,
                brand: {
                    organisation_name: 'IARF',
                    legal_name: 'IARF',
                    support_email: 'help@example.test',
                    logo_url: '',
                    preference_center_url: '',
                    postal_address: '',
                },
                identities: { account: identity('Account'), notifications: identity('Notices'), updates: identity('Updates'), newsletter: identity('Newsletter') },
                streams: {
                    account: { enabled: true, identity: 'account' },
                    newsletter: { enabled: true, identity: 'newsletter' },
                },
                locks: {},
            },
            diagnostics: {
                healthy: true,
                identities: {},
                identity_errors: {},
                streams: {},
                stream_effective_identities: {},
                allowed_from_domains: [],
                transport: { active: 'wp_mail', wp_mail_available: true, wp_mail_smtp_detected: false, provider_credentials_managed_externally: false },
                schema: { suppression_ready: true, suppression_repository_available: true, unsubscribe_token_store_available: true, unsubscribe_enabled: true },
                reply: { current_domain: 'example.test', accepted_domains: [], issuance_configured: true, warnings: [] },
                alignment_warnings: [],
                critical_errors: [],
                last_test: null,
            },
        });
        export const getAdminEmailSettings = async () => response();
        export const sendAdminEmailTest = async () => ({});
        export const updateAdminEmailSettings = async () => {
            const refusal = new Error('Email settings were not saved.');
            refusal.isAxiosError = true;
            refusal.response = {
                status: 400,
                data: {
                    code: 'email_settings_invalid',
                    message: 'Email settings were not saved. Correct the highlighted fields.',
                    data: {
                        fields: {
                            'brand.support_email': 'Enter an address that receives mail.',
                            'streams.newsletter.enabled': 'The newsletter cannot be switched off here.',
                        },
                    },
                },
            };
            throw refusal;
        };
    `,
    '@/shared/feedback': `
        export const toast = { success() {}, error() {}, info() {}, warning() {} };
        export const confirmDialog = async () => true;
    `,
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-admin-email-refused-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'admin-email-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'css' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'admin-email-stubs',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/(api|shared\/feedback)$/ }, (args) => ({
                        path: args.path,
                        namespace: 'stub',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
                        contents: stubs[args.path],
                        loader: 'js',
                        resolveDir: root,
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        if (req.url?.startsWith('/main.js')) {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

test('a refused email setting says why beside its own control and takes the focus', async () => {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (failure) => errors.push(failure.message));
    page.setDefaultTimeout(5000);
    try {
        await page.goto(origin);
        await page.getByRole('button', { name: 'Save email settings', exact: true }).click();
        const message = page.getByText('Enter an address that receives mail.', { exact: true });
        await message.waitFor();
        const support = page.getByLabel('Support email', { exact: true });
        assert.equal(await support.getAttribute('aria-invalid'), 'true');
        assert.equal(
            await support.evaluate((element) => element.getAttribute('aria-describedby')),
            await message.getAttribute('id'),
        );
        assert.equal(await support.evaluate((element) => element === document.activeElement), true);
        const newsletter = page.getByRole('checkbox', { name: 'Enabled', exact: true });
        assert.equal(await newsletter.getAttribute('aria-invalid'), 'true');
        await page
            .getByText('The newsletter cannot be switched off here.', { exact: true })
            .waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
