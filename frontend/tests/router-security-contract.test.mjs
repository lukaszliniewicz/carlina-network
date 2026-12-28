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

test('frontend uses the patched React Router 8 package baseline', () => {
    const packageJson = JSON.parse(
        fs.readFileSync(path.join(frontendRoot, 'package.json'), 'utf8'),
    );

    assert.equal(packageJson.dependencies['react-router-dom'], undefined);
    assert.equal(packageJson.dependencies['react-router'], '^8.5.3');
    assert.equal(packageJson.dependencies.react, '^19.3.0');
    assert.equal(packageJson.dependencies['react-dom'], '^19.3.0');
});

test('source no longer imports the removed react-router-dom compatibility package', () => {
    for (const file of sourceFiles(path.join(frontendRoot, 'src'))) {
        const source = fs.readFileSync(file, 'utf8');
        assert.doesNotMatch(source, /(?:from|import)\s*['"]react-router-dom['"]/, file);
    }
});
