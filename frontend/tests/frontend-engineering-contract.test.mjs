import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const sourceRoot = path.join(frontendRoot, 'src');

function sourceFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const resolved = path.join(directory, entry.name);
        if (entry.isDirectory()) return sourceFiles(resolved);
        return /\.[jt]sx?$/.test(entry.name) ? [resolved] : [];
    });
}

const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

test('generic member picker belongs to shared members without feature dependencies', () => {
    assert.equal(
        fs.existsSync(path.join(sourceRoot, 'features/messaging/components/UserSearchModal.tsx')),
        false,
    );
    for (const file of sourceFiles(path.join(sourceRoot, 'shared/members'))) {
        assert.doesNotMatch(
            fs.readFileSync(file, 'utf8'),
            /(?:from\s*|import\s*\()['"]@\/features\//,
            file,
        );
    }
    for (const file of sourceFiles(sourceRoot)) {
        assert.doesNotMatch(
            fs.readFileSync(file, 'utf8'),
            /['"](?:@\/features\/messaging\/components|\.)\/UserSearchModal['"]/,
            file,
        );
    }
});

test('TanStack Query invalidation uses the v5 filters-object API without wildcard keys', () => {
    for (const file of sourceFiles(sourceRoot)) {
        const source = fs.readFileSync(file, 'utf8');
        assert.doesNotMatch(source, /\.invalidateQueries\s*\(\s*\[/, file);
        assert.doesNotMatch(source, /queryKey\s*:\s*\[[^\]]*['"]\*['"]/, file);
    }
});

test('activity recursion is injected without a component import cycle', () => {
    const thread = read('src/features/activity/components/ActivityThread.tsx');
    const item = read('src/features/activity/components/ActivityItem.tsx');

    assert.doesNotMatch(thread, /from\s+['"].*ActivityItem['"]/);
    assert.match(thread, /renderComment/);
    assert.match(item, /renderComment=/);
});

test('every Vite entry installs one-time lazy chunk recovery', () => {
    for (const entry of [
        'src/main.tsx',
        'src/network-shell.tsx',
        'src/search/search-bootstrap.ts',
    ]) {
        const source = read(entry);
        assert.match(source, /installChunkRecovery/);
    }
});

test('Avatar keeps lazy loading and asynchronous decoding defaults', () => {
    const avatar = read('src/shared/components/Avatar.tsx');
    assert.match(avatar, /loading = 'lazy'/);
    assert.match(avatar, /decoding="async"/);
});

test('verification scripts retain bundle, type-debt, lint, cycle, and contract gates', () => {
    const packageJson = JSON.parse(read('package.json'));

    assert.match(packageJson.scripts.build, /check:bundle-budget/);
    // The suite runner takes `npm test` apart and runs every command in it.
    for (const command of ['npm run quality', 'node scripts/run-suite.mjs test', 'npm run build']) {
        assert.ok(packageJson.scripts.verify.split(' && ').includes(command), command);
    }
    assert.equal(packageJson.scripts.typecheck, 'tsc --noEmit && tsc -p e2e/tsconfig.json');
    const qualityGates = packageJson.scripts.quality.split(' && ');
    const assertOrderedGates = (actual, required) => {
        let previousIndex = -1;
        for (const gate of required) {
            const index = actual.indexOf(gate);
            assert.ok(index > previousIndex, `Missing or reordered gate: ${gate}`);
            previousIndex = index;
        }
    };
    assertOrderedGates(qualityGates, [
        'npm run lint:tooling',
        'npm run check:appearance',
        'npm run i18n:check',
        'npm run format:check',
        'npm run check:type-debt',
        'npm run lint',
        'npm run check:cycles',
    ]);
    const packageGates = packageJson.scripts.package.split(' && ');
    assertOrderedGates(packageGates, [
        'npm run check:appearance',
        'npm run i18n:compile',
        'npm run check:type-debt',
        'npm run lint',
        'npm run check:cycles',
        'npm run build',
        'npm run test:mermaid-build',
        'npm run test:production-build',
        'node build-zip.js',
    ]);
    for (const [scriptName, gates] of [
        ['quality', qualityGates],
        ['package', packageGates],
    ]) {
        assert.equal(
            gates.filter((gate) => gate === 'npm run check:type-debt').length,
            1,
            `${scriptName} must run the combined type check exactly once`,
        );
        assert.ok(!gates.includes('npm run typecheck'), `${scriptName} must not repeat typecheck`);
    }
    for (const gate of ['test:engineering', 'test:decomposition']) {
        assert.ok(packageJson.scripts.test.split(' && ').includes(`npm run ${gate}`), gate);
    }
    assert.equal(
        packageJson.scripts['test:type-quality'],
        'node --test scripts/check-type-debt.test.mjs',
    );
    assert.equal(
        packageJson.scripts['test:engineering']
            .split(' && ')
            .filter((gate) => gate === 'npm run test:type-quality').length,
        1,
        'test:engineering must register the type-quality CLI tests exactly once',
    );
    assert.match(
        packageJson.scripts['test:lms-authoring'],
        /tests\/course-authoring-commands-browser\.test\.mjs/,
    );
    assert.match(
        packageJson.scripts['test:lms-authoring'],
        /tests\/course-media-upload-behavior\.test\.mjs/,
    );
    assert.match(packageJson.scripts['test:engineering'], /scripts\/bundle-report\.test\.mjs/);
});
