import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

// The form builder offers "Required on registration" for a consent, as it does for a control. A consent that was saved
// before the flag existed stays optional. Conditions and selection rules stay off a consent. Rendered from the real screen.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let FormItemSettings;
let createElement;
let renderToStaticMarkup;

const standIns = {
    '@/shared/components/ui': `import { createElement } from 'react';
        export function Button({ children, type }) { return createElement('button', { type }, children); }
        export function TextField({ label }) { return createElement('label', null, label); }`,
    '../ConditionEditor': `export default function ConditionEditor() { return null; }`,
    '../rules/SelectionRulesEditor': `export default function SelectionRulesEditor() { return null; }`,
    './ChoicePresentationEditor': `export default function ChoicePresentationEditor() { return null; }`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as FormItemSettings } from './src/features/directory/management/builder/FormItemSettings.tsx';`,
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
    ({ FormItemSettings } = module.exports);
    ({ createElement } = require('react'));
    ({ renderToStaticMarkup } = require('react-dom/server'));
});

const screen = (consent) => {
    const management = {
        catalogue: { fields: {} },
        integrations: {
            choice_sources: {},
            consents: { privacy_notice: { label: 'Privacy notice', help: '' } },
        },
    };
    return renderToStaticMarkup(
        createElement(FormItemSettings, {
            selected: consent,
            selectedDefinition: null,
            definitions: [],
            management,
            busy: false,
            updateItem: () => {},
            draft: { sections: [{ id: 'identity', title: 'Identity', items: [consent] }] },
            setDraft: () => {},
            setSelectedId: () => {},
        }),
    );
};

const consent = (extra = {}) => ({
    id: 'privacy',
    kind: 'consent',
    consent_key: 'privacy_notice',
    ...extra,
});

test('a consent offers the required flag, unticked when it is optional', () => {
    const html = screen(consent({ required: false }));
    assert.match(html, /<input type="checkbox"(?![^>]*checked)[^>]*\/>Required on registration/);
    assert.ok(html.includes('Consent is optional and starts unchecked.'));
    assert.doesNotMatch(html, /Show this field when/, 'a consent offered a visibility condition');
});

test('a consent marked as required shows the flag ticked and says so', () => {
    const html = screen(consent({ required: true }));
    assert.match(html, /<input type="checkbox"[^>]*checked=""[^>]*\/>Required on registration/);
    assert.ok(
        html.includes(
            'Consent is required and starts unchecked: a person must tick it to register.',
        ),
    );
});

test('a consent saved before the flag existed still offers it, unticked', () => {
    const html = screen(consent());
    assert.match(html, /<input type="checkbox"(?![^>]*checked)[^>]*\/>Required on registration/);
    assert.doesNotMatch(html, /Show this field when/);
});
