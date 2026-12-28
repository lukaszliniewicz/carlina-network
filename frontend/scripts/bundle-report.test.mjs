import assert from 'node:assert/strict';
import test from 'node:test';
import { gzipSync } from 'node:zlib';

import { collectStaticAssets, measureStaticAssets } from './bundle-report.mjs';

test('collects sorted unique JavaScript and CSS across shared static imports', () => {
    const manifest = {
        'index.html': {
            file: 'assets/index.js',
            imports: ['route.js', 'vendor.js'],
            dynamicImports: ['dynamic.js'],
        },
        'route.js': {
            file: 'assets/route.js',
            imports: ['shared.js'],
            css: ['assets/app.css'],
        },
        'vendor.js': {
            file: 'assets/vendor.js',
            imports: ['shared.js'],
            css: ['assets/vendor.css', 'assets/app.css'],
        },
        'shared.js': {
            file: 'assets/shared.js',
            css: ['assets/app.css'],
        },
        'dynamic.js': {
            file: 'assets/dynamic.js',
            css: ['assets/dynamic.css'],
        },
    };

    assert.deepEqual(collectStaticAssets(manifest, 'index.html'), {
        javascript: ['assets/index.js', 'assets/route.js', 'assets/shared.js', 'assets/vendor.js'],
        css: ['assets/app.css', 'assets/vendor.css'],
    });
});

test('does not follow dynamic imports or require their manifest entries', () => {
    const manifest = {
        entry: {
            file: 'assets/entry.js',
            dynamicImports: ['missing-dynamic-entry'],
        },
    };

    assert.deepEqual(collectStaticAssets(manifest, 'entry'), {
        javascript: ['assets/entry.js'],
        css: [],
    });
});

test('terminates when static imports contain a cycle', () => {
    const manifest = {
        entry: { file: 'assets/entry.js', imports: ['first'] },
        first: { file: 'assets/first.js', imports: ['second', 'entry'] },
        second: { file: 'assets/second.js', imports: ['first'] },
    };

    assert.deepEqual(collectStaticAssets(manifest, 'entry'), {
        javascript: ['assets/entry.js', 'assets/first.js', 'assets/second.js'],
        css: [],
    });
});

test('throws clear errors for missing entries and imported entries', () => {
    assert.throws(() => collectStaticAssets({}, 'missing'), /Manifest entry is missing: missing/);
    assert.throws(
        () => collectStaticAssets({ entry: { imports: ['missing-import'] } }, 'entry'),
        /Manifest entry is missing: missing-import/,
    );
});

test('rejects unsafe JavaScript and CSS asset paths', () => {
    for (const assetPath of [
        '../outside.js',
        'assets/../outside.js',
        './assets/app.js',
        '/absolute.js',
        'C:/absolute.js',
        'assets\\outside.js',
    ]) {
        assert.throws(
            () => collectStaticAssets({ entry: { file: assetPath } }, 'entry'),
            /Unsafe manifest asset path/,
            assetPath,
        );
    }

    assert.throws(
        () => collectStaticAssets({ entry: { css: ['assets/../outside.css'] } }, 'entry'),
        /Unsafe manifest asset path/,
    );
});

test('subtracts loaded route assets and reads each remaining asset once', async () => {
    const manifest = {
        shell: {
            file: 'assets/shell.js',
            imports: ['vendor'],
            css: ['assets/base.css'],
        },
        vendor: {
            file: 'assets/vendor.js',
            css: ['assets/vendor.css'],
        },
        page: {
            file: 'assets/page.js',
            imports: ['vendor', 'shared'],
            css: ['assets/base.css', 'assets/page.css'],
        },
        shared: {
            file: 'assets/shared.js',
            css: ['assets/page.css'],
        },
    };
    const contents = {
        'assets/page.js': Buffer.from('page javascript'),
        'assets/shared.js': Uint8Array.from([0, 1, 2, 3, 4, 5]),
        'assets/page.css': Buffer.from('.page { color: navy; }'),
    };
    const readCalls = [];
    const readAsset = async (file) => {
        readCalls.push(file);
        return contents[file];
    };

    const result = await measureStaticAssets(manifest, 'page', readAsset, ['shell', 'vendor']);
    const javascriptFiles = ['assets/page.js', 'assets/shared.js'];
    const cssFiles = ['assets/page.css'];
    const rawBytes = (files) => files.reduce((total, file) => total + contents[file].byteLength, 0);
    const compressedBytes = (files) =>
        files.reduce((total, file) => total + gzipSync(contents[file]).byteLength, 0);

    assert.deepEqual(result, {
        javascript: {
            rawBytes: rawBytes(javascriptFiles),
            gzipBytes: compressedBytes(javascriptFiles),
            files: javascriptFiles,
        },
        css: {
            rawBytes: rawBytes(cssFiles),
            gzipBytes: compressedBytes(cssFiles),
            files: cssFiles,
        },
    });
    assert.deepEqual([...readCalls].sort(), [...javascriptFiles, ...cssFiles].sort());
    assert.equal(readCalls.length, new Set(readCalls).size);
});
