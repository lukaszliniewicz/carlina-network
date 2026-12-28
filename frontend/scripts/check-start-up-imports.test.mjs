import { after, test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { checkStartUpImports } from './check-start-up-imports.mjs';

const made = [];
after(() => {
    for (const root of made) rmSync(root, { recursive: true, force: true });
});

function project(files) {
    const root = mkdtempSync(join(tmpdir(), 'start-up-imports-'));
    made.push(root);
    const all = {
        'index.html': '<script type="module" src="/src/main.ts"></script>',
        'src/api/index.ts': 'export default {};\n',
        ...files,
    };
    for (const [rel, text] of Object.entries(all)) {
        mkdirSync(dirname(join(root, rel)), { recursive: true });
        writeFileSync(join(root, rel), text);
    }
    return root;
}

test('a barrel reached through a static import is reported with the chain that loads it', () => {
    const root = project({
        'src/main.ts': "import { panel } from './panel';\nexport const app = panel;\n",
        'src/panel.ts': "import api from '@/api';\nexport const panel = api;\n",
    });
    const { violations } = checkStartUpImports({ root });
    assert.equal(violations.length, 1);
    assert.equal(violations[0].target, 'src/api/index.ts');
    assert.deepEqual(violations[0].chain, ['src/main.ts', 'src/panel.ts', 'src/api/index.ts']);
});

test('dynamic imports and type-only imports do not load the barrel with the page', () => {
    const root = project({
        'src/main.ts': [
            "import type { Thing } from '@/api';",
            "import { type Other } from '@/api';",
            "export type { Extra } from '@/api';",
            "export const Screen = React.lazy(() => import('./screen'));",
            '',
        ].join('\n'),
        'src/screen.ts': "import api from '@/api';\nexport default api;\n",
    });
    assert.deepEqual(checkStartUpImports({ root }).violations, []);
});

test('the validation library reached statically is reported', () => {
    const root = project({
        'src/main.ts': "import { z } from 'zod';\nexport const schema = z.string();\n",
    });
    const { violations } = checkStartUpImports({ root });
    assert.equal(violations.length, 1);
    assert.equal(violations[0].target, 'zod');
    assert.deepEqual(violations[0].chain, ['src/main.ts', 'zod']);
});

test('the frontend entries reach no barrel and no validation library before they draw', () => {
    const { modules, violations } = checkStartUpImports();
    assert.ok(modules > 100, `expected the start-up graph to be walked, got ${modules} modules`);
    assert.deepEqual(
        violations.map((violation) => `${violation.target}: ${violation.chain.join(' -> ')}`),
        [],
    );
});
