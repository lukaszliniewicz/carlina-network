// The modules a page loads before it can draw: the static import graph of each HTML entry.
// Dynamic import() calls and type-only imports are not followed, because they are not loaded
// with the page. A file reached this way must not pull in the whole API barrel, which re-exports
// every API module and so brings the validation library and the admin calls into the start-up
// bundle. Import the client or the module by name instead.
import { existsSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const FRONTEND = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const SCRIPT_EXTENSIONS = new Set(['.ts', '.tsx', '.js', '.jsx', '.mjs']);
const RESOLVE_SUFFIXES = [
    '',
    '.ts',
    '.tsx',
    '.js',
    '.jsx',
    '.mjs',
    '/index.ts',
    '/index.tsx',
    '/index.js',
    '/index.jsx',
];

export const START_UP_FORBIDDEN_FILES = new Map([
    [
        'src/api/index.ts',
        'the API barrel re-exports every API module, zod included: import the client or the module by name',
    ],
]);
export const START_UP_FORBIDDEN_PACKAGES = new Map([
    [
        'zod',
        'the validation library belongs to the screens that validate: keep it out of the start-up bundle',
    ],
]);

const ASSET_SPECIFIER =
    /\.(?:css|scss|svg|png|jpe?g|gif|webp|avif|ico|woff2?|ttf|otf|json|html|md|txt|mp3|mp4|webm|vtt)(?:\?.*)?$/i;
const isFile = (path) => existsSync(path) && statSync(path).isFile();
const toPosix = (path) => path.split(sep).join('/');

export function htmlEntries(root) {
    const entries = [];
    for (const html of ['index.html', 'shell.html', 'search.html', 'early.html']) {
        if (!isFile(join(root, html))) continue;
        const text = readFileSync(join(root, html), 'utf8');
        for (const match of text.matchAll(/<script[^>]*\ssrc="\/(src\/[^"]+)"/g))
            entries.push(match[1]);
    }
    return entries;
}

function resolveSpecifier(root, fromFile, specifier) {
    let base;
    if (specifier.startsWith('@/')) base = join(root, 'src', specifier.slice(2));
    else if (specifier.startsWith('.')) base = resolve(dirname(fromFile), specifier);
    else {
        const parts = specifier.split('/');
        return { packageName: specifier.startsWith('@') ? parts.slice(0, 2).join('/') : parts[0] };
    }
    const found = RESOLVE_SUFFIXES.map((suffix) => base + suffix).find(isFile);
    if (found) return { file: found };
    // Stylesheets and other assets never import the barrel, so they need no walk.
    if (ASSET_SPECIFIER.test(specifier)) return { asset: true };
    throw new Error(`Unresolved import ${specifier} in ${toPosix(relative(root, fromFile))}`);
}

// The specifiers this file loads when it runs: value imports and value re-exports.
function runtimeSpecifiers(sourceFile) {
    const specifiers = [];
    for (const statement of sourceFile.statements) {
        if (ts.isImportDeclaration(statement)) {
            const clause = statement.importClause;
            if (clause?.isTypeOnly) continue;
            const named = clause?.namedBindings;
            const onlyTypes =
                !clause?.name &&
                named !== undefined &&
                ts.isNamedImports(named) &&
                named.elements.length > 0 &&
                named.elements.every((element) => element.isTypeOnly);
            if (onlyTypes) continue;
            specifiers.push(statement.moduleSpecifier.text);
        } else if (ts.isExportDeclaration(statement) && statement.moduleSpecifier) {
            if (statement.isTypeOnly) continue;
            const clause = statement.exportClause;
            if (
                clause &&
                ts.isNamedExports(clause) &&
                clause.elements.length > 0 &&
                clause.elements.every((element) => element.isTypeOnly)
            ) {
                continue;
            }
            specifiers.push(statement.moduleSpecifier.text);
        }
    }
    return specifiers;
}

// Breadth-first from every entry, so each reached module is reported with the shortest chain.
export function checkStartUpImports({
    root = FRONTEND,
    entries = htmlEntries(root),
    forbiddenFiles = START_UP_FORBIDDEN_FILES,
    forbiddenPackages = START_UP_FORBIDDEN_PACKAGES,
} = {}) {
    const parent = new Map();
    const queue = [];
    for (const entry of entries) {
        const file = join(root, entry);
        if (!parent.has(file)) {
            parent.set(file, null);
            queue.push(file);
        }
    }
    const violations = [];
    const packagesSeen = new Map();
    let parsed = 0;
    const chainTo = (file) => {
        const chain = [];
        for (let node = file; node; node = parent.get(node))
            chain.unshift(toPosix(relative(root, node)));
        return chain;
    };
    while (queue.length) {
        const file = queue.shift();
        const rel = toPosix(relative(root, file));
        if (forbiddenFiles.has(rel)) {
            violations.push({ target: rel, reason: forbiddenFiles.get(rel), chain: chainTo(file) });
            continue;
        }
        if (!SCRIPT_EXTENSIONS.has(file.slice(file.lastIndexOf('.')))) continue;
        const kind = file.endsWith('.tsx')
            ? ts.ScriptKind.TSX
            : file.endsWith('.jsx')
              ? ts.ScriptKind.JSX
              : ts.ScriptKind.TS;
        const sourceFile = ts.createSourceFile(
            file,
            readFileSync(file, 'utf8'),
            ts.ScriptTarget.Latest,
            true,
            kind,
        );
        parsed += 1;
        for (const specifier of runtimeSpecifiers(sourceFile)) {
            const target = resolveSpecifier(root, file, specifier);
            if (target.packageName) {
                if (!packagesSeen.has(target.packageName)) {
                    packagesSeen.set(target.packageName, true);
                    if (forbiddenPackages.has(target.packageName)) {
                        violations.push({
                            target: target.packageName,
                            reason: forbiddenPackages.get(target.packageName),
                            chain: [...chainTo(file), specifier],
                        });
                    }
                }
                continue;
            }
            if (target.asset || parent.has(target.file)) continue;
            parent.set(target.file, file);
            queue.push(target.file);
        }
    }
    return { modules: parsed, violations };
}

export function formatViolations(violations) {
    return violations.map(
        (violation) =>
            `${violation.target} is loaded before the page draws (${violation.reason}):\n  ${violation.chain.join(' -> ')}`,
    );
}

const isMain = process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1]);
if (isMain) {
    const { modules, violations } = checkStartUpImports();
    if (violations.length) {
        console.error(formatViolations(violations).join('\n'));
        process.exit(1);
    }
    console.log(
        `Start-up imports: ${modules} modules reached statically, none of the forbidden ones.`,
    );
}
