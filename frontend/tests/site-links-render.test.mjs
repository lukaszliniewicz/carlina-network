// The links to pages a site may not have: a link is drawn only with an address, and the course catalogue's
// donation note is drawn only when the site has a donation address.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let renderLink;
let renderDonation;

before(async () => {
    const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import SiteLink from './src/shared/components/SiteLink.tsx';
import CatalogueDonationNote from './src/features/lms/pages/CourseCatalog/CatalogueDonationNote.tsx';
export const linkMarkup = (href) =>
    renderToStaticMarkup(
        React.createElement(SiteLink, { href, className: 'font-bold' }, 'Browse public events'),
    );
export const donationMarkup = (href) =>
    renderToStaticMarkup(React.createElement(CatalogueDonationNote, { href }));`,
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
                name: 'icon-stand-in',
                setup(builder) {
                    builder.onResolve({ filter: /components\/Icon$/ }, () => ({
                        path: 'icon',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        loader: 'js',
                        contents: 'export default function Icon() { return null; }',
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
    ({ linkMarkup: renderLink, donationMarkup: renderDonation } = module.exports);
});

const anchors = (html) =>
    Array.from(new JSDOM(html).window.document.querySelectorAll('a[href]')).map((anchor) => ({
        href: anchor.getAttribute('href'),
        target: anchor.getAttribute('target'),
        text: anchor.textContent,
    }));

test('a link to a page the site has no address for is not drawn', () => {
    assert.equal(renderLink(''), '');
});

test('a link to a page the site has an address for is drawn to that address', () => {
    assert.deepEqual(anchors(renderLink('/events/')), [
        { href: '/events/', target: null, text: 'Browse public events' },
    ]);
});

test('the donation note is not drawn without a donation address', () => {
    assert.equal(renderDonation(''), '');
});

test('the donation note links its last words to the donation address', () => {
    const [link] = anchors(renderDonation('https://donate.example.org/give'));
    assert.deepEqual(link, {
        href: 'https://donate.example.org/give',
        target: '_blank',
        text: 'donating',
    });
    assert.match(renderDonation('https://donate.example.org/give'), /to support our work\./);
});
