#!/usr/bin/env node
// Run every command behind one or more package scripts, a few at a time, and
// report all failures at once.
//
// package.json stays the list of tests: a script that is an `&&` chain is
// taken apart into its commands, following `npm run` and `npm test`, so
// `npm test` (one after another, stopping at the first failure) and
// `node scripts/run-suite.mjs test` run the same commands. Commands that drive
// a browser run in their own lane after the rest, because their timeouts are
// sensitive to load. For the same reason a browser command that fails is run
// once more, alone and with a pause after each step on a page (see
// unhurried-browser.mjs): if it then passes it is reported as flaky and does not
// fail the run. Any other failure stands.
//
// The parts of a chain run in no particular order, so this is for scripts whose
// commands are independent checks, not for one where a later command needs an
// earlier one (a build before a test).
//
// Usage: node scripts/run-suite.mjs [options] <script> [<script> ...]
//   --jobs N           commands at a time outside the browser lane
//   --browser-jobs N   browser commands at a time
//   --only REGEX       run only the commands that match
//   --no-retry         no second run for a failed browser command
//   --list             print the commands and their lanes, run nothing
//
// The local quality gate (scripts/local-quality.py) sets two variables:
//   IARF_GATE_SUITE_SKIP    a JSON list of commands that passed for the same
//                           inputs in an earlier run; they are reported, not run
//   IARF_GATE_SUITE_REPORT  where to write each command's result as JSON

import { spawn } from 'node:child_process';
import { existsSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const root = path.resolve(import.meta.dirname, '..');
const scripts = JSON.parse(readFileSync(path.join(root, 'package.json'), 'utf8')).scripts;
const cores = os.availableParallelism();
const options = {
    jobs: Number(process.env.IARF_SUITE_JOBS) || Math.max(2, Math.min(6, cores - 2)),
    browserJobs: Number(process.env.IARF_SUITE_BROWSER_JOBS) || (cores >= 8 ? 2 : 1),
    timeoutMs: Number(process.env.IARF_SUITE_TIMEOUT_MS) || 15 * 60_000,
    only: null,
    retry: true,
    list: false,
};
const OUTPUT_KEPT = 400; // lines of a failed command shown in the report
// A command opens a browser when it is the Playwright runner or names a script
// that uses Playwright. The script's text decides, not its name.
const PLAYWRIGHT_RUNNER = /^(?:\w+=\S+ )*(?:npx )?playwright\b/;
function opensBrowser(command) {
    if (PLAYWRIGHT_RUNNER.test(command)) return true;
    return command.split(/\s+/).some((word) => {
        if (!/\.(?:mjs|cjs|js|ts)$/.test(word)) return false;
        const file = path.resolve(root, word);
        return existsSync(file) && readFileSync(file, 'utf8').includes('playwright');
    });
}
// A chain is taken apart only when every part stands alone.
const NEEDS_SHELL_STATE = /\|\||[;|]|(^|&&)\s*(cd|export|set)\s/;

const names = [];
const argv = process.argv.slice(2);
for (let index = 0; index < argv.length; index++) {
    const argument = argv[index];
    const value = () => {
        if (index + 1 >= argv.length) throw new Error(`${argument} needs a value`);
        return argv[++index];
    };
    if (argument === '--jobs') options.jobs = positive(value(), argument);
    else if (argument === '--browser-jobs') options.browserJobs = positive(value(), argument);
    else if (argument === '--only') options.only = new RegExp(value());
    else if (argument === '--no-retry') options.retry = false;
    else if (argument === '--list') options.list = true;
    else if (argument.startsWith('--')) throw new Error(`Unknown option ${argument}`);
    else names.push(argument);
}
if (!names.length) throw new Error('Usage: node scripts/run-suite.mjs [options] <script> ...');

function positive(text, name) {
    const number = Number(text);
    if (!Number.isInteger(number) || number < 1) throw new Error(`${name} needs a whole number`);
    return number;
}

function expand(name, stack = []) {
    if (stack.includes(name)) throw new Error(`Script cycle: ${[...stack, name].join(' -> ')}`);
    const command = scripts[name];
    if (!command) throw new Error(`No package script named ${name}`);
    if (NEEDS_SHELL_STATE.test(command)) return [{ script: name, command }];
    return command.split('&&').flatMap((part) => {
        const segment = part.trim();
        const child = /^npm (?:run ([\w:.-]+)|test)$/.exec(segment);
        if (child) return expand(child[1] ?? 'test', [...stack, name]);
        return [{ script: name, command: segment }];
    });
}

const reusable = new Set(
    process.env.IARF_GATE_SUITE_SKIP
        ? JSON.parse(readFileSync(process.env.IARF_GATE_SUITE_SKIP, 'utf8'))
        : [],
);
const seen = new Set();
const units = names
    .flatMap((name) => expand(name))
    .filter((unit) => !seen.has(unit.command) && seen.add(unit.command))
    .filter((unit) => !options.only || options.only.test(unit.command))
    .map((unit) => ({ ...unit, lane: opensBrowser(unit.command) ? 'browser' : 'plain' }));
if (!units.length) throw new Error('No command matches');
const reused = units.filter((unit) => reusable.has(unit.command));

if (options.list) {
    for (const unit of units) console.log(`${unit.lane.padEnd(8)}[${unit.script}] ${unit.command}`);
    console.log(`${units.length} commands`);
    process.exit(0);
}

const env = {
    ...process.env,
    PATH: `${path.join(root, 'node_modules', '.bin')}${path.delimiter}${process.env.PATH}`,
};
const running = new Set();
for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => {
        for (const child of running) killGroup(child, 'SIGTERM');
        process.exit(signal === 'SIGINT' ? 130 : 143);
    });
}

