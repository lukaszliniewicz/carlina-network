import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

// The Google sign-in screen tells an administrator which constants hold the OAuth client and which
// redirect address to allow, as the server sends them. The screen is rendered from the real component.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const callbackUrl = 'https://members.example.test/wp-json/iarf/v1/identity/google/callback';
let GoogleIdentitySettings;
let renderToStaticMarkup;

const standIns = {
    '@tanstack/react-query': `export const useMutation = () => ({ mutate() {}, isPending: false });`,
    '@/api/registrationSettings': `export const saveGoogleSettings = async () => ({});`,
    '@/shared/components/ui': `import { createElement } from 'react';
        export function Button({ children, type }) { return createElement('button', { type }, children); }`,
    '@/shared/utils/errors': `export const getApiErrorMessage = () => '';`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GoogleIdentitySettings } from './src/features/directory/management/settings/GoogleIdentitySettings.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', 'react-dom/server'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    const names = Object.keys(standIns).map((name) =>
                        name.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&'),
                    );
                    builder.onResolve({ filter: new RegExp(`^(${names.join('|')})$`) }, (args) => ({
                        path: args.path,
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: standIns[name],
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ GoogleIdentitySettings } = module.exports);
    ({ renderToStaticMarkup } = require('react-dom/server'));
});

const React = require('react');

const stateWith = (configured) => ({
    revision: 'rev-1',
    settings: { enabled: false, required_fields: [], apply_to_existing: false },
    provider: {
        configured,
        start_url: 'https://members.example.test/wp-json/iarf/v1/identity/google/start',
        callback_url: callbackUrl,
    },
});

const render = (state) =>
    renderToStaticMarkup(
        React.createElement(GoogleIdentitySettings, {
            state,
            fields: [],
            saved() {},
        }),
    );

test('a site without the OAuth client is told which constants to define and which address to allow', () => {
    const markup = render(stateWith(false));
    assert.match(markup, /OAuth client not configured/);
    assert.match(markup, /IARF_GOOGLE_CLIENT_ID/, 'names the client ID constant');
    assert.match(markup, /IARF_GOOGLE_CLIENT_SECRET/, 'names the client secret constant');
    assert.ok(markup.includes(callbackUrl), 'shows the redirect address Google must allow');
});

test('a configured site does not repeat the set-up note', () => {
    const markup = render(stateWith(true));
    assert.match(markup, /OAuth client configured/);
    assert.doesNotMatch(markup, /IARF_GOOGLE_CLIENT_ID/);
    assert.ok(markup.includes(callbackUrl), 'the redirect address stays on the screen');
});
