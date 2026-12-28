import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

import { cacheFolder, fetchCore, readPin, reportedVersion } from './fetch-wordpress-core.mjs';

const script = path.join(path.dirname(fileURLToPath(import.meta.url)), 'fetch-wordpress-core.mjs');

// A work folder removed after the test, so that no cache outlives it.
function workFolder(t) {
    const dir = mkdtempSync(path.join(os.tmpdir(), 'wp-core-fetch-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    return dir;
}

// A stand-in release: an archive that unpacks to wordpress/wp-includes/version.php.
function release(work, version = '7.2') {
    const tree = path.join(work, 'source');
    mkdirSync(path.join(tree, 'wordpress', 'wp-includes'), { recursive: true });
    writeFileSync(path.join(tree, 'wordpress', 'wp-includes', 'version.php'), `<?php\n$wp_version = '${version}';\n`);
    const file = path.join(work, `wordpress-${version}.tar.gz`);
    const made = spawnSync('tar', ['-czf', file, '-C', tree, 'wordpress'], { encoding: 'utf8' });
    assert.equal(made.status, 0, made.stderr);
    return { file, sha256: createHash('sha256').update(readFileSync(file)).digest('hex') };
}

function pinFile(work, { version = '7.2', sha256 }) {
    const file = path.join(work, 'wordpress-core.pin');
    writeFileSync(
        file,
        `# test pin\nversion=${version}\nurl=https://example.invalid/wordpress-${version}.tar.gz\nsha256=${sha256}\n`,
    );
    return file;
}

// The script run as the workflow runs it, with its cache under this work folder.
function runScript(work, env) {
    const githubEnv = path.join(work, 'github-env');
    const run = spawnSync(process.execPath, [script], {
        encoding: 'utf8',
        env: {
            ...process.env,
            RUNNER_TEMP: path.join(work, 'temp'),
            GITHUB_ENV: githubEnv,
            IARF_WORDPRESS_PIN: env.pin,
            IARF_WORDPRESS_ARCHIVE: env.archive,
        },
    });
    return { run, githubEnv };
}

test('the pin file holds a version, a URL and a SHA-256, and nothing else is accepted', () => {
    const sha256 = 'a'.repeat(64);
    assert.deepEqual(
        readPin(`version=7.2\nurl=https://example.invalid/w.tar.gz\nsha256=${sha256}\n`),
        { version: '7.2', url: 'https://example.invalid/w.tar.gz', sha256 },
    );
    assert.throws(() => readPin('version=7.2\nurl=https://example.invalid/w.tar.gz\n'), /no sha256 line/);
    assert.throws(() => readPin(`version=7.2\nurl=x\nsha256=${'G'.repeat(64)}\n`), /64 lowercase/);
    assert.throws(() => readPin(`version=7.2\nurl=x\nsha256=${sha256}\nmirror=y\n`), /Unexpected line/);
});

test('an archive that matches the pin is unpacked, checked and named in WP_CORE_PATH', (t) => {
    const work = workFolder(t);
    const release7 = release(work);
    const { run, githubEnv } = runScript(work, {
        pin: pinFile(work, { sha256: release7.sha256 }),
        archive: release7.file,
    });
    assert.equal(run.status, 0, run.stderr);
    const line = readFileSync(githubEnv, 'utf8').trim();
    assert.match(line, /^WP_CORE_PATH=.+/);
    const folder = line.slice('WP_CORE_PATH='.length);
    assert.equal(reportedVersion(folder), '7.2');
    assert.ok(folder.startsWith(path.join(work, 'temp', 'iarf-network-quality', 'wordpress-core')));
    assert.equal(existsSync(`${folder}.partial`), false);
});

test('an archive whose checksum differs from the pin is refused, and no folder is left', (t) => {
    const work = workFolder(t);
    const release7 = release(work);
    const pin = { version: '7.2', url: 'x', sha256: 'b'.repeat(64) };
    const { run, githubEnv } = runScript(work, {
        pin: pinFile(work, pin),
        archive: release7.file,
    });
    assert.equal(run.status, 1);
    assert.match(run.stderr, /has SHA-256 [0-9a-f]{64}, not the pinned/);
    assert.equal(existsSync(githubEnv), false);
    const folder = cacheFolder(pin, { RUNNER_TEMP: path.join(work, 'temp') });
    assert.equal(existsSync(folder), false);
    assert.equal(existsSync(`${folder}.partial`), false);
});

test('an archive that reports another version is refused even when its checksum matches', (t) => {
    const work = workFolder(t);
    const release71 = release(work, '7.1.9');
    const { run } = runScript(work, {
        pin: pinFile(work, { version: '7.2', sha256: release71.sha256 }),
        archive: release71.file,
    });
    assert.equal(run.status, 1);
    assert.match(run.stderr, /reports WordPress 7\.1\.9, not the pinned 7\.2/);
});

test('a folder that already holds the pinned release is reused without reading an archive', async (t) => {
    const work = workFolder(t);
    const release7 = release(work);
    const pin = readPin(readFileSync(pinFile(work, { sha256: release7.sha256 }), 'utf8'));
    const folder = path.join(work, 'cache', '7.2');
    const first = await fetchCore({ pin, folder, archive: release7.file });
    const second = await fetchCore({ pin, folder, archive: path.join(work, 'missing.tar.gz') });
    assert.equal(second, first);
    assert.equal(reportedVersion(second), '7.2');
});
