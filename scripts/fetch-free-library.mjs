#!/usr/bin/env node
// Fetches the public Free Library at the commit named in .github/free-library.pin
// into a cache folder outside the workspace, then names that folder in
// IARF_FREE_LIBRARY_ROOT for the steps after it. The workflow writes that line to
// GITHUB_ENV; without GITHUB_ENV (a local run) the line is printed.
//
// A commit that cannot be fetched is a failure: the Library agreement checks
// read the Library's source and must not pass without it.
//
// IARF_FREE_LIBRARY_REMOTE overrides the repository; the tests use a local one.

import { execFileSync } from 'node:child_process';
import { appendFileSync, existsSync, mkdirSync, readFileSync, rmSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const DEFAULT_PIN_FILE = path.join(repoRoot, '.github', 'free-library.pin');
export const DEFAULT_REMOTE = 'https://github.com/lukaszliniewicz/carlina-library.git';

export function readPin(text) {
    const line = text
        .split('\n')
        .map((entry) => entry.trim())
        .find((entry) => entry && !entry.startsWith('#'));
    if (!line || !/^[0-9a-f]{40}$/.test(line)) {
        throw new Error('The pin file must hold one full 40-character commit ID on its own line.');
    }
    return line;
}

export function cacheFolder(commit, env = process.env) {
    const base = env.RUNNER_TEMP
        ? path.join(env.RUNNER_TEMP, 'iarf-network-quality')
        : path.join(env.XDG_CACHE_HOME || path.join(os.homedir(), '.cache'), 'iarf-network-quality');
    return path.join(base, 'free-library', commit);
}

function git(args, cwd) {
    return execFileSync('git', args, {
        cwd,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
    }).trim();
}

// Reuses a folder that already holds the commit; otherwise fetches it afresh.
export function fetchLibrary({ commit, remote, folder }) {
    if (existsSync(path.join(folder, '.git'))) {
        try {
            if (git(['rev-parse', 'HEAD'], folder) === commit) return folder;
        } catch {
            // A broken folder is replaced below.
        }
    }
    rmSync(folder, { recursive: true, force: true });
    mkdirSync(folder, { recursive: true });
    try {
        git(['init', '--quiet'], folder);
        git(['fetch', '--quiet', '--depth', '1', remote, commit], folder);
        git(['checkout', '--quiet', '--detach', 'FETCH_HEAD'], folder);
        if (git(['rev-parse', 'HEAD'], folder) !== commit) {
            throw new Error('the checkout is not the pinned commit');
        }
    } catch (error) {
        rmSync(folder, { recursive: true, force: true });
        const lines = String(error.stderr || error.message).trim().split('\n');
        const reason = lines.find((line) => line.startsWith('fatal:')) ?? lines.at(-1);
        throw new Error(
            `The Free Library at ${commit} could not be fetched from ${remote}: ${reason}`,
        );
    }
    return folder;
}

export function run({
    env = process.env,
    pinFile = DEFAULT_PIN_FILE,
    write = (line) => process.stdout.write(line),
} = {}) {
    const commit = readPin(readFileSync(pinFile, 'utf8'));
    const remote = env.IARF_FREE_LIBRARY_REMOTE || DEFAULT_REMOTE;
    const folder = fetchLibrary({ commit, remote, folder: cacheFolder(commit, env) });
    const line = `IARF_FREE_LIBRARY_ROOT=${folder}\n`;
    if (env.GITHUB_ENV) appendFileSync(env.GITHUB_ENV, line);
    else write(line);
    return folder;
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    try {
        run();
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}
