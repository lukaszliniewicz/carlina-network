import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// A member whose sign-up address is not confirmed yet sees one sentence and a resend form. The sign-up answer names
// the address the link went to. Both are rendered from the real components.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let AddressWaiting;
let RegistrationOutcome;
let renderToStaticMarkup;

const standIns = {
    '@/shared/components/ProductState': `import { createElement } from 'react';
        export default function ProductState({ kind, title, message, actions }) {
            return createElement('section', { 'data-iarf-product-state': kind },
                createElement('h1', null, title), createElement('p', null, message), actions);
        }`,
    '@/shared/i18n/wordpress': `export const __ = (text) => text;`,
    '@/shared/utils/errors': `export const getCodedErrorMessage = () => '';`,
    '@/shared/components/ui': `import { createElement } from 'react';
        export function Button({ children, type }) { return createElement('button', { type }, children); }`,
};

before(async () => {
    // The outcome panel reads the site's settings for its sign-in link.
    globalThis.window = {
        IARF_Settings: { login_url: 'https://members.example.test/wp-login.php' },
    };
    const entry = `export { default as AddressWaiting } from './src/features/directory/registration/AddressWaiting.tsx';
        export { RegistrationOutcome } from './src/features/directory/registration/RegistrationAvailability.tsx';`;
    const { build: bundle } = { build };
    const compiled = await bundle({
        stdin: { contents: entry, resolveDir: frontend, loader: 'tsx' },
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
    ({ AddressWaiting, RegistrationOutcome } = module.exports);
    ({ renderToStaticMarkup } = require('react-dom/server'));
});

const waiting = (result = '') => ({
    state: 'unconfirmed',
    result,
    resend: {
        url: 'https://members.example.test/wp-admin/admin-post.php',
        action: 'iarf_resend_address_confirmation',
        nonce: 'nonce-value',
    },
});

test('a waiting member reads one sentence and gets a resend form that posts to the site', () => {
    const html = renderToStaticMarkup(AddressWaiting({ waiting: waiting() }));
    assert.match(html, /data-iarf-product-state="pending"/);
    assert.match(html, /Confirm your e-mail address/);
    assert.match(html, /Open the link in the e-mail we sent you to confirm your address\./);
    assert.match(html, /<form[^>]*method="post"/);
    assert.match(
        html,
        /<form[^>]*action="https:\/\/members\.example\.test\/wp-admin\/admin-post\.php"/,
    );
    assert.match(
        html,
        /<input type="hidden" name="action" value="iarf_resend_address_confirmation"\/>/,
    );
    assert.match(html, /<input type="hidden" name="_wpnonce" value="nonce-value"\/>/);
    assert.match(html, />Send the e-mail again</);
});

test('the result of a resend is said once, in words, and an unknown result says nothing', () => {
    assert.match(
        renderToStaticMarkup(AddressWaiting({ waiting: waiting('sent') })),
        /We have sent the e-mail again\./,
    );
    assert.match(
        renderToStaticMarkup(AddressWaiting({ waiting: waiting('limited') })),
        /Please wait an hour/,
    );
    assert.match(
        renderToStaticMarkup(AddressWaiting({ waiting: waiting('failed') })),
        /We could not send the e-mail/,
    );
    assert.doesNotMatch(
        renderToStaticMarkup(AddressWaiting({ waiting: waiting() })),
        /role="status"/,
    );
});

test('a sign-up that waits for its address names the address its link went to', () => {
    const message =
        'We have sent an e-mail to member@example.test. Open the link in it to confirm your address.';
    const html = renderToStaticMarkup(
        RegistrationOutcome({ approvalMode: 'manual', emailSent: true, waitingMessage: message }),
    );
    assert.ok(html.includes(message));
    assert.doesNotMatch(html, /awaiting approval/);
});

test('a sign-up without the address check keeps the words it has always had', () => {
    const html = renderToStaticMarkup(
        RegistrationOutcome({ approvalMode: 'manual', emailSent: true, waitingMessage: '' }),
    );
    assert.match(html, /Your account has been created and is awaiting approval/);
    assert.doesNotMatch(html, /We have sent an e-mail/);
});
