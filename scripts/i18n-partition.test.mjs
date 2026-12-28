// The members app's translations, split into parts: a message a route's modules use is in the core or in that route's
// part, a message in a part is used by that part's modules alone, and every message is held exactly once.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { createRequire } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const require = createRequire(path.join(ROOT, 'frontend/package.json'));
const ts = require('typescript');
const { enumerate, expectedJedEntries, partitionCatalogue, reachableFiles, resolveImport } = await import(
    pathToFileURL(path.join(ROOT, 'scripts/i18n.mjs')).href
);

const SRC = path.join(ROOT, 'frontend/src');
const aliases = [['@/', `${SRC}/`]];
const files = [];
const walk = (dir) => {
    for (const name of fs.readdirSync(dir)) {
        const full = path.join(dir, name);
        if (fs.statSync(full).isDirectory()) {
            if (name !== '__tests__') walk(full);
        } else if (/\.(ts|tsx|js|jsx)$/.test(name) && !/\.test\.ts$/.test(name)) {
            files.push(full);
        }
    }
};
walk(SRC);
const report = { dynamic: [], wrappers: [], foreign: [] };
const callsByFile = new Map();
for (const file of files) {
    const rel = path.relative(ROOT, file);
    callsByFile.set(rel, enumerate(ts, fs.readFileSync(file, 'utf8'), rel, 'iarf-network', report));
}
const entry = path.join(SRC, 'main.tsx');
const routesFile = path.join(SRC, 'shared/navigation/routePreloads.tsx');
const split = partitionCatalogue(ts, ROOT, entry, aliases, routesFile, callsByFile);
const keysOf = (calls) => new Set(expectedJedEntries(calls).keys());
const coreKeys = keysOf(split.core);
const partKeys = new Map([...split.parts].map(([name, calls]) => [name, keysOf(calls)]));
const routeLoaders = [...fs.readFileSync(routesFile, 'utf8').matchAll(/import\(\s*['"]([^'"]+)['"]\s*\)/g)].map((m) => m[1]);
const routeRootFile = (specifier) => {
    const base = path.join(SRC, specifier.replace(/^@\//, ''));
    return ['.tsx', '.ts', '.jsx', '.js', '/index.tsx', '/index.ts']
        .map((suffix) => base + suffix)
        .find((candidate) => fs.existsSync(candidate));
};
// Translation calls that run while a module evaluates: a call written at its top level, or a helper it calls there that
// makes one. Helpers are followed through the names they call, within their file and across named imports and
// re-exports; a namespace import and a method on an object are not followed. A helper in a core file is left out,
// because core loads before any route.
const TRANSLATE_CALLS = new Set(['__', '_x', '_n', '_nx']);
const DEFERRED_SCOPES = new Set([
    ts.SyntaxKind.ArrowFunction,
    ts.SyntaxKind.FunctionExpression,
    ts.SyntaxKind.FunctionDeclaration,
    ts.SyntaxKind.MethodDeclaration,
    ts.SyntaxKind.Constructor,
    ts.SyntaxKind.GetAccessor,
    ts.SyntaxKind.SetAccessor,
]);
// True when no function, and no instance field, encloses the node, so it runs while the module evaluates.
const runsAtLoad = (node) => {
    for (let parent = node.parent; parent && !ts.isSourceFile(parent); parent = parent.parent) {
        if (DEFERRED_SCOPES.has(parent.kind)) return false;
        if (ts.isPropertyDeclaration(parent) && !parent.modifiers?.some((m) => m.kind === ts.SyntaxKind.StaticKeyword)) return false;
    }
    return true;
};
const moduleIndex = new Map();
const indexModule = (rel) => {
    if (!moduleIndex.has(rel)) {
        const file = path.join(ROOT, rel);
        const source = ts.createSourceFile(rel, fs.readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true);
        const index = { helpers: new Map(), links: new Map(), loadCalls: [] };
        for (const statement of source.statements) {
            if (ts.isFunctionDeclaration(statement) && statement.name) index.helpers.set(statement.name.text, statement);
            if (ts.isVariableStatement(statement)) {
                for (const { name, initializer } of statement.declarationList.declarations) {
                    if (ts.isIdentifier(name) && initializer && (ts.isArrowFunction(initializer) || ts.isFunctionExpression(initializer))) {
                        index.helpers.set(name.text, initializer);
                    }
                }
            }
            const named = ts.isImportDeclaration(statement)
                ? statement.importClause?.namedBindings
                : ts.isExportDeclaration(statement)
                  ? statement.exportClause
                  : undefined;
            const target = statement.moduleSpecifier && resolveImport(file, statement.moduleSpecifier.text, aliases);
            if (target && named && 'elements' in named) {
                for (const element of named.elements) {
                    index.links.set(element.name.text, { from: path.relative(ROOT, target), name: (element.propertyName ?? element.name).text });
                }
            }
        }
        const visit = (node) => {
            if (ts.isCallExpression(node) && ts.isIdentifier(node.expression) && runsAtLoad(node)) {
                const line = source.getLineAndCharacterOfPosition(node.getStart(source)).line + 1;
                index.loadCalls.push({ callee: node.expression.text, line });
            }
            ts.forEachChild(node, visit);
        };
        visit(source);
        moduleIndex.set(rel, index);
    }
    return moduleIndex.get(rel);
};
const core = new Set([...split.coreFiles].map((file) => path.relative(ROOT, file)));
// Whether calling `name` from module `rel` runs a translation call, directly or through the helpers it calls.
const reachesTranslation = (rel, name, visited = new Set()) => {
    if (TRANSLATE_CALLS.has(name)) return true;
    if (core.has(rel)) return false;
    const key = `${rel}#${name}`;
    if (visited.has(key)) return false;
    visited.add(key);
    const index = indexModule(rel);
    const helper = index.helpers.get(name);
    if (helper) {
        // Only the calls the helper makes when it is called: a function it returns or stores runs later, when it is called.
        const callees = new Set();
        const collect = (node) => {
            if (DEFERRED_SCOPES.has(node.kind)) return;
            if (ts.isCallExpression(node) && ts.isIdentifier(node.expression)) callees.add(node.expression.text);
            ts.forEachChild(node, collect);
        };
        if (helper.body) collect(helper.body);
        return [...callees].some((callee) => reachesTranslation(rel, callee, visited));
    }
    const link = index.links.get(name);
    return link ? reachesTranslation(link.from, link.name, visited) : false;
};

test('the parts are the features the routes load, and every message is held once', () => {
    const everyKey = keysOf([...reachableFiles(ts, ROOT, entry, aliases)].flatMap((rel) => callsByFile.get(rel) ?? []));
    const held = [coreKeys, ...partKeys.values()].reduce((count, keys) => count + keys.size, 0);
    assert.equal(held, everyKey.size, 'core and parts hold each message exactly once');
    for (const name of partKeys.keys()) assert.match(name, /^[a-z]+$/);
    assert.ok(partKeys.size >= 6, `expected feature parts, got ${[...partKeys.keys()].join(' ')}`);
});

test('every message a route’s modules use is in the core or in that route’s part', () => {
    assert.ok(routeLoaders.length >= 50, `expected the route loaders, found ${routeLoaders.length}`);
    for (const specifier of routeLoaders) {
        const rootFile = routeRootFile(specifier);
        assert.ok(rootFile, `route file for ${specifier}`);
        const feature = /features\/([^/]+)\//.exec(specifier)?.[1];
        assert.ok(feature && partKeys.has(feature), `${specifier} is a part of the catalogue`);
        for (const rel of reachableFiles(ts, ROOT, rootFile, aliases)) {
            for (const key of keysOf(callsByFile.get(rel) ?? [])) {
                assert.ok(
                    coreKeys.has(key) || partKeys.get(feature).has(key),
                    `“${key}” used by ${rel} is in neither the core nor the ${feature} part`,
                );
            }
        }
    }
});

test('a start-up file that imports a route module directly stops the compile and names the file', () => {
    const tree = fs.mkdtempSync(path.join(os.tmpdir(), 'i18n-partition-'));
    try {
        const write = (rel, text) => {
            fs.mkdirSync(path.dirname(path.join(tree, rel)), { recursive: true });
            fs.writeFileSync(path.join(tree, rel), text);
        };
        write('src/main.tsx', "import './App';\n");
        write('src/App.tsx', "import { Groups } from './features/groups/pages/Groups';\nexport const App = Groups;\n");
        write('src/shared/navigation/routePreloads.tsx', "export const groups = () => import('@/features/groups/pages/Groups');\n");
        write('src/features/groups/pages/Groups.tsx', 'export const Groups = () => null;\n');
        const src = path.join(tree, 'src');
        assert.throws(
            () =>
                partitionCatalogue(
                    ts,
                    tree,
                    path.join(src, 'main.tsx'),
                    [['@/', `${src}/`]],
                    path.join(src, 'shared/navigation/routePreloads.tsx'),
                    new Map(),
                ),
            /src\/App\.tsx imports the route module src\/features\/groups\/pages\/Groups\.tsx directly/,
        );
    } finally {
        fs.rmSync(tree, { recursive: true, force: true });
    }
});

test('no module a route loads alone calls a translation function while it evaluates', () => {
    // inPart starts a route's part and its module together, so a translation call made while the module evaluates can run
    // before the part's messages are there. The call belongs inside a function, which runs when the screen renders.
    const offenders = new Set();
    for (const specifier of routeLoaders) {
        for (const rel of reachableFiles(ts, ROOT, routeRootFile(specifier), aliases)) {
            if (core.has(rel) || !/\.[jt]sx?$/.test(rel)) continue;
            for (const { callee, line } of indexModule(rel).loadCalls) {
                if (reachesTranslation(rel, callee)) offenders.add(`${rel}:${line} ${callee}()`);
            }
        }
    }
    assert.deepEqual([...offenders], [], 'translation calls that run while a route-only module evaluates');
});
