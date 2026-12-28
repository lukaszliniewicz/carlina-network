import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The course header's Publish control while publishing is switched off for the site: a disabled button that names the
// reason and, for a site administrator, links to the settings. Rendered from the real header inside a real router.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let renderHeader;

const course = {
    id: 7,
    title: 'Course',
    slug: 'course',
    status: 'draft',
    capabilities: { can_publish: true },
};

const headerProps = (overrides) => ({
    course,
    coursePath: '/network/courses/7',
    editorDirty: false,
    hasUnpublishedChanges: false,
    canPublish: false,
    publicationOpen: false,
    onTogglePublication() {},
    onOpenNavigation() {},
    ...overrides,
});

const documentFor = (props) => new JSDOM(renderHeader(headerProps(props))).window.document;

const publishButton = (doc) =>
    Array.from(doc.querySelectorAll('button')).find((node) => node.textContent.includes('Publish'));

before(async () => {
    globalThis.window = { IARF_Settings: { app_root: '/network' } };
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import WorkspaceHeader from './src/features/lms/pages/CourseManagementWorkspace/components/WorkspaceHeader.tsx';
export const renderHeader = (props) =>
    renderToStaticMarkup(React.createElement(MemoryRouter, null, React.createElement(WorkspaceHeader, props)));`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', 'react-dom/server', 'react-router'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /(^|\/)(Icon|Heading)$/ }, (args) => ({
                        path: args.path.split('/').pop(),
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        contents:
                            name === 'Icon'
                                ? `export default function Icon() { return null; }`
                                : `import * as React from 'react';
export default function Heading({ as = 'div', children }) { return React.createElement(as, null, children); }`,
                        resolveDir: frontend,
                        loader: 'jsx',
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
    renderHeader = module.exports.renderHeader;
});

test('publishing switched off, for a site administrator: a disabled Publish button, the reason and a link to the settings', () => {
    const doc = documentFor({
        canPublish: false,
        publishOff: true,
        settingsPath: '/network/courses?panel=settings',
    });
    const button = publishButton(doc);
    assert.ok(button, 'the Publish button is still shown');
    assert.equal(button.disabled, true);
    const reason = doc.getElementById(button.getAttribute('aria-describedby'));
    assert.match(reason?.textContent ?? '', /Publishing is switched off for this site\./);
    const link = reason?.querySelector('a');
    assert.equal(link?.getAttribute('href'), '/network/courses?panel=settings');
    assert.equal(link?.textContent, 'Open the settings to switch it on.');
});

test('publishing switched off, for anyone else: the reason names an administrator and there is no link', () => {
    const doc = documentFor({ canPublish: false, publishOff: true });
    const button = publishButton(doc);
    assert.equal(button?.disabled, true);
    const reason = doc.getElementById(button?.getAttribute('aria-describedby'));
    assert.match(reason?.textContent ?? '', /A site administrator can switch it on\./);
    assert.equal(reason?.querySelector('a'), null);
});

test('publishing on: an enabled Publish button and no reason', () => {
    const doc = documentFor({ canPublish: true, publishOff: false });
    const button = publishButton(doc);
    assert.ok(button);
    assert.equal(button.disabled, false);
    assert.equal(button.hasAttribute('aria-describedby'), false);
    assert.doesNotMatch(doc.body.textContent, /switched off/);
});

test('someone who may not publish: no Publish button at all', () => {
    const doc = documentFor({ canPublish: false, publishOff: false });
    assert.equal(publishButton(doc), undefined);
});
