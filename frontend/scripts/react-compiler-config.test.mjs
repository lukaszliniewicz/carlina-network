import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { createReactCompilerPlugins } from './react-compiler-config.mjs';

const root = path.resolve(import.meta.dirname, '..');
test('compiler defaults to the accepted catalogue scope and explicit OFF bypasses Babel', async () => {
    const previousMode = process.env.IARF_REACT_COMPILER;
    delete process.env.IARF_REACT_COMPILER;
    try {
        assert.equal(createReactCompilerPlugins({ root }).length, 2);
    } finally {
        if (previousMode === undefined) delete process.env.IARF_REACT_COMPILER;
        else process.env.IARF_REACT_COMPILER = previousMode;
    }
    const off = createReactCompilerPlugins({ root, mode: 'off' });
    assert.equal(off.length, 1);
    assert.equal(off[0].transform, undefined);
    assert.throws(
        () => createReactCompilerPlugins({ root, mode: 'infer' }),
        /must be 'off' or 'on'/,
    );
    const [option] = createReactCompilerPlugins({ root, mode: 'on' });
    const plugin = await option;
    await plugin.configResolved({ command: 'build' });
    const filter = plugin.transform.filter;
    for (const file of [
        'src/features/lms/pages/CourseCatalog/index.tsx',
        'src/features/lms/pages/CourseCatalog/CourseGrid.tsx',
    ]) {
        assert.ok(filter.id.include.some((pattern) => pattern.test(path.join(root, file))));
        assert.ok(
            filter.id.include.some((pattern) => pattern.test(path.join(root, file) + '?v=1')),
        );
    }
    for (const file of [
        'src/features/lms/pages/CourseView/index.tsx',
        'src/features/lms/pages/CourseWizard.tsx',
        'src/other.tsx',
        'src/features/lms/pages/CourseCatalog/index.tsx.backup',
    ])
        assert.ok(!filter.id.include.some((pattern) => pattern.test(path.join(root, file))));
    assert.ok(filter.code.some((pattern) => pattern.test('function calculate() { "use memo"; }')));
    assert.ok(!filter.code.some((pattern) => pattern.test('function calculate() { return 1; }')));
    // Per-preset selection also excludes the synthetic owner, even if a caller bypasses the hook filter.
    const scratch = await mkdtemp(path.join(tmpdir(), 'iarf-compiler-filter-'));
    try {
        const file = path.join(scratch, 'report.json');
        const excluded = createReactCompilerPlugins({ root, mode: 'on', reportPath: file });
        const babelPlugin = await excluded[0];
        await babelPlugin.configResolved({ command: 'build' });
        excluded[1].configResolved({ command: 'build' });
        excluded[1].buildStart();
        await babelPlugin.transform.handler.call(
            {
                environment: { name: 'client' },
                error(error) {
                    throw error;
                },
            },
            'function calculate(value) { "use memo"; return value * 2; }',
            path.join(root, 'src/other.tsx'),
            { moduleType: 'tsx' },
        );
        await excluded[1].buildEnd();
        excluded[1].writeBundle();
        await excluded[1].closeBundle();
        assert.deepEqual(JSON.parse(await readFile(file, 'utf8')).events, []);
    } finally {
        await rm(scratch, { recursive: true, force: true });
    }
});

test('compiler report distinguishes written client output, failure and serve mode', async () => {
    const scratch = await mkdtemp(path.join(tmpdir(), 'iarf-compiler-lifecycle-'));
    try {
        for (const scenario of ['written', 'not-written', 'build-error', 'render-error', 'serve']) {
            const reportPath = path.join(scratch, `${scenario}.json`);
            const [plugin] = createReactCompilerPlugins({ root, mode: 'off', reportPath });
            plugin.configResolved({ command: scenario === 'serve' ? 'serve' : 'build' });
            plugin.buildStart();
            await plugin.buildEnd(
                scenario === 'build-error' ? new Error('fixture failure') : undefined,
            );
            if (scenario !== 'not-written') plugin.writeBundle();
            if (scenario === 'render-error')
                await plugin.renderError(new Error('fixture output failure'));
            await plugin.closeBundle();
            if (scenario === 'serve') {
                await assert.rejects(readFile(reportPath), { code: 'ENOENT' });
                continue;
            }
            const report = JSON.parse(await readFile(reportPath, 'utf8'));
            assert.equal(report.completed, scenario === 'written');
            assert.equal(report.completedScope, 'client-bundle-output');
            assert.deepEqual(report.events, []);
            assert.equal(report.packages['babel-plugin-react-compiler'], '1.0.0');
        }
    } finally {
        await rm(scratch, { recursive: true, force: true });
    }
});
