#!/usr/bin/env node
// Builds the public source tree from a committed ref into an empty directory
// outside the repository, then checks the result. See README.md beside this
// script for the rules.
//
//   node scripts/public-tree/export.mjs <dest-dir> [ref] [--keep-on-failure]
//                                                           export, then check; a
//                                                           failed check removes what
//                                                           it wrote, unless kept
//   node scripts/public-tree/export.mjs --check <dir>       check an exported tree
//
// Content is read from git at the ref, never from the working tree. Only the
// tooling beside this script is read from disk: exclude.txt, allowlist.txt and
// the optional private-patterns.json.
import { execFile } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chmod, lstat, mkdir, readdir, readFile, readlink, rm, symlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);
const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(scriptDir, '..', '..');
const PRIVATE_PATTERNS_PATH = path.join(scriptDir, 'private-patterns.json');
const ONE_MIB = 1024 * 1024;

// The handbook pages. exclude.txt keeps each one with a `!` line; the export names in
// its output each listed page that the ref lacks or that it leaves out, so a gap shows.
export const DOCUMENT_PAGES = [
    'README.md',
    'SECURITY.md',
    'CONTRIBUTING.md',
    'docs/INSTALL.md',
    'docs/ARCHITECTURE.md',
    'docs/SETTINGS.md',
    'docs/TESTING.md',
    'docs/EXTENDING.md',
    'docs/NETWORK_IDENTITY.md',
    'docs/NOTIFICATION_SYSTEM.md',
    'docs/INTERFACE_TRANSLATION.md',
    'docs/CUSTOM_API_ENDPOINTS.md',
    'docs/EVENT_TRANSLATION.md',
    'docs/AUDIENCE_STATISTICS.md',
    'docs/MCP_SERVER.md',
];

// Files over 1 MiB that are assets rather than source. Lock files are the npm
// and Composer locks; the translation catalogues and the route inventory are
// generated or translated text that the tests read whole; the conformance cases
// are the review tool's recorded fixtures.
export const KNOWN_LARGE_PATTERNS = [
    'frontend/package-lock.json',
    'socket-server/package-lock.json',
    'tools/php-quality/composer.lock',
    'wp-content/plugins/iarf-network/languages/*.po',
    'wp-content/plugins/iarf-network/languages/*.pot',
    'wp-content/plugins/iarf-network/config/route-policy-inventory.json',
    'tests/review-v1/fixtures/conformance-cases.json',
];

const LOCK_FILE = /(?:^|\/)(?:package-lock\.json|composer\.lock|yarn\.lock|pnpm-lock\.yaml)$/;

// Private content checks come from private-patterns.json beside this script.
// The exported tree does not carry that file, so there the script prints one
// notice line and runs the generic checks only.
function loadPrivatePatterns() {
    let text;
    try {
        text = readFileSync(PRIVATE_PATTERNS_PATH, 'utf8');
    } catch (error) {
        if (error.code === 'ENOENT') {
            return null;
        }
        throw new Error(`Private content-pattern file is unreadable (${ PRIVATE_PATTERNS_PATH }): ${ error.message }`);
    }
    try {
        return JSON.parse(text);
    } catch (error) {
        throw new Error(`Private content-pattern file is not valid JSON (${ PRIVATE_PATTERNS_PATH }): ${ error.message }`);
    }
}

function compileChecks(entries, field) {
    if (!Array.isArray(entries)) {
        throw new Error(`Private content-pattern field "${ field }" must be an array.`);
    }
    return entries.map((check) => {
        if (!check || typeof check.id !== 'string' || typeof check.kind !== 'string' || typeof check.source !== 'string') {
            throw new Error(`Every entry in private content-pattern field "${ field }" needs an id, a kind and a source.`);
        }
        // No global flag: a global regex keeps its position between tests and would
        // miss a later line.
        return { ...check, regex: new RegExp(check.source, (check.flags ?? '').replace('g', '')) };
    });
}

const PRIVATE = loadPrivatePatterns();
const PRIVATE_AVAILABLE = PRIVATE !== null;
const PRIVATE_NOTICE = PRIVATE_AVAILABLE
    ? null
    : 'Private content-pattern file scripts/public-tree/private-patterns.json is not present; running generic public-tree checks only.';
const PRIVATE_FAILING_CHECKS = compileChecks(PRIVATE?.checks ?? [], 'checks');
// Report-only checks name the organisation in prose. They are listed with their
// places and never fail the export.
const PRIVATE_REPORT_CHECKS = compileChecks(PRIVATE?.reports ?? [], 'reports');

