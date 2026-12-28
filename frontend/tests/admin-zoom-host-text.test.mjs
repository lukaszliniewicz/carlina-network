import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

// The Zoom settings page as an administrator reads it: the meeting host field says which meetings it applies to.
// The network calls are stand-ins; the page and its query are the real ones.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

const compiled = await build({
    stdin: {
        contents: `export { default as AdminZoom } from './src/features/directory/pages/AdminZoom.tsx';`,
        resolveDir: frontend,
        loader: 'tsx',
    },
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    jsx: 'automatic',
    tsconfig: path.join(frontend, 'tsconfig.json'),
    external: [
        'react',
        'react/jsx-runtime',
        'react-dom',
        '@tanstack/react-query',
        'react-hook-form',
    ],
    logLevel: 'silent',
    plugins: [
        {
            name: 'stand-ins',
            setup(builder) {
                builder.onResolve({ filter: /^@\/api$/ }, () => ({
                    path: 'api',
                    namespace: 'stand-in',
                }));
                builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                    path: 'feedback',
                    namespace: 'stand-in',
                }));
                builder.onLoad({ filter: /^api$/, namespace: 'stand-in' }, () => ({
                    loader: 'js',
                    contents:
                        'export const getAdminZoomSettings = async () => ({}); export const updateAdminZoomSettings = async () => ({});',
                }));
                builder.onLoad({ filter: /^feedback$/, namespace: 'stand-in' }, () => ({
                    loader: 'js',
                    contents: 'export const toast = { success() {}, error() {} };',
                }));
            },
        },
    ],
});
// The bundled API client reads the page's settings when it loads; the page itself is rendered without them.
globalThis.window ??= { IARF_Settings: {} };
const module = { exports: {} };
new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
    require,
    module,
    module.exports,
);
const { AdminZoom } = module.exports;

// The same copy of the query library as the bundled page, or its context is not the one the page reads.
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');

const savedSettings = {
    account_id: 'account-id',
    client_id: 'client-id',
    host_user: 'host@example.test',
    host_user_managed: false,
    client_secret: '',
    webhook_secret: '',
    client_secret_configured: true,
    webhook_secret_configured: true,
    client_secret_managed: false,
    webhook_secret_managed: false,
};

function renderSettings(overrides = {}) {
    const queryClient = new QueryClient();
    queryClient.setQueryData(['admin-zoom'], { ...savedSettings, ...overrides });
    const html = renderToStaticMarkup(
        React.createElement(
            QueryClientProvider,
            { client: queryClient },
            React.createElement(AdminZoom),
        ),
    );
    // The client's cache timers would keep the test process alive.
    queryClient.clear();
    return html;
}

test('the meeting host says which meetings it applies to, and which it does not', () => {
    const html = renderSettings();
    assert.ok(
        html.includes(
            'Standalone and generated private meetings are created for this licensed user.',
        ),
        'standalone and private meetings are said to use the host',
    );
    assert.ok(
        html.includes(
            'Course and group meetings are created under the owner of the Zoom app, whatever is entered here.',
        ),
        'course and group meetings are said to ignore the host',
    );
});

test('a host set by protected configuration is said to be managed there', () => {
    const html = renderSettings({ host_user_managed: true });
    assert.ok(html.includes('This value is managed by protected host configuration.'));
});

test('the room settings say what they change and that meetings already made keep their settings', () => {
    const html = renderSettings({ waiting_room: true, join_before_host: false });
    assert.ok(html.includes('Waiting room'), 'the waiting room setting is named');
    assert.ok(html.includes('People may join before the host'), 'joining before the host is named');
    assert.ok(
        html.includes('When off, nobody can enter a meeting before its host has joined.'),
        'the off state of joining before the host is said',
    );
    assert.ok(
        html.includes('Applies to meetings created from now on.'),
        'meetings already made are said to keep their settings',
    );
});
