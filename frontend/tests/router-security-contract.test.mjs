import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

function sourceFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const resolved = path.join(directory, entry.name);
        if (entry.isDirectory()) return sourceFiles(resolved);
        return /\.[cm]?[jt]sx?$/.test(entry.name) ? [resolved] : [];
    });
}

/** Whether a caret range starts at this version or a later one of the same major version. */
function startsAtOrAfter(range, floor) {
    const [major, minor, patch] = range
        .match(/^\^(\d+)\.(\d+)\.(\d+)$/)
        .slice(1)
        .map(Number);
    return major === floor[0] && (minor > floor[1] || (minor === floor[1] && patch >= floor[2]));
}

test('frontend uses the patched React Router 8 package baseline', () => {
    const packageJson = JSON.parse(
        fs.readFileSync(path.join(frontendRoot, 'package.json'), 'utf8'),
    );

    assert.equal(packageJson.dependencies['react-router-dom'], undefined);
    for (const [name, floor] of [
        ['react-router', [8, 5, 3]],
        ['react', [19, 3, 0]],
        ['react-dom', [19, 3, 0]],
    ]) {
        const range = packageJson.dependencies[name];
        assert.ok(startsAtOrAfter(range, floor), `${name} ${range} is below ${floor.join('.')}`);
    }
});

test('source no longer imports the removed react-router-dom compatibility package', () => {
    for (const file of sourceFiles(path.join(frontendRoot, 'src'))) {
        const source = fs.readFileSync(file, 'utf8');
        assert.doesNotMatch(source, /(?:from|import)\s*['"]react-router-dom['"]/, file);
    }
});
