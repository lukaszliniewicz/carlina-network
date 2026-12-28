import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test, { after, before } from 'node:test';
import { build } from 'esbuild';
import { createElement, isValidElement, type ReactElement, type ReactNode } from 'react';

const root = path.resolve(import.meta.dirname, '..');
let directory: string;
let interpolate: typeof import('../src/shared/i18n/interpolate.tsx').interpolate;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-interpolate-'));
    const outfile = path.join(directory, 'interpolate.mjs');
    await build({
        absWorkingDir: root,
        entryPoints: ['src/shared/i18n/interpolate.tsx'],
        outfile,
        bundle: true,
        format: 'esm',
        platform: 'node',
        logLevel: 'silent',
    });
    const source = await readFile(outfile, 'utf8');
    interpolate = (await import(`data:text/javascript,${encodeURIComponent(source)}`)).interpolate;
});

after(async () => {
    await rm(directory, { recursive: true, force: true });
});

const nodes = (value: ReactNode): ReactNode[] => (Array.isArray(value) ? value : [value]);

test('paired tags clone the element around the inner text', () => {
    const link = createElement('a', { href: '/guide' });
    const result = nodes(interpolate('Read <link>the guide</link> now.', { link }));
    assert.equal(result.length, 3);
    assert.equal(result[0], 'Read ');
    assert.ok(isValidElement(result[1]));
    const element = result[1] as ReactElement<{ href: string; children: ReactNode }>;
    assert.equal(element.type, 'a');
    assert.equal(element.props.href, '/guide');
    assert.equal(element.props.children, 'the guide');
    assert.equal(result[2], ' now.');
});

test('self-closing tags insert the element and keep stable keys', () => {
    const icon = createElement('span', { 'aria-hidden': true });
    const result = nodes(interpolate('<icon /> Saved <icon/>', { icon })).filter(isValidElement);
    assert.equal(result.length, 2);
    assert.deepEqual(
        result.map((element) => element.key),
        ['i18n-0', 'i18n-1'],
    );
});

test("keeps a self-closing element's own children", () => {
    const badge = createElement('span', null, 'New');
    const result = nodes(interpolate('<badge/> posts', { badge })).filter(isValidElement);
    assert.equal(result.length, 1);
    const element = result[0] as ReactElement<{ children: ReactNode }>;
    assert.equal(element.props.children, 'New');
});

test('unknown names fall back to text with the markup removed', () => {
    assert.equal(interpolate('Before <unknown>inside</unknown> after', {}), 'Before inside after');
});

test('nesting falls back to text with the markup removed', () => {
    const strong = createElement('strong');
    const em = createElement('em');
    assert.equal(interpolate('<strong>a <em>b</em></strong>', { strong, em }), 'a b');
});

test('unbalanced tags fall back to text with the markup removed', () => {
    assert.equal(
        interpolate('<strong>still open', { strong: createElement('strong') }),
        'still open',
    );
});

test('plain text is never parsed as HTML', () => {
    assert.equal(interpolate('1 < 2 & 3 > 2', {}), '1 < 2 & 3 > 2');
});
