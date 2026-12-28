import assert from 'node:assert/strict';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import test from 'node:test';

import { reachableFiles } from '../../scripts/i18n.mjs';

const ts = createRequire(import.meta.url)('typescript');

async function fixture(files) {
    const root = await mkdtemp(join(tmpdir(), 'iarf-i18n-reach-'));
    for (const [path, text] of Object.entries(files)) {
        await mkdir(dirname(join(root, path)), { recursive: true });
        await writeFile(join(root, path), text);
    }
    return root;
}

test('a handle reaches static, dynamic and aliased imports and nothing else', async () => {
    const root = await fixture({
        'src/entry.ts': [
            "import './entry.css';",
            "import { a } from './a';",
            "import b from '@/b';",
            "import React from 'react';",
            "export const lazy = () => import('./lazy/c.js?url');",
            'export default [a, b, React];',
        ].join('\n'),
        'src/a.ts': "export { d } from './d';\nexport const a = 1;",
        'src/b.tsx': 'export default 1;',
        'src/lazy/c.js': "import { d } from '../d';\nexport const c = d;",
        'src/d/index.ts': 'export const d = 1;',
        'src/unused.ts': "export const unused = __('Never shown', 'iarf-network');",
    });
    try {
        const reach = reachableFiles(ts, root, join(root, 'src/entry.ts'), [
            ['@/', join(root, 'src')],
        ]);
        assert.deepEqual([...reach].sort(), [
            'src/a.ts',
            'src/b.tsx',
            'src/d/index.ts',
            'src/entry.ts',
            'src/lazy/c.js',
        ]);
    } finally {
        await rm(root, { recursive: true, force: true });
    }
});

test('an import that resolves to nothing fails instead of dropping its strings', async () => {
    const root = await fixture({
        'src/entry.ts': "import { gone } from './gone';\nexport { gone };",
    });
    try {
        assert.throws(
            () => reachableFiles(ts, root, join(root, 'src/entry.ts')),
            /unresolved import in src\/entry\.ts: \.\/gone/,
        );
    } finally {
        await rm(root, { recursive: true, force: true });
    }
});
