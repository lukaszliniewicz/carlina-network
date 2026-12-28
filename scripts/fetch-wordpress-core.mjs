#!/usr/bin/env node
// Fetches the WordPress release named in .github/wordpress-core.pin into a cache
// folder outside the workspace, checks the archive's SHA-256 against the pin, and
// names the folder in WP_CORE_PATH for the steps after it. The workflow writes that
// line to GITHUB_ENV; without GITHUB_ENV (a local run) the line is printed.
//
// A download whose checksum differs from the pin, or whose version file does not
// report the pinned version, is a failure: the PHP tests that need WordPress core
// must not pass or skip without it.
//
// IARF_WORDPRESS_PIN and IARF_WORDPRESS_ARCHIVE override the pin file and the
// download; the tests use them.

import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
    appendFileSync,
    copyFileSync,
    createWriteStream,
    existsSync,
    mkdirSync,
    readFileSync,
    renameSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const DEFAULT_PIN_FILE = path.join(repoRoot, '.github', 'wordpress-core.pin');
const MARKER = '.iarf-archive-sha256';

// The pin holds three key=value lines: version, url and sha256.
export function readPin(text) {
    const pin = {};
    for (const raw of text.split('\n')) {
        const line = raw.trim();
        if (!line || line.startsWith('#')) continue;
        const match = /^(version|url|sha256)=(\S+)$/.exec(line);
        if (!match) throw new Error(`Unexpected line in the pin file: ${line}`);
        pin[match[1]] = match[2];
    }
    for (const key of ['version', 'url', 'sha256']) {
        if (!pin[key]) throw new Error(`The pin file has no ${key} line.`);
    }
    if (!/^[0-9a-f]{64}$/.test(pin.sha256)) {
        throw new Error('The pin sha256 must be 64 lowercase hexadecimal digits.');
    }
    return pin;
}

export function cacheFolder(pin, env = process.env) {
    const base = env.RUNNER_TEMP
        ? path.join(env.RUNNER_TEMP, 'iarf-network-quality')
        : path.join(env.XDG_CACHE_HOME || path.join(os.homedir(), '.cache'), 'iarf-network-quality');
    return path.join(base, 'wordpress-core', `${pin.version}-${pin.sha256.slice(0, 16)}`);
}

// The version a WordPress tree reports, or '' when it has no version file.
export function reportedVersion(folder) {
    const file = path.join(folder, 'wp-includes', 'version.php');
    if (!existsSync(file)) return '';
    const match = /\$wp_version\s*=\s*'([^']*)'/.exec(readFileSync(file, 'utf8'));
    return match ? match[1] : '';
}

async function download(url, file) {
    const response = await fetch(url);
    if (!response.ok || !response.body) {
        throw new Error(`Downloading ${url} failed with HTTP ${response.status}.`);
    }
    await pipeline(Readable.fromWeb(response.body), createWriteStream(file));
}

// Returns the folder holding the pinned release. A folder that already holds it is
// reused without reading an archive. Otherwise the archive is read (from
// IARF_WORDPRESS_ARCHIVE, or the pin's URL), checked against the pin, and unpacked
// into the folder, which replaces any older one.
export async function fetchCore({ pin, folder, archive = '' }) {
    const marker = path.join(folder, MARKER);
    if (
        existsSync(marker) &&
        readFileSync(marker, 'utf8').trim() === pin.sha256 &&
        reportedVersion(folder) === pin.version
    ) {
        return folder;
    }
    const staging = `${folder}.partial`;
    rmSync(staging, { recursive: true, force: true });
    mkdirSync(staging, { recursive: true });
    try {
        const file = path.join(staging, 'archive.tar.gz');
        if (archive) copyFileSync(archive, file);
        else await download(pin.url, file);
        const digest = createHash('sha256').update(readFileSync(file)).digest('hex');
        if (digest !== pin.sha256) {
            throw new Error(`The WordPress archive has SHA-256 ${digest}, not the pinned ${pin.sha256}.`);
        }
        const unpacked = path.join(staging, 'wordpress');
        mkdirSync(unpacked);
        const tar = spawnSync('tar', ['-xzf', file, '-C', unpacked, '--strip-components=1'], {
            encoding: 'utf8',
        });
        if (tar.status !== 0) throw new Error(`Unpacking the archive failed: ${tar.stderr.trim()}`);
        const version = reportedVersion(unpacked);
        if (version !== pin.version) {
            throw new Error(`The archive reports WordPress ${version || 'no version'}, not the pinned ${pin.version}.`);
        }
        writeFileSync(path.join(unpacked, MARKER), `${pin.sha256}\n`);
        rmSync(folder, { recursive: true, force: true });
        mkdirSync(path.dirname(folder), { recursive: true });
        renameSync(unpacked, folder);
    } finally {
        rmSync(staging, { recursive: true, force: true });
    }
    return folder;
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    try {
        const pin = readPin(readFileSync(process.env.IARF_WORDPRESS_PIN || DEFAULT_PIN_FILE, 'utf8'));
        const folder = await fetchCore({
            pin,
            folder: cacheFolder(pin),
            archive: process.env.IARF_WORDPRESS_ARCHIVE || '',
        });
        const line = `WP_CORE_PATH=${folder}`;
        if (process.env.GITHUB_ENV) {
            appendFileSync(process.env.GITHUB_ENV, `${line}\n`);
        } else {
            console.log(`${line}  (export this for local runs)`);
        }
        console.log(`WordPress ${pin.version} is ready at ${folder}.`);
    } catch (error) {
        console.error(`fetch-wordpress-core: ${error.message}`);
        process.exitCode = 1;
    }
}
