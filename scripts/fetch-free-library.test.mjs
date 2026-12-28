import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { cacheFolder, fetchLibrary, readPin, run } from './fetch-free-library.mjs';

const identity = {
    GIT_AUTHOR_NAME: 'Check',
    GIT_AUTHOR_EMAIL: 'check@example.invalid',
    GIT_COMMITTER_NAME: 'Check',
    GIT_COMMITTER_EMAIL: 'check@example.invalid',
};

function git(args, cwd) {
    return execFileSync('git', args, {
        cwd,
        encoding: 'utf8',
        env: { ...process.env, ...identity },
        stdio: ['ignore', 'pipe', 'pipe'],
    }).trim();
}

// A stand-in for the public repository: one commit, and upload-pack accepts any
// commit by ID, as GitHub does.
function makeRemote(parent) {
    const remote = path.join(parent, 'remote');
    mkdirSync(remote);
    git(['init', '--quiet', '-b', 'main'], remote);
    git(['config', 'uploadpack.allowAnySHA1InWant', 'true'], remote);
    writeFileSync(path.join(remote, 'README.md'), 'Free Library stand-in\n');
    git(['add', 'README.md'], remote);
    git(['commit', '--quiet', '-m', 'Stand-in commit'], remote);
    return { remote, commit: git(['rev-parse', 'HEAD'], remote) };
}

function withTemp(body) {
    const parent = mkdtempSync(path.join(os.tmpdir(), 'fetch-free-library-'));
    try {
        return body(parent);
    } finally {
        rmSync(parent, { recursive: true, force: true });
    }
}

test('the pin is the one commit ID on a line of its own, after any comments', () => {
    const commit = 'a'.repeat(40);
    assert.equal(readPin(`# Move it on main.\n\n${commit}\n`), commit);
    assert.throws(() => readPin('# only a comment\n'), /one full 40-character commit ID/);
    assert.throws(() => readPin('abc123\n'), /one full 40-character commit ID/);
    assert.throws(() => readPin(`${'A'.repeat(40)}\n`), /one full 40-character commit ID/);
});

test('the cache folder sits in the runner temporary folder when there is one', () => {
    const commit = 'b'.repeat(40);
    assert.equal(
        cacheFolder(commit, { RUNNER_TEMP: '/runner/tmp' }),
        path.join('/runner/tmp', 'iarf-network-quality', 'free-library', commit),
    );
    assert.equal(
        cacheFolder(commit, { XDG_CACHE_HOME: '/cache' }),
        path.join('/cache', 'iarf-network-quality', 'free-library', commit),
    );
});

test('the pinned commit is fetched into the folder and checked out there', () =>
    withTemp((parent) => {
        const { remote, commit } = makeRemote(parent);
        const folder = path.join(parent, 'cache', commit);
        fetchLibrary({ commit, remote, folder });
        assert.equal(git(['rev-parse', 'HEAD'], folder), commit);
        assert.equal(readFileSync(path.join(folder, 'README.md'), 'utf8'), 'Free Library stand-in\n');
    }));

test('a folder that already holds the pinned commit is reused without fetching again', () =>
    withTemp((parent) => {
        const { remote, commit } = makeRemote(parent);
        const folder = path.join(parent, 'cache', commit);
        fetchLibrary({ commit, remote, folder });
        rmSync(remote, { recursive: true, force: true });
        assert.equal(fetchLibrary({ commit, remote, folder }), folder);
        assert.equal(git(['rev-parse', 'HEAD'], folder), commit);
    }));

test('a commit that cannot be fetched fails the step and leaves no partial folder', () =>
    withTemp((parent) => {
        const { remote } = makeRemote(parent);
        const missing = 'c'.repeat(40);
        const folder = path.join(parent, 'cache', missing);
        assert.throws(
            () => fetchLibrary({ commit: missing, remote, folder }),
            new RegExp(`The Free Library at ${missing} could not be fetched`),
        );
        assert.equal(existsSync(folder), false);
    }));

test('the run names the checkout in IARF_FREE_LIBRARY_ROOT for the steps after it', () =>
    withTemp((parent) => {
        const { remote, commit } = makeRemote(parent);
        const pinFile = path.join(parent, 'free-library.pin');
        writeFileSync(pinFile, `# note\n${commit}\n`);
        const githubEnv = path.join(parent, 'github_env');
        writeFileSync(githubEnv, '');
        const env = {
            IARF_FREE_LIBRARY_REMOTE: remote,
            RUNNER_TEMP: path.join(parent, 'runner'),
            GITHUB_ENV: githubEnv,
        };
        const folder = run({ env, pinFile });
        assert.equal(folder, cacheFolder(commit, env));
        assert.equal(readFileSync(githubEnv, 'utf8'), `IARF_FREE_LIBRARY_ROOT=${folder}\n`);
        assert.equal(git(['rev-parse', 'HEAD'], folder), commit);
    }));

test('without GITHUB_ENV the run prints the same line for a local run to use', () =>
    withTemp((parent) => {
        const { remote, commit } = makeRemote(parent);
        const pinFile = path.join(parent, 'free-library.pin');
        writeFileSync(pinFile, `${commit}\n`);
        const printed = [];
        const env = { IARF_FREE_LIBRARY_REMOTE: remote, RUNNER_TEMP: path.join(parent, 'runner') };
        const folder = run({ env, pinFile, write: (line) => printed.push(line) });
        assert.deepEqual(printed, [`IARF_FREE_LIBRARY_ROOT=${folder}\n`]);
    }));
