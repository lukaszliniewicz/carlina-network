import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { createBundleModuleListWriter, listBundleModules } from './bundle-module-list.mjs';

// The output objects have the shape the bundler passes to generateBundle.
const bundle = () => ({
    'assets/index-1.js': {
        type: 'chunk',
        fileName: 'assets/index-1.js',
        isEntry: true,
        moduleIds: ['/app/node_modules/react/index.js', '/app/src/main.tsx'],
    },
    'assets/index-2.css': {
        type: 'asset',
        fileName: 'assets/index-2.css',
        originalFileNames: ['/app/node_modules/katex/dist/katex.css'],
    },
    'assets/legacy.svg': {
        type: 'asset',
        fileName: 'assets/legacy.svg',
        originalFileName: '/app/src/legacy.svg',
    },
});

/** A folder holding the named files, as a build leaves them on disk. */
function writtenDist(names) {
    const dist = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-module-list-'));
    for (const name of names) {
        fs.mkdirSync(path.dirname(path.join(dist, name)), { recursive: true });
        fs.writeFileSync(path.join(dist, name), '');
    }
    return dist;
}

test('lists each output with its modules, sorted, and each asset with its sources', () => {
    const listed = listBundleModules(bundle());
    assert.deepEqual(
        listed.outputs.map((output) => output.fileName),
        ['assets/index-1.js'],
    );
    assert.deepEqual(listed.outputs[0].moduleIds, [
        '/app/node_modules/react/index.js',
        '/app/src/main.tsx',
    ]);
    assert.deepEqual(listed.assets, [
        {
            fileName: 'assets/index-2.css',
            originalFileNames: ['/app/node_modules/katex/dist/katex.css'],
        },
        { fileName: 'assets/legacy.svg', originalFileNames: ['/app/src/legacy.svg'] },
    ]);
});

test('an output the build renames is listed under its final name', () => {
    const listed = listBundleModules(
        { 'sw.mjs': { type: 'chunk', fileName: 'sw.mjs', isEntry: true, moduleIds: [] } },
        { renamed: { 'sw.mjs': 'sw.js' } },
    );
    assert.deepEqual(
        listed.outputs.map((output) => output.fileName),
        ['sw.js'],
    );
});

test('a stylesheet with no sources of its own takes the stylesheet modules of the chunk with its name', () => {
    const listed = listBundleModules({
        'assets/index-AbCdEf12.js': {
            type: 'chunk',
            fileName: 'assets/index-AbCdEf12.js',
            isEntry: true,
            moduleIds: ['/app/node_modules/tippy.js/dist/tippy.css', '/app/src/index.js'],
        },
        'assets/index-GhIjKl34.css': {
            type: 'asset',
            fileName: 'assets/index-GhIjKl34.css',
            originalFileNames: [],
        },
    });
    assert.deepEqual(listed.assets, [
        {
            fileName: 'assets/index-GhIjKl34.css',
            originalFileNames: ['/app/node_modules/tippy.js/dist/tippy.css'],
        },
    ]);
});

test('a stylesheet keeps the source the bundler recorded and adds the stylesheet modules of its chunk', () => {
    const listed = listBundleModules({
        'assets/index-AbCdEf12.js': {
            type: 'chunk',
            fileName: 'assets/index-AbCdEf12.js',
            isEntry: true,
            moduleIds: ['/app/node_modules/tippy.js/dist/tippy.css', '/app/src/index.js'],
        },
        'assets/index-GhIjKl34.css': {
            type: 'asset',
            fileName: 'assets/index-GhIjKl34.css',
            originalFileNames: ['/app/index.html'],
        },
    });
    assert.deepEqual(listed.assets, [
        {
            fileName: 'assets/index-GhIjKl34.css',
            originalFileNames: ['/app/index.html', '/app/node_modules/tippy.js/dist/tippy.css'],
        },
    ]);
});

test('the writer leaves out a script the bundler did not write, and keeps its stylesheet sources', () => {
    const dist = writtenDist(['assets/index-1.js', 'assets/courseDialogs-BckcyuWI.css']);
    try {
        const file = path.join(dist, 'list', 'bundle-modules.json');
        const app = createBundleModuleListWriter(file).plugin('app');
        app.generateBundle(
            {},
            {
                'assets/index-1.js': {
                    type: 'chunk',
                    fileName: 'assets/index-1.js',
                    isEntry: true,
                    moduleIds: ['/app/src/main.tsx'],
                },
                'assets/courseDialogs-DmOrom7L.js': {
                    type: 'chunk',
                    fileName: 'assets/courseDialogs-DmOrom7L.js',
                    isEntry: false,
                    moduleIds: ['/app/src/courseDialogs.css'],
                },
                'assets/courseDialogs-BckcyuWI.css': {
                    type: 'asset',
                    fileName: 'assets/courseDialogs-BckcyuWI.css',
                    originalFileNames: [],
                },
            },
        );
        app.writeBundle({ dir: dist });
        app.closeBundle();

        const written = JSON.parse(fs.readFileSync(file, 'utf8')).builds.app;
        assert.deepEqual(
            written.outputs.map((output) => output.fileName),
            ['assets/index-1.js'],
        );
        assert.deepEqual(written.assets, [
            {
                fileName: 'assets/courseDialogs-BckcyuWI.css',
                originalFileNames: ['/app/src/courseDialogs.css'],
            },
        ]);
    } finally {
        fs.rmSync(dist, { recursive: true, force: true });
    }
});

test('the writer keeps every build it has seen in one file', () => {
    const dist = writtenDist([
        'assets/index-1.js',
        'assets/index-2.css',
        'assets/legacy.svg',
        'sw.mjs',
    ]);
    try {
        const file = path.join(dist, 'list', 'bundle-modules.json');
        const writer = createBundleModuleListWriter(file);
        const app = writer.plugin('app');
        const serviceWorker = writer.plugin('service-worker', {
            renamed: { 'sw.mjs': 'sw.js' },
        });

        app.generateBundle({}, bundle());
        app.writeBundle({ dir: dist });
        app.closeBundle();
        assert.deepEqual(Object.keys(JSON.parse(fs.readFileSync(file, 'utf8')).builds), ['app']);

        serviceWorker.generateBundle(
            {},
            {
                'sw.mjs': {
                    type: 'chunk',
                    fileName: 'sw.mjs',
                    isEntry: true,
                    moduleIds: ['/app/node_modules/workbox-core/index.js'],
                },
            },
        );
        serviceWorker.writeBundle({ dir: dist });
        serviceWorker.closeBundle();

        const written = JSON.parse(fs.readFileSync(file, 'utf8'));
        assert.equal(written.schema, 1);
        assert.deepEqual(Object.keys(written.builds).sort(), ['app', 'service-worker']);
        assert.deepEqual(
            written.builds['service-worker'].outputs.map((output) => output.fileName),
            ['sw.js'],
        );
    } finally {
        fs.rmSync(dist, { recursive: true, force: true });
    }
});