function killGroup(child, signal) {
    try {
        process.kill(-child.pid, signal);
    } catch {
        // The group has already gone.
    }
}

// The second run of a browser command: its pages get time to answer.
const UNHURRIED = {
    NODE_OPTIONS: `${process.env.NODE_OPTIONS ?? ''} --import ${pathToFileURL(path.join(import.meta.dirname, 'unhurried-browser.mjs'))}`,
};

function run(unit, extra = {}) {
    return new Promise((resolve) => {
        const started = performance.now();
        const lines = [];
        let pending = '';
        // Its own process group, so a timeout or Ctrl-C takes its browsers with it.
        const child = spawn('sh', ['-c', unit.command], {
            cwd: root,
            env: { ...env, ...extra },
            stdio: ['ignore', 'pipe', 'pipe'],
            detached: true,
        });
        running.add(child);
        const collect = (chunk) => {
            const parts = (pending + chunk).split('\n');
            pending = parts.pop();
            lines.push(...parts);
            if (lines.length > OUTPUT_KEPT * 2) lines.splice(0, lines.length - OUTPUT_KEPT);
        };
        child.stdout.setEncoding('utf8').on('data', collect);
        child.stderr.setEncoding('utf8').on('data', collect);
        let timedOut = false;
        const timer = setTimeout(() => {
            timedOut = true;
            killGroup(child, 'SIGKILL');
        }, options.timeoutMs);
        const finish = (code, problem) => {
            clearTimeout(timer);
            running.delete(child);
            if (pending) lines.push(pending);
            if (problem) lines.push(problem);
            if (timedOut) lines.push(`[run-suite] stopped after ${options.timeoutMs / 1000} s`);
            resolve({ ok: code === 0 && !timedOut, ms: performance.now() - started, lines });
        };
        child.on('error', (error) => finish(1, String(error)));
        child.on('close', (code, signal) => finish(code ?? 1, signal ? `[signal ${signal}]` : ''));
    });
}

async function pool(items, limit, task) {
    let next = 0;
    const workers = Array.from({ length: Math.min(limit, items.length) }, async () => {
        while (next < items.length) await task(items[next++]);
    });
    await Promise.all(workers);
}

const seconds = (ms) => `${(ms / 1000).toFixed(1)}s`.padStart(7);
const label = (unit) => `[${unit.script}] ${unit.command}`;
const started = performance.now();
const results = new Map();

for (const unit of reused) console.log(`reused          ${label(unit)}`);

async function lane(name, limit) {
    await pool(
        units.filter((unit) => unit.lane === name && !reused.includes(unit)),
        limit,
        async (unit) => {
            const result = await run(unit);
            results.set(unit, result);
            console.log(`${result.ok ? 'ok   ' : 'FAIL '} ${seconds(result.ms)}  ${label(unit)}`);
        },
    );
}
await lane('plain', options.jobs);
await lane('browser', options.browserJobs);

const flaky = [];
const failed = [];
for (const unit of units.filter(
    (candidate) => results.has(candidate) && !results.get(candidate).ok,
)) {
    if (!options.retry || unit.lane !== 'browser') {
        failed.push(unit);
        continue;
    }
    const first = results.get(unit);
    const again = await run(unit, UNHURRIED);
    console.log(
        `${again.ok ? 'ok   ' : 'FAIL '} ${seconds(again.ms)}  again, alone: ${label(unit)}`,
    );
    if (again.ok) flaky.push(unit);
    else failed.push(unit);
    results.set(unit, { ...again, first });
}

const report = (unit, lines) => {
    console.log(`\n----- ${label(unit)}`);
    console.log(lines.slice(-OUTPUT_KEPT).join('\n'));
};
for (const unit of flaky) report(unit, results.get(unit).first.lines);
for (const unit of failed) report(unit, results.get(unit).lines);

const slowest = [...results].sort((a, b) => b[1].ms - a[1].ms).slice(0, 8);
console.log('\nSlowest:');
for (const [unit, result] of slowest) console.log(`  ${seconds(result.ms)}  ${label(unit)}`);

const total = ((performance.now() - started) / 1000).toFixed(0);
const ran = units.length - reused.length;
console.log(
    `\n${names.join(' ')}: ${units.length} commands, ${ran - failed.length - flaky.length} passed, ` +
        `${flaky.length} flaky, ${failed.length} failed, ${reused.length} reused in ${total}s ` +
        `(${options.jobs} at a time, ${options.browserJobs} in the browser lane)`,
);
if (flaky.length) {
    console.log('Flaky (failed, then passed alone):');
    for (const unit of flaky) {
        console.log(`  ${label(unit)}`);
        // An annotation on GitHub; the local gate repeats these lines in its summary.
        console.log(`::warning title=Flaky test::${label(unit)}`);
    }
}
if (process.env.IARF_GATE_SUITE_REPORT) {
    const result = (unit) => {
        if (reused.includes(unit)) return 'reused';
        if (failed.includes(unit)) return 'failed';
        return flaky.includes(unit) ? 'flaky' : 'passed';
    };
    const report = units.map((unit) => ({
        script: unit.script,
        command: unit.command,
        result: result(unit),
    }));
    const target = process.env.IARF_GATE_SUITE_REPORT;
    writeFileSync(`${target}.partial`, `${JSON.stringify(report, null, 1)}\n`);
    renameSync(`${target}.partial`, target);
}
if (failed.length) {
    console.log('Failed:');
    for (const unit of failed) console.log(`  ${label(unit)}`);
    process.exitCode = 1;
}