const HOME_CHECKS = [
    { id: 'home', kind: '/home/ path', regex: /\/home\/[A-Za-z0-9._-]+/ },
    { id: 'home', kind: 'Windows home path', regex: /\b[A-Za-z]:\\Users\\[A-Za-z0-9._-]+/ },
    { id: 'home', kind: 'macOS home path', regex: /\/Users\/[A-Za-z0-9._-]+/ },
    // A named user's tilde path (~someone/...). A bare ~/ names no one.
    { id: 'home', kind: 'tilde home path', regex: /(?:^|[\s'":=])~[A-Za-z][A-Za-z0-9._-]*\// },
];

// Long hexadecimal or base64 runs: keys, tokens and digests pasted into code.
// The runs come from a plain scan, not from a pattern with lookaheads, which
// would rescan a long minified line from every position. Lock files are exempt
// (their integrity hashes are the point); other occurrences need a reviewed
// entry in allowlist.txt.
function hasLongHexRun(line) {
    return [...line.matchAll(/[0-9A-Za-z]{40,}/g)].some((match) => /^[0-9a-fA-F]+$/.test(match[0]));
}

function hasLongBase64Run(line) {
    return [...line.matchAll(/[0-9A-Za-z+\/]{40,}={0,2}/g)].some((match) => {
        const body = match[0].replace(/=+$/, '');
        return /[0-9]/.test(body) && /[A-Z]/.test(body) && /[a-z]/.test(body);
    });
}

const SECRET_CHECKS = [
    { id: 'secret', kind: 'long hexadecimal literal', test: hasLongHexRun },
    { id: 'secret', kind: 'long base64 literal', test: hasLongBase64Run },
];

export const NO_EXEMPTION = Object.freeze({ all: false, ids: new Set() });

// Rules from exclude.txt, in order. A later rule wins, and a line starting with
// ! puts a path back in, as in a .gitignore file.
export function parseExcludeRules(text) {
    const rules = [];
    for (const raw of text.split('\n')) {
        const line = raw.split('#')[0].trim();
        if (!line) {
            continue;
        }
        const negate = line.startsWith('!');
        rules.push({ pattern: negate ? line.slice(1) : line, negate });
    }
    return rules;
}

export function makeExcludePredicate(rules) {
    return (relPath) => {
        let excluded = false;
        for (const rule of rules) {
            if (matchesPattern(rule.pattern, relPath)) {
                excluded = !rule.negate;
            }
        }
        return excluded;
    };
}

// allowlist.txt: a line starting with ! exempts a path from every content
// check (only the checker and its detection fixtures). Any other line is a
// check id, then a path pattern: the path is exempt from that check only.
export function parseAllowlist(text) {
    const fullyExempt = [];
    const idExempt = [];
    for (const raw of text.split('\n')) {
        const line = raw.split('#')[0].trim();
        if (!line) {
            continue;
        }
        if (line.startsWith('!')) {
            fullyExempt.push(line.slice(1));
            continue;
        }
        const [id, ...rest] = line.split(/\s+/);
        const pattern = rest.join(' ');
        if (!id || !pattern) {
            throw new Error(`Allow-list line needs a check id and a path pattern: ${ line }`);
        }
        idExempt.push({ id, pattern });
    }
    return { fullyExempt, idExempt };
}

export function exemptionsFor(relPath, allow) {
    return {
        all: allow.fullyExempt.some((pattern) => matchesPattern(pattern, relPath)),
        ids: new Set(allow.idExempt.filter((entry) => matchesPattern(entry.pattern, relPath)).map((entry) => entry.id)),
    };
}

function segmentToRegExpSource(segment) {
    let source = '';
    for (const char of segment) {
        if (char === '*') {
            source += '[^/]*';
        } else if (char === '?') {
            source += '[^/]';
        } else {
            source += char.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }
    }
    return source;
}

// A pattern without a slash matches a basename (or, with a trailing slash, a
// directory name) at any depth. A pattern with a slash matches from the root;
// ** matches across segments.
export function matchesPattern(pattern, relPath) {
    const dirOnly = pattern.endsWith('/');
    const body = dirOnly ? pattern.slice(0, -1) : pattern;
    if (!body.includes('/')) {
        const regex = new RegExp(`^${ segmentToRegExpSource(body) }$`);
        const segments = relPath.split('/');
        const candidates = dirOnly ? segments.slice(0, -1) : [segments[segments.length - 1]];
        return candidates.some((segment) => regex.test(segment));
    }
    const source = body
        .split('/')
        .map((segment) => (segment === '**' ? '.*' : segmentToRegExpSource(segment)))
        .join('/');
    const regex = new RegExp(`^${ source }${ dirOnly ? '(?:/.*)?$' : '$' }`);
    return regex.test(relPath);
}

// Personal email addresses must not appear in the public tree. The verdict
// depends on the domain, so this is not a plain regex check. Reserved domains
// and file names that look like addresses (image densities) are not addresses.
const RESERVED_EMAIL_DOMAINS = ['example.com', 'example.org', 'example.net'];
const RESERVED_EMAIL_SUFFIXES = ['.test', '.invalid', '.example', '.localhost', '.local'];
const FILE_EXTENSION_TLDS = new Set([
    'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico', 'css', 'js', 'mjs', 'ts',
    'json', 'md', 'txt', 'html', 'htm', 'pdf', 'zip', 'gz', 'woff', 'woff2', 'ttf', 'eot',
    'php', 'py', 'sh', 'yml', 'yaml', 'po', 'pot', 'xml', 'neon', 'ps1',
]);

export function isReservedEmailDomain(domain) {
    const lowered = domain.toLowerCase();
    return RESERVED_EMAIL_DOMAINS.some((reserved) => lowered === reserved || lowered.endsWith(`.${ reserved }`))
        || RESERVED_EMAIL_SUFFIXES.some((suffix) => lowered.endsWith(suffix));
}

export function isEmailExemptPath(relPath) {
    const segments = relPath.split('/');
    const base = segments[segments.length - 1];
    if (LOCK_FILE.test(relPath)) {
        return true;
    }
    // Licence notices reproduce upstream licence texts, which carry their
    // authors' published contact addresses. They are public texts, not private
    // addresses.
    if (/\.LICENSE\.txt$/i.test(base) || /^THIRD[-_]PARTY/i.test(base)) {
        return true;
    }
    return segments.some((segment) => segment.toLowerCase() === 'licenses');
}

// The address-like tokens of one line, found by looking either side of each @
// (a bounded scan, so a long line stays linear). A domain must end in letters.
function emailTokens(line) {
    const tokens = [];
    let at = line.indexOf('@');
    while (at >= 0) {
        let start = at;
        while (start > 0 && at - start < 256 && /[A-Za-z0-9._%+-]/.test(line[start - 1])) {
            start--;
        }
        let end = at + 1;
        while (end < line.length && end - at < 256 && /[A-Za-z0-9.-]/.test(line[end])) {
            end++;
        }
        const domain = line.slice(at + 1, end).replace(/[.-]+$/, '');
        if (start < at && /^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/.test(domain)) {
            tokens.push(`${ line.slice(start, at) }@${ domain }`);
        }
        at = line.indexOf('@', at + 1);
    }
    return tokens;
}

function emailHitLines(lines, relPath) {
    const hits = [];
    lines.forEach((line, index) => {
        if (!line.includes('@')) {
            return;
        }
        for (const token of emailTokens(line)) {
            if (/@\d+x/i.test(token)) {
                continue;
            }
            // Gettext header placeholders in catalogues are not contact addresses.
            if (/\.(?:pot|po)$/i.test(relPath)
                && ((token === 'LL@li.org' && /Language-Team:\s*LANGUAGE\s*<LL@li\.org>/.test(line))
                    || (token === 'EMAIL@ADDRESS' && /Last-Translator:\s*FULL NAME\s*<EMAIL@ADDRESS>/.test(line)))) {
                continue;
            }
            const domain = token.slice(token.indexOf('@') + 1).toLowerCase();
            const tld = domain.slice(domain.lastIndexOf('.') + 1);
            if (FILE_EXTENSION_TLDS.has(tld)) {
                continue;
            }
            if (!isReservedEmailDomain(domain)) {
                hits.push(index + 1);
                break;
            }
        }
    });
    return hits;
}

// The 1-based numbers of the lines that match. A matcher is a regular expression
// or a function of the line.
function hitLines(lines, matcher) {
    const matches = typeof matcher === 'function' ? matcher : (line) => matcher.test(line);
    const hits = [];
    lines.forEach((line, index) => {
        if (matches(line)) {
            hits.push(index + 1);
        }
    });
    return hits;
}

// Drops POT entries whose source references all match an excluded path, keeping
// reference-less entries (the header) and a trailing newline.
export function filterPotForPublicTree(text, isExcluded) {
    const entries = [];
    let lines = [];
    const flush = () => {
        if (lines.length) {
            entries.push(lines.join('\n'));
        }
        lines = [];
    };
    for (const line of text.split('\n')) {
        if (line === '') {
            flush();
        } else {
            lines.push(line);
        }
    }
    flush();
    const kept = [];
    for (const entry of entries) {
        const references = [];
        for (const line of entry.split('\n')) {
            if (!line.startsWith('#:')) {
                continue;
            }
            for (const token of line.slice(2).trim().split(/\s+/).filter(Boolean)) {
                references.push(token.replace(/:\d+$/, ''));
            }
        }
        if (references.length > 0 && references.every((reference) => isExcluded(reference))) {
            continue;
        }
        kept.push(entry);
    }
    return kept.length ? `${ kept.join('\n\n') }\n` : '';
}

// Failing findings for one text file. Exempt checks are skipped per check id.
export function scanText(relPath, text, exempt = NO_EXEMPTION) {
    if (exempt.all) {
        return [];
    }
    const lines = text.split('\n');
    const failures = [];
    const add = (id, kind, hits) => {
        if (hits.length && !exempt.ids.has(id)) {
            failures.push({ path: relPath, kind, lines: hits });
        }
    };
    for (const check of [...HOME_CHECKS, ...PRIVATE_FAILING_CHECKS]) {
        add(check.id, check.kind, hitLines(lines, check.regex));
    }
    if (!LOCK_FILE.test(relPath)) {
        for (const check of SECRET_CHECKS) {
            add(check.id, check.kind, hitLines(lines, check.test));
        }
    }
    if (!isEmailExemptPath(relPath)) {
        add('email', 'email address', emailHitLines(lines, relPath));
    }
    return failures;
}

// Report-only places that name the organisation, with their lines.
export function scanReports(relPath, text, exempt = NO_EXEMPTION) {
    if (exempt.all) {
        return [];
    }
    const lines = text.split('\n');
    return PRIVATE_REPORT_CHECKS
        .map((check) => ({ path: relPath, kind: check.kind, lines: hitLines(lines, check.regex) }))
        .filter((entry) => entry.lines.length);
}

// The private checks, applied to a path or a message, with each match replaced by
// the check's kind, so that a report never prints the value it refuses. A name
// spelled with hyphens or dots is found too: the copy with separators read as spaces
// keeps every position, so the mask lands on the real characters.
export function maskPrivate(text) {
    const spelled = text.replace(/[-_./]/g, ' ');
    const spans = [];
    for (const check of PRIVATE_FAILING_CHECKS) {
        const flags = check.regex.flags.includes('g') ? check.regex.flags : `${ check.regex.flags }g`;
        for (const candidate of [text, spelled]) {
            for (const found of candidate.matchAll(new RegExp(check.regex.source, flags))) {
                spans.push({ start: found.index, end: found.index + found[0].length, kind: check.kind });
            }
        }
    }
    if (!spans.length) {
        return text;
    }
    spans.sort((a, b) => a.start - b.start || b.end - a.end);
    let masked = '';
    let cursor = 0;
    for (const span of spans) {
        if (span.start >= cursor) {
            masked += `${ text.slice(cursor, span.start) }[${ span.kind }]`;
            cursor = span.end;
        }
    }
    return masked + text.slice(cursor);
}

// A file name that carries a private value fails the export. Only a full exemption
// lets such a name through; the report shows the masked path.
export function scanNames(relPath, exempt = NO_EXEMPTION) {
    if (exempt.all || maskPrivate(relPath) === relPath) {
        return [];
    }
    return [{ path: relPath, kind: 'private value in the file name', lines: [] }];
}

// Binary files are not read as text, but their bytes can carry a host or a name, in
// metadata for instance. The private checks run over the bytes read as UTF-8, Latin-1
// and UTF-16LE. The report gives the kind only, never the bytes or their lines.
export function scanPrivateBytes(relPath, buffer, exempt = NO_EXEMPTION) {
    if (exempt.all) {
        return [];
    }
    const found = new Set();
    for (const encoding of ['utf8', 'latin1', 'utf16le']) {
        const lines = buffer.toString(encoding).split('\n');
        for (const check of PRIVATE_FAILING_CHECKS) {
            if (!exempt.ids.has(check.id) && !found.has(check.kind) && lines.some((line) => check.regex.test(line))) {
                found.add(check.kind);
            }
        }
    }
    return [...found].map((kind) => ({ path: relPath, kind: `${ kind } in a binary file`, lines: [] }));
}

// Extensions whose bytes are never scanned as text. Every other file is decoded
// (UTF-16 BOM files included) and scanned.
export const BINARY_EXTENSIONS = new Set([
    'bin', 'eot', 'gif', 'gz', 'ico', 'icns', 'jpeg', 'jpg', 'mp3', 'mp4', 'otf',
    'pdf', 'png', 'tgz', 'ttf', 'wav', 'webp', 'woff', 'woff2', 'zip',
]);

function decodeText(buffer) {
    if (buffer.length >= 2 && buffer[0] === 0xff && buffer[1] === 0xfe) {
        return new TextDecoder('utf-16le').decode(buffer);
    }
    if (buffer.length >= 2 && buffer[0] === 0xfe && buffer[1] === 0xff) {
        return new TextDecoder('utf-16be').decode(buffer);
    }
    return buffer.toString('utf8');
}

export function isKnownLarge(relPath) {
    return KNOWN_LARGE_PATTERNS.some((pattern) => matchesPattern(pattern, relPath));
}

export async function scanTree(rootDir, relFiles, rules) {
    const failures = [];
    const reports = [];
    const counts = [];
    for (const relPath of [...relFiles].sort()) {
        const exempt = exemptionsFor(relPath, rules.allow);
        failures.push(...scanNames(relPath, exempt));
        if (rules.isExcluded(relPath)) {
            failures.push({ path: relPath, kind: 'excluded path present', lines: [] });
            continue;
        }
        const absolute = path.join(rootDir, relPath);
        const info = await lstat(absolute);
        if (info.isSymbolicLink()) {
            // Refuse absolute targets and targets that resolve outside the tree; scan
            // the target string, which is what would be published, and never follow it.
            const target = await readlink(absolute);
            if (path.isAbsolute(target)) {
                failures.push({ path: relPath, kind: `absolute symlink (${ target })`, lines: [] });
            } else {
                const resolved = path.resolve(rootDir, path.dirname(relPath), target);
                const relative = path.relative(path.resolve(rootDir), resolved);
                if (relative.startsWith('..') || path.isAbsolute(relative)) {
                    failures.push({ path: relPath, kind: `symlink escapes tree (${ target })`, lines: [] });
                }
            }
            failures.push(...scanText(relPath, target, exempt));
            continue;
        }
        if (info.size > ONE_MIB && !isKnownLarge(relPath)) {
            failures.push({ path: relPath, kind: `file over 1 MiB (${ Math.round(info.size / 1024) } KiB)`, lines: [] });
        }
        const extension = path.extname(relPath).slice(1).toLowerCase();
        if (BINARY_EXTENSIONS.has(extension)) {
            failures.push(...scanPrivateBytes(relPath, await readFile(absolute), exempt));
            continue;
        }
        const text = decodeText(await readFile(absolute));
        failures.push(...scanText(relPath, text, exempt));
        reports.push(...scanReports(relPath, text, exempt));
        const occurrences = (text.match(/iarf/gi) || []).length;
        if (occurrences) {
            counts.push({ path: relPath, count: occurrences, allowListed: exempt.all || exempt.ids.size > 0 });
        }
    }
    counts.sort((a, b) => b.count - a.count || a.path.localeCompare(b.path));
    return { failures, reports, counts };
}

// A path token named by a script or a workflow step, resolved against the
// directory the command runs in. Only tokens that look like repository paths
// count: they contain a slash or end in a source extension. Options, URLs,
// variables, action references (with @), npm script names and the files that
// installs create (vendor and node_modules folders, which are not committed)
// do not.
const PATH_EXTENSION = /\.(?:[cm]?[jt]sx?|php|py|sh|ps1|json|neon|xml|ya?ml|stub|txt|md|pot|po|spec|ts)$/i;
const INSTALLED_SEGMENTS = new Set(['node_modules', 'vendor']);

export function sourcePathOf(baseDir, token) {
    let clean = token.replace(/^['"`]+|['"`]+$/g, '');
    if (clean.includes('=')) {
        clean = clean.slice(clean.lastIndexOf('=') + 1);
    }
    if (!clean || clean.startsWith('-') || /[$`(){}@<>|]/.test(clean) || clean.includes('://')) {
        return null;
    }
    if (!(clean.includes('/') || PATH_EXTENSION.test(clean))) {
        return null;
    }
    if (clean.split('/').some((segment) => INSTALLED_SEGMENTS.has(segment))) {
        return null;
    }
    const joined = path.posix.normalize(path.posix.join(baseDir || '.', clean)).replace(/\/$/, '');
    if (joined === '..' || joined.startsWith('../') || path.posix.isAbsolute(joined)) {
        return null;
    }
    return joined;
}

// The segments of a script with the directory each one runs in: a `cd` moves
// the base for the segments after it, as npm runs the whole script in one shell.
function segmentsWithBase(packageDir, text) {
    let base = packageDir || '.';
    return splitScriptSegments(text).map((segment) => {
        const tokens = segmentTokens(segment.text);
        if (tokens[0] === 'cd' && tokens[1]) {
            base = path.posix.normalize(path.posix.join(base, tokens[1]));
        }
        return { ...segment, tokens, base };
    });
}

// The npm script that a segment runs through `npm run <name>` or `npm test`.
function npmRunTarget(tokens) {
    for (let i = 0; i < tokens.length; i++) {
        if (tokens[i] !== 'npm') {
            continue;
        }
        if (tokens[i + 1] === 'test') {
            return 'test';
        }
        let j = i + 1;
        while (tokens[j] && tokens[j] === '-s') {
            j++;
        }
        if (tokens[j] === 'run' && tokens[j + 1]) {
            return tokens[j + 1];
        }
    }
    return null;
}

function splitScriptSegments(text) {
    const parts = String(text).split(/(\|\||&&|;)/);
    const segments = [];
    for (let i = 0; i < parts.length; i += 2) {
        segments.push({ text: parts[i].trim(), separator: parts[i + 1] || '' });
    }
    return segments;
}

function segmentTokens(segmentText) {
    return segmentText.split(/\s+/).filter(Boolean);
}

const SCRIPT_RUNNERS = new Set(['bash', 'node', 'php', 'pwsh', 'python3', 'sh']);

function segmentIsOnlyRunner(tokens) {
    const rest = tokens.filter((token) => !/^[A-Za-z_][A-Za-z0-9_]*=/.test(token));
    return rest.length > 0 && rest.every((token) => SCRIPT_RUNNERS.has(token.replace(/^['"`]+|['"`]+$/g, '')) || token.startsWith('-'));
}

// Returns the package.json findings: a path that resolves to nothing in the tree,
// and an npm run of a script the package does not define.
export function findMissingScriptPaths(pkg, packageDir, exists, manifest) {
    const failures = [];
    const scripts = pkg && typeof pkg === 'object' ? (pkg.scripts ?? {}) : {};
    for (const [name, text] of Object.entries(scripts)) {
        if (typeof text !== 'string') {
            continue;
        }
        for (const segment of segmentsWithBase(packageDir, text)) {
            const target = npmRunTarget(segment.tokens);
            if (target && !(target in scripts)) {
                failures.push({ path: manifest, kind: `package.json script "${ name }" runs missing npm script "${ target }"`, lines: [] });
            }
            for (const token of segment.tokens) {
                const rel = sourcePathOf(segment.base, token);
                if (rel !== null && !exists(rel)) {
                    failures.push({ path: manifest, kind: `package.json script "${ name }" names missing path ${ rel }`, lines: [] });
                }
            }
        }
    }
    return failures;
}

// The script text with every excluded path removed, and the scripts that are
// left with nothing to run dropped. npm scripts that only call a dropped script
// go too, until nothing changes.
export function rewritePackageJson(pkg, packageDir, isExcluded) {
    const rewritten = JSON.parse(JSON.stringify(pkg ?? {}));
    if (!rewritten.scripts || typeof rewritten.scripts !== 'object') {
        return rewritten;
    }
    const isExcludedToken = (base, token) => {
        const rel = sourcePathOf(base, token);
        return rel !== null && isExcluded(rel);
    };
    const joinSegments = (segments) => segments
        .map((segment, index) => (index < segments.length - 1 ? `${ segment.text } ${ segment.separator === ';' ? ';' : segment.separator }` : segment.text))
        .join(' ');
    for (const [name, text] of Object.entries(rewritten.scripts)) {
        if (typeof text !== 'string') {
            continue;
        }
        const kept = [];
        for (const segment of segmentsWithBase(packageDir, text)) {
            const tokens = segment.tokens.filter((token) => !isExcludedToken(segment.base, token));
            if (!tokens.length || segmentIsOnlyRunner(tokens)) {
                continue;
            }
            kept.push({ text: tokens.join(' '), separator: segment.separator || '&&' });
        }
        if (!kept.length) {
            delete rewritten.scripts[name];
            continue;
        }
        rewritten.scripts[name] = joinSegments(kept);
    }
    let changed = true;
    while (changed) {
        changed = false;
        for (const [name, text] of Object.entries(rewritten.scripts)) {
            const kept = [];
            for (const segment of splitScriptSegments(text)) {
                const target = npmRunTarget(segmentTokens(segment.text));
                if (target && !(target in rewritten.scripts)) {
                    changed = true;
                    continue;
                }
                kept.push({ text: segment.text, separator: segment.separator || '&&' });
            }
            if (!kept.length) {
                delete rewritten.scripts[name];
                changed = true;
                continue;
            }
            rewritten.scripts[name] = joinSegments(kept);
        }
    }
    return rewritten;
}

// Workflow steps: every path-like token in the file is resolved from the repository
// root and from each working directory the workflow names. A token that resolves
// to nothing under any of them is a missing file.
export function findMissingWorkflowPaths(text, manifest, exists) {
    const failures = [];
    const bases = new Set(['.']);
    for (const match of text.matchAll(/working-directory:\s*['"]?([^'"\s#]+)/g)) {
        bases.add(match[1].replace(/\/$/, ''));
    }
    text.split('\n').forEach((line, index) => {
        // A line with a ${{ expression names matrix or context values, not files.
        if (line.includes('${{')) {
            return;
        }
        for (const token of line.trim().split(/\s+/)) {
            const candidates = [...bases].map((base) => sourcePathOf(base, token)).filter((rel) => rel !== null);
            // The release workflow collects its files in dist/, a folder no checkout holds.
            if (candidates.some((rel) => rel === 'dist' || rel.startsWith('dist/'))) {
                continue;
            }
            if (candidates.length && !candidates.some((rel) => exists(rel))) {
                failures.push({ path: manifest, kind: `workflow step names missing path ${ candidates[0] }`, lines: [index + 1] });
            }
        }
    });
    return failures;
}

// Workflow steps are blocks that start with "      - " under a job's steps. A
// command line that names an excluded path leaves the step; a run step with no
// command left goes with it, so the public workflow names only files it has.
// Other steps and the rest of the file are kept as they are.
function stepEnds(line) {
    return /^ {6}- /.test(line) || (line.trim() !== '' && /^ {0,4}\S/.test(line));
}

function rewriteStep(block, isExcluded) {
    const hadRun = block.some((line) => /^ {8}run:/.test(line));
    const namesExcluded = (line) => !/^ {6}- name:|^ {8}name:/.test(line)
        && line.split(/\s+/).some((token) => {
            const rel = sourcePathOf('.', token);
            return rel !== null && isExcluded(rel);
        });
    const kept = block.filter((line) => !namesExcluded(line));
    if (kept.length === block.length) {
        return block;
    }
    const runBody = kept.some((line, index) => {
        if (/^ {8}run:\s*\S/.test(line) && !/^ {8}run:\s*[|>]/.test(line)) {
            return true;
        }
        return index > 0 && /^ {10,}\S/.test(line) && kept.slice(0, index).some((prior) => /^ {8}run:/.test(prior));
    });
    if (hadRun && !runBody) {
        return null;
    }
    return kept;
}

export function rewriteWorkflow(text, isExcluded) {
    const lines = text.split('\n');
    const out = [];
    let index = 0;
    while (index < lines.length) {
        if (!/^ {6}- /.test(lines[index])) {
            out.push(lines[index]);
            index++;
            continue;
        }
        let end = index + 1;
        while (end < lines.length && !stepEnds(lines[end])) {
            end++;
        }
        const rewritten = rewriteStep(lines.slice(index, end), isExcluded);
        if (rewritten) {
            out.push(...rewritten);
        }
        index = end;
    }
    return out.join('\n');
}

// A relative link in an exported Markdown page must lead to something in the export, and a
// link to a heading of the same page must name one. Code spans and fenced blocks hold text,
// not links. Heading anchors follow GitHub: lower case, no punctuation, spaces as hyphens,
// and a repeated heading gets -1, -2 and so on.
const FENCE = /^ {0,3}(`{3,}|~{3,})(.*)$/;

function markdownLines(text) {
    const lines = [];
    let fence = null;
    text.split('\n').forEach((line, index) => {
        const opener = line.match(FENCE);
        if (fence) {
            if (opener && opener[1][0] === fence[0] && opener[1].length >= fence.length && opener[2].trim() === '') {
                fence = null;
            }
            return;
        }
        if (opener) {
            fence = opener[1];
            return;
        }
        lines.push({ number: index + 1, raw: line, prose: line.replace(/`[^`]*`/g, ' ') });
    });
    return lines;
}

function markdownAnchors(lines) {
    const anchors = new Set();
    const repeats = new Map();
    for (const { raw } of lines) {
        const heading = raw.match(/^ {0,3}#{1,6}\s+(.*?)\s*#*\s*$/);
        const anchor = heading && heading[1]
            .replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1')
            .replace(/`/g, '')
            .toLowerCase()
            .replace(/[^\p{L}\p{N}\p{M} _-]/gu, '')
            .replace(/ /g, '-');
        if (!anchor) {
            continue;
        }
        const repeat = repeats.get(anchor) ?? 0;
        repeats.set(anchor, repeat + 1);
        anchors.add(repeat ? `${ anchor }-${ repeat }` : anchor);
    }
    return anchors;
}

// The destinations of a line's links and pictures, its href and src attributes, and a
// reference definition. A title after the destination is not part of it.
function markdownDestinations(prose) {
    const found = [...prose.matchAll(/\]\(\s*<?([^)\s>]*)/g)].map((match) => match[1]);
    found.push(...[...prose.matchAll(/\b(?:href|src)\s*=\s*"([^"]*)"/gi)].map((match) => match[1]));
    const definition = prose.match(/^ {0,3}\[[^\]]+\]:\s*<?(\S+?)>?(?:\s|$)/);
    if (definition) {
        found.push(definition[1]);
    }
    return found;
}

function safeDecode(text) {
    try {
        return decodeURIComponent(text);
    } catch {
        return text;
    }
}

// The file and the fragment of a relative destination; null for an address with a scheme.
function localDestination(destination) {
    if (/^[a-z][a-z0-9+.-]*:/i.test(destination) || destination.startsWith('//')) {
        return null;
    }
    const hash = destination.indexOf('#');
    const file = hash === -1 ? destination : destination.slice(0, hash);
    const fragment = hash === -1 ? '' : destination.slice(hash + 1);
    return { file: safeDecode(file), fragment: safeDecode(fragment) };
}

// The export path that a file link names, counted from the page that holds the link;
// null when the path leaves the export.
function exportPathOf(fromRel, file) {
    const base = file.startsWith('/') ? '.' : path.posix.dirname(fromRel);
    const joined = path.posix.normalize(path.posix.join(base, file)).replace(/\/+$/, '');
    if (joined === '..' || joined.startsWith('../') || path.posix.isAbsolute(joined)) {
        return null;
    }
    return joined;
}

export function findBrokenMarkdownLinks(text, relPath, exists) {
    const lines = markdownLines(text);
    const anchors = markdownAnchors(lines);
    const broken = new Map();
    const note = (kind, number) => broken.set(kind, [...(broken.get(kind) ?? []), number]);
    for (const { number, prose } of lines) {
        for (const destination of markdownDestinations(prose)) {
            const target = localDestination(destination);
            if (!target) {
                continue;
            }
            if (target.file === '') {
                if (target.fragment && !anchors.has(target.fragment)) {
                    note(`link to #${ target.fragment }, which is no heading of this page`, number);
                }
                continue;
            }
            const rel = exportPathOf(relPath, target.file);
            if (rel === null || (rel !== '.' && !exists(rel))) {
                note(`link to ${ target.file }, which the export does not hold`, number);
            }
        }
    }
    return [...broken].map(([kind, found]) => ({ path: relPath, kind, lines: [...new Set(found)] }));
}

export async function checkManifests(rootDir, relFiles) {
    const failures = [];
    const fileSet = new Set(relFiles);
    const exists = (rel) => {
        if (rel.includes('*')) {
            return relFiles.some((file) => matchesPattern(rel, file));
        }
        return fileSet.has(rel) || relFiles.some((file) => file.startsWith(`${ rel }/`));
    };
    for (const rel of relFiles.filter((file) => path.posix.basename(file) === 'package.json')) {
        let pkg;
        try {
            pkg = JSON.parse(await readFile(path.join(rootDir, rel), 'utf8'));
        } catch {
            failures.push({ path: rel, kind: 'package.json is not valid JSON', lines: [] });
            continue;
        }
        failures.push(...findMissingScriptPaths(pkg, path.posix.dirname(rel), exists, rel));
    }
    for (const rel of relFiles.filter((file) => /^\.github\/workflows\/[^/]+\.ya?ml$/.test(file))) {
        failures.push(...findMissingWorkflowPaths(await readFile(path.join(rootDir, rel), 'utf8'), rel, exists));
    }
    for (const rel of relFiles.filter((file) => path.posix.extname(file).toLowerCase() === '.md')) {
        let text;
        try {
            text = await readFile(path.join(rootDir, rel), 'utf8');
        } catch {
            continue; // not a readable file, so there is no page to check
        }
        failures.push(...findBrokenMarkdownLinks(text, rel, exists));
    }
    return failures;
}

export function formatReport({ failures, reports, counts }) {
    const lines = [];
    if (failures.length) {
        lines.push(`Export checks FAILED (${ failures.length } finding(s)):`);
        for (const failure of failures) {
            const where = failure.lines.length ? ` (lines ${ failure.lines.join(', ') })` : '';
            lines.push(`  ${ maskPrivate(failure.path) }: ${ maskPrivate(failure.kind) }${ where }`);
        }
    } else {
        const checked = [
            'no excluded paths',
            'home paths (POSIX, Windows, macOS, tilde-user)',
            'long hexadecimal or base64 literals outside lock files',
            'email addresses',
            'files over 1 MiB',
            'package.json scripts and workflow steps naming missing paths',
            'absolute or escaping symlinks',
            ...(PRIVATE_AVAILABLE ? ['private names, groups, hosts, server accounts and personal addresses in text, file names and binary files'] : []),
        ];
        lines.push(`Export checks passed: ${ checked.join('; ') }.`);
    }
    lines.push('');
    lines.push('Organisation names (report only; each place with its lines):');
    if (!reports.length) {
        lines.push('  none');
    }
    for (const entry of reports) {
        lines.push(`  ${ maskPrivate(entry.path) }: ${ maskPrivate(entry.kind) } (lines ${ entry.lines.join(', ') })`);
    }
    lines.push(`Total: ${ reports.reduce((sum, entry) => sum + entry.lines.length, 0) } place(s) in ${ new Set(reports.map((entry) => entry.path)).size } file(s).`);
    lines.push('');
    lines.push('iarf / IARF occurrence report (report only):');
    if (!counts.length) {
        lines.push('  none');
    }
    for (const entry of counts) {
        lines.push(`  ${ maskPrivate(entry.path) }: ${ entry.count }${ entry.allowListed ? ' (allow-listed)' : '' }`);
    }
    const total = counts.reduce((sum, entry) => sum + entry.count, 0);
    lines.push(`Total: ${ total } occurrence(s) in ${ counts.length } file(s).`);
    return lines.join('\n');
}

async function git(args, options = {}) {
    const { stdout } = await execFileAsync('git', ['-C', repoRoot, ...args], { maxBuffer: 256 * 1024 * 1024, ...options });
    return stdout;
}

async function listRefFiles(commit) {
    const raw = await git(['ls-tree', '-r', '-z', commit]);
    return raw
        .split('\0')
        .filter(Boolean)
        .map((entry) => {
            const tab = entry.indexOf('\t');
            const [mode, type] = entry.slice(0, tab).split(' ');
            return { mode, type, path: entry.slice(tab + 1) };
        })
        .filter((entry) => entry.type === 'blob');
}

async function writeRefFile(commit, entry, destDir) {
    const target = path.join(destDir, entry.path);
    await mkdir(path.dirname(target), { recursive: true });
    const content = await execFileAsync('git', ['-C', repoRoot, 'show', `${ commit }:${ entry.path }`], { maxBuffer: 256 * 1024 * 1024, encoding: 'buffer' });
    if (entry.mode === '120000') {
        await symlink(content.stdout.toString('utf8'), target);
        return;
    }
    await writeFile(target, content.stdout);
    await chmod(target, entry.mode === '100755' ? 0o755 : 0o644);
}

async function walkFiles(dir, prefix = '') {
    const entries = await readdir(dir, { withFileTypes: true });
    const files = [];
    for (const entry of entries.sort((a, b) => a.name.localeCompare(b.name))) {
        if (entry.name === '.git') {
            continue;
        }
        const rel = prefix ? `${ prefix }/${ entry.name }` : entry.name;
        if (entry.isDirectory()) {
            files.push(...await walkFiles(path.join(dir, entry.name), rel));
        } else if (entry.isFile() || entry.isSymbolicLink()) {
            files.push(rel);
        }
    }
    return files;
}

async function loadRules() {
    const [excludeText, allowText] = await Promise.all([
        readFile(path.join(scriptDir, 'exclude.txt'), 'utf8'),
        readFile(path.join(scriptDir, 'allowlist.txt'), 'utf8').catch(() => ''),
    ]);
    const excludeRules = parseExcludeRules(excludeText);
    return {
        isExcluded: makeExcludePredicate(excludeRules),
        allow: parseAllowlist(allowText),
    };
}

async function checkTree(dir, rules) {
    const files = await walkFiles(dir);
    const report = await scanTree(dir, files, rules);
    report.failures.push(...await checkManifests(dir, files));
    return { files, report };
}

// The coverage guard lists the tests that no workflow runs, each on its own line with
// the reason. The public copy drops the lines for tests that it does not carry, so the
// guard names no file that is not there.
export function rewriteCoverageList(text, isExcluded) {
    return text
        .split('\n')
        .filter((line) => {
            const named = line.match(/^\s*\['([^']+)',/);
            return !(named && isExcluded(named[1]));
        })
        .join('\n');
}

async function main() {
    const args = process.argv.slice(2);
    const rules = await loadRules();
    if (PRIVATE_NOTICE) {
        console.log(PRIVATE_NOTICE);
    }

    if (args[0] === '--check') {
        const dir = args[1] ? path.resolve(args[1]) : '';
        if (!dir) {
            console.error('Usage: export.mjs --check <dir>');
            process.exitCode = 2;
            return;
        }
        const { report } = await checkTree(dir, rules);
        console.log(formatReport(report));
        process.exitCode = report.failures.length ? 1 : 0;
        return;
    }

    // A failed check refuses the export: what it wrote is removed, unless the caller
    // asks to keep it for inspection.
    const keepOnFailure = args.includes('--keep-on-failure');
    const [destArg, ref = 'HEAD'] = args.filter((arg) => arg !== '--keep-on-failure');
    if (!destArg) {
        console.error('Usage: export.mjs <dest-dir> [ref] [--keep-on-failure]');
        process.exitCode = 2;
        return;
    }
    const destDir = path.resolve(destArg);
    if (destDir === repoRoot || destDir.startsWith(repoRoot + path.sep)) {
        console.error(`Refusing to export inside the working tree: ${ destDir }`);
        process.exitCode = 2;
        return;
    }
    const existing = await readdir(destDir).catch(() => null);
    if (existing && existing.length) {
        console.error(`Destination is not empty: ${ destDir }`);
        process.exitCode = 2;
        return;
    }
    const commit = (await git(['rev-parse', '--verify', `${ ref }^{commit}`])).trim();
    const entries = await listRefFiles(commit);
    const kept = entries.filter((entry) => !rules.isExcluded(entry.path));

    await mkdir(destDir, { recursive: true });
    for (let index = 0; index < kept.length; index += 16) {
        await Promise.all(kept.slice(index, index + 16).map((entry) => writeRefFile(commit, entry, destDir)));
    }

    for (const entry of kept.filter((item) => item.path.endsWith('.pot'))) {
        const potPath = path.join(destDir, entry.path);
        await writeFile(potPath, filterPotForPublicTree(await readFile(potPath, 'utf8'), rules.isExcluded));
    }
    for (const entry of kept.filter((item) => path.posix.basename(item.path) === 'package.json')) {
        const pkgPath = path.join(destDir, entry.path);
        const text = await readFile(pkgPath, 'utf8');
        const rewritten = rewritePackageJson(JSON.parse(text), path.posix.dirname(entry.path), rules.isExcluded);
        // The file keeps its indentation, which the format check of the public tree reads.
        await writeFile(pkgPath, `${ JSON.stringify(rewritten, null, /^[ \t]+/m.exec(text)?.[0] ?? 2) }\n`);
        console.log(`Rewrote ${ maskPrivate(entry.path) } scripts that named excluded paths.`);
    }

    for (const entry of kept.filter((item) => /^\.github\/workflows\/[^/]+\.ya?ml$/.test(item.path))) {
        const workflowPath = path.join(destDir, entry.path);
        const before = await readFile(workflowPath, 'utf8');
        const after = rewriteWorkflow(before, rules.isExcluded);
        if (after !== before) {
            await writeFile(workflowPath, after);
            console.log(`Rewrote ${ maskPrivate(entry.path) }: removed ${ before.split('\n').length - after.split('\n').length } line(s) of steps that name excluded paths.`);
        }
    }

    const coverageGuard = kept.find((item) => item.path === 'scripts/check-test-coverage.mjs');
    if (coverageGuard) {
        const guardPath = path.join(destDir, coverageGuard.path);
        const before = await readFile(guardPath, 'utf8');
        const after = rewriteCoverageList(before, rules.isExcluded);
        if (after !== before) {
            await writeFile(guardPath, after);
            console.log(`Rewrote ${ coverageGuard.path }: removed ${ before.split('\n').length - after.split('\n').length } line(s) that list excluded tests.`);
        }
    }

    const keptPaths = new Set(kept.map((entry) => entry.path));
    const missingPages = DOCUMENT_PAGES.filter((page) => !keptPaths.has(page));
    console.log(missingPages.length
        ? `Document pages not exported from ${ ref }: ${ missingPages.join(', ') }.`
        : `All ${ DOCUMENT_PAGES.length } document pages are in the export.`);

    const { files, report } = await checkTree(destDir, rules);
    console.log(`Exported ${ kept.length } file(s) from ${ ref } (${ commit.slice(0, 12) }) to ${ destDir }; excluded ${ entries.length - kept.length } file(s).`);
    console.log(formatReport(report));
    console.log(`Files in the export: ${ files.length }.`);
    if (report.failures.length && !keepOnFailure) {
        for (const entry of await readdir(destDir)) {
            await rm(path.join(destDir, entry), { recursive: true, force: true });
        }
        console.log(`Export refused: ${ report.failures.length } finding(s). The written files were removed; run again with --keep-on-failure to keep them for inspection.`);
    }
    process.exitCode = report.failures.length ? 1 : 0;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    await main().catch((error) => {
        console.error(`public-tree export: ${ error.message }`);
        process.exitCode = 1;
    });
}
