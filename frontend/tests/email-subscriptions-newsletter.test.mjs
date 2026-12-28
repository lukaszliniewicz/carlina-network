import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// The email section names the newsletter and shows its switch only where the server offers the newsletter.
// A site without the Newsletter plugin has neither. A plugin that is installed but cannot be used keeps its
// switch and says so. The section is rendered from the real component.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let MemberEmailSubscriptions;
let renderToStaticMarkup;

const standIns = {
    '@/shared/components/ui': `import { createElement } from 'react';
        export function Heading({ as = 'h2', id, children }) { return createElement(as, { id }, children); }`,
    '@/shared/i18n/wordpress': `export const __ = (text) => text;
        export const _n = (single, plural, count) => (count === 1 ? single : plural);
        export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
    '@/shared/utils/networkIdentity': `export const networkShortName = () => 'IARF';`,
    './NotificationSettingsControls': `import { createElement } from 'react';
        export function SettingSwitch({ checked, disabled }) { return createElement('input', { type: 'checkbox', checked: Boolean(checked), disabled: Boolean(disabled), readOnly: true }); }
        export function SettingSelect() { return null; }`,
    './notificationSettingsText': `export const deliveryPauseNote = () => '';
        export const networkDigestOptions = () => [];`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { MemberEmailSubscriptions } from './src/features/directory/components/member-tabs/MemberEmailSubscriptions.tsx';`,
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
    globalThis.window = { IARF_Settings: {} };
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ MemberEmailSubscriptions } = module.exports);
    ({ renderToStaticMarkup } = require('react-dom/server'));
});

const React = require('react');

const category = (fields) => ({
    label: 'Receive the IARF newsletter',
    description: 'IARF news and updates, usually once a month.',
    optional: true,
    mandatory: false,
    configurable: true,
    enabled: true,
    effective_enabled: true,
    protected: false,
    source: 'provider',
    reason: 'confirmed',
    manage_url: 'https://members.example.test/notifications/',
    ...fields,
});

const globalOptional = {
    label: 'Optional Network email',
    description: 'Pause optional Network email.',
    optional: true,
    mandatory: false,
    configurable: true,
    enabled: true,
    effective_enabled: true,
    protected: false,
    source: 'preference',
    reason: 'enabled',
};

const preferencesWith = (streams) => ({
    email_subscriptions: {
        suppression_available: true,
        global_optional: globalOptional,
        streams,
    },
});

const render = (preferences) =>
    renderToStaticMarkup(
        React.createElement(MemberEmailSubscriptions, {
            preferences,
            command: { mutate() {} },
        }),
    );

test('a site with the Newsletter plugin names the newsletter and offers its switch', () => {
    const markup = render(preferencesWith({ newsletter: category({}) }));
    assert.match(markup, /Summary emails, Calendar announcements and the IARF newsletter\./);
    assert.match(markup, /IARF newsletter/);
    assert.match(markup, /The newsletter is separate\./);
});

test('a site without the Newsletter plugin shows no newsletter at all', () => {
    const markup = render(preferencesWith({}));
    assert.match(markup, /Summary emails and Calendar announcements\./);
    assert.doesNotMatch(markup, /newsletter/i, 'no part of the section mentions a newsletter');
});

test('a Newsletter plugin that cannot be used keeps its switch and says so', () => {
    const markup = render(
        preferencesWith({
            newsletter: category({
                configurable: false,
                enabled: false,
                effective_enabled: false,
                source: 'unavailable',
                reason: 'provider_unavailable',
            }),
        }),
    );
    assert.match(markup, /Summary emails, Calendar announcements and the IARF newsletter\./);
    assert.match(markup, /Newsletter settings are unavailable just now\. Please try again later\./);
});

test('settings that did not load keep the section as it was', () => {
    const markup = render({});
    assert.match(markup, /Summary emails, Calendar announcements and the IARF newsletter\./);
    assert.match(markup, /Email subscription settings could not be loaded\./);
});
