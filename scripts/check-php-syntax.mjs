import { execFile, execFileSync } from 'node:child_process';
import os from 'node:os';
import { promisify } from 'node:util';

const lint = promisify(execFile);
// Syntax-check first-party source only; never execute a plugin or deployment.
const files = [...new Set(
    execFileSync('git', ['ls-files', '--cached', '--others', '--exclude-standard', '-z', '--', '*.php'], { encoding: 'utf8' })
        .split('\0').filter(Boolean)
        .filter(file => !/(^|\/)(vendor|node_modules|build|dist|graphify-out)\//.test(file)),
)].sort();
let failed = 0;
let next = 0;
// One `php -l` per file, because PHP before 8.3 takes a single file; several at
// a time, because a thousand files one after another take minutes.
async function worker() {
    while (next < files.length) {
        const file = files[next++];
        try {
            const { stderr } = await lint('php', ['-l', file]);
            if (stderr) process.stderr.write(stderr);
        } catch (error) {
            failed++;
            console.error(`${error.stdout ?? ''}${error.stderr ?? ''}`.trim() || `${file}: ${error.message}`);
        }
    }
}
await Promise.all(Array.from({ length: os.availableParallelism() }, worker));
console.log(`PHP syntax: ${files.length} files, ${failed} failures`);
if (failed || files.length === 0) process.exitCode = 1;
