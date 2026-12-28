import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

// The registration settings screen shows the e-mail address check as a switch under the approval rule. The screen is
// rendered from the real component, with the settings the site sends.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let RegistrationPolicySettings;
let createElement;
let renderToStaticMarkup;

const standIns = {
    '@tanstack/react-query': `export const useMutation = () => ({ mutate() {}, isPending: false, error: null });`,
    '@/api/registrationSettings': `export const saveRegistrationPolicy = async () => ({});`,
    '@/shared/components/ui': `import { createElement } from 'react';
        export function Button({ children, type }) { return createElement('button', { type }, children); }`,
    '@/shared/utils/errors': `export const getApiErrorMessage = () => '';`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as RegistrationPolicySettings } from './src/features/directory/management/settings/RegistrationPolicySettings.tsx';`,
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
    ({ RegistrationPolicySettings } = module.exports);
    ({ renderToStaticMarkup } = require('react-dom/server'));
    ({ createElement } = require('react'));
});

const screen = (confirmEmail) =>
    renderToStaticMarkup(
        createElement(RegistrationPolicySettings, {
            state: {
                revision: 'a'.repeat(64),
                settings: {
                    schema_version: 1,
                    approval_mode: 'manual',
                    notifications: 'review',
                    newsletter_integration: false,
                    confirm_email: confirmEmail,
                },
            },
            saved: () => {},
        }),
    );

const sentence =
    'After signing up, people receive an e-mail with a link and cannot use the Network until they open it.';

test('the address check is a switch under the approval rule and before the notifications', () => {
    const html = screen(false);
    const approval = html.indexOf('>Approval<');
    const check = html.indexOf(
        'People confirm their e-mail address before the account is approved',
    );
    const notifications = html.indexOf('Account notifications');
    assert.ok(
        approval > 0 && check > approval && notifications > check,
        'the switch is not beside the approval rule',
    );
    assert.ok(html.includes(sentence), 'the switch does not say what people will notice');
});

test('a site that has the check off shows the switch unticked, and a new installation shows it ticked', () => {
    const offMarkup = screen(false).match(/<input type="checkbox"[^>]*>/g) ?? [];
    const onMarkup = screen(true).match(/<input type="checkbox"[^>]*>/g) ?? [];
    const checkOff = offMarkup.find((input) => !input.includes('checked'));
    assert.ok(checkOff, 'the address check does not render as an unticked box when it is off');
    const checkOn = onMarkup.filter((input) => input.includes('checked=""'));
    assert.equal(checkOn.length, 1, 'the address check does not render as ticked when it is on');
});
