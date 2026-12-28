import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import { build } from 'esbuild';
import postcss from 'postcss';
import { build as buildStyles } from 'vite';
import shellConfig from '../tailwind.shell.config.js';
import appConfig from '../tailwind.config.js';

// The shell runs on the pages around the app and has a stylesheet of its own. A module that is not
// in its list looks right in the app and loses its spacing, colours and widths everywhere else.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

test('every module the shell can load is in the source list of its stylesheet', async () => {
    const { metafile } = await build({
        absWorkingDir: root,
        entryPoints: ['src/network-shell.tsx'],
        bundle: true,
        write: false,
        metafile: true,
        splitting: true,
        format: 'esm',
        outdir: 'unused',
        jsx: 'automatic',
        packages: 'external',
        alias: { '@': path.join(root, 'src') },
        loader: { '.css': 'empty', '.scss': 'empty' },
        logLevel: 'silent',
    });
    const styled = Object.keys(metafile.inputs)
        .map((file) => file.split(path.sep).join('/'))
        .filter((file) => /^src\/.*\.tsx?$/.test(file))
        .filter((file) => /\bclassName\b/.test(fs.readFileSync(path.join(root, file), 'utf8')));
    assert.ok(styled.length > 20, `the shell's modules were found: ${styled.length}`);
    const missing = styled.filter(
        (file) =>
            !shellConfig.content.some((pattern) => path.posix.matchesGlob(file, pattern.slice(2))),
    );
    assert.deepEqual(missing, []);
});

test('the shell shares the settings of the app and gives the page around it no variables', () => {
    assert.equal(shellConfig.theme, appConfig.theme);
    assert.equal(shellConfig.important, appConfig.important);
    const css = fs.readFileSync(path.join(root, 'src/network-shell.css'), 'utf8');
    assert.match(css, /@import 'tailwindcss\/theme\.css' theme\(reference\);/);
    assert.match(css, /\.iarf-network \{\s*@tailwind utilities source\(none\);\s*\}/);
});

test('no class of the shell reaches the page around it', async () => {
    const { output } = await buildStyles({
        root,
        configFile: false,
        logLevel: 'silent',
        plugins: [tailwindcss()],
        build: { write: false, rollupOptions: { input: path.join(root, 'src/network-shell.css') } },
    });
    const sheet = output.find(({ fileName }) => fileName.endsWith('.css'));
    const loose = [];
    let scoped = 0;
    postcss.parse(sheet.source.toString()).walkRules((rule) => {
        if (rule.parent.type === 'atrule' && /keyframes$/.test(rule.parent.name)) return;
        for (const selector of rule.selectors)
            if (/\.iarf-network\b|\[data-iarf-|#sidebar-toggle/.test(selector)) scoped += 1;
            else if (selector.includes('.')) loose.push(selector);
    });
    assert.ok(scoped > 300, `the stylesheet was built: ${scoped}`);
    assert.deepEqual(loose, []);
});
