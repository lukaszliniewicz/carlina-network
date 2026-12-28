import { readdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const packageJson = JSON.parse(await readFile(path.join(root, 'package.json'), 'utf8'));
const output = process.argv[2];
if (!output) throw new Error('Usage: node scripts/test-inventory.mjs <report.json>');
async function filesIn(relative) {
    const entries = await readdir(path.join(root, relative), { withFileTypes: true });
    const nested = await Promise.all(
        entries.map((entry) =>
            entry.isDirectory()
                ? filesIn(path.posix.join(relative, entry.name))
                : /\.(?:test|spec)\.(?:mjs|js|ts|tsx)$/.test(entry.name)
                  ? [path.posix.join(relative, entry.name)]
                  : [],
        ),
    );
    return nested.flat();
}
const files = (await Promise.all(['tests', 'scripts', 'e2e/tests'].map(filesIn))).flat().sort();
const direct = new Map(files.map((file) => [file, []]));
for (const [name, command] of Object.entries(packageJson.scripts)) {
    for (const file of files) if (command.includes(file)) direct.get(file).push(name);
}
// These runners use Playwright config selection, rather than literal file arguments.
for (const file of files.filter((file) => file.startsWith('e2e/tests/'))) {
    direct.get(file).push('test:e2e');
    if (
        [
            'course-workspace.smoke.spec.ts',
            'sidebar-performance.spec.ts',
            'translation-draft.spec.ts',
            'learning-telemetry.spec.ts',
            'push-reconciliation.spec.ts',
        ].includes(path.basename(file))
    )
        direct.get(file).push('test:e2e:reliability');
}
function expand(name, stack = []) {
    if (stack.includes(name))
        throw new Error(`Package runner cycle: ${[...stack, name].join(' -> ')}`);
    const command = packageJson.scripts[name];
    if (!command) throw new Error(`Missing package script ${name}`);
    // scripts/run-suite.mjs runs the package scripts it is given by name.
    const suite = /\brun-suite\.mjs((?: +[\w:.-]+)+)/.exec(command);
    const children = [
        ...[...command.matchAll(/\bnpm run ([\w:-]+)|\bnpm test\b/g)].map(
            (match) => match[1] || 'test',
        ),
        ...(suite ? suite[1].trim().split(/ +/) : []),
    ];
    return [name, ...children.flatMap((child) => expand(child, [...stack, name]))];
}
const aggregate = expand('test');
const ciScripts = [
    'quality',
    'test',
    'test:performance',
    'test:production-build',
    'test:mermaid-build',
    'test:catalogue-loading-browser',
    'test:viewer-editing-loading-browser',
    'test:member-profile-loading-browser',
    'test:e2e:reliability',
    'test:format-policy',
];
const ciReachable = ciScripts.flatMap((name) => expand(name));
const rows = [];
for (const file of files) {
    const source = await readFile(path.join(root, file), 'utf8');
    const browser = /from ['"](?:@playwright\/test|playwright)['"]|page\.goto\(/.test(source);
    const sourceText = /readFileSync|file_get_contents|assert\.(?:match|doesNotMatch)\(/.test(
        source,
    );
    const runners = [...new Set(direct.get(file))].sort();
    rows.push({
        file,
        directRunners: runners,
        aggregateInvocations: aggregate.filter((name) => runners.includes(name)).length,
        ciInvocations: ciReachable.filter((name) => runners.includes(name)).length,
        level: browser
            ? 'browser fixture (inspect provider/database boundary)'
            : sourceText
              ? 'source guard or mixed (heuristic)'
              : 'behavior candidate (heuristic)',
        namedInvariants: [...source.matchAll(/\btest\(\s*['"]([^'"\n]+)['"]/g)].map(
            (match) => match[1],
        ),
        disposition: 'unreviewed unless listed in TEST_AND_QUALITY_MAP.md',
        durationMs: null,
        durationNote:
            'Per-file process duration not measured; suite durations retained separately.',
    });
}
const report = {
    schema: 1,
    method: 'Static package graph with explicit Playwright selection. Literal test names and level are heuristics; not a repository-wide relevance verdict. CI roots reflect quality.yml; update this list when CI selection changes.',
    ciScripts,
    total: rows.length,
    aggregateFiles: rows.filter((row) => row.aggregateInvocations > 0).length,
    ciFiles: rows.filter((row) => row.ciInvocations > 0).length,
    files: rows,
};
await writeFile(path.resolve(output), JSON.stringify(report, null, 2) + '\n');
console.log(
    `Frontend test inventory: ${report.total} files; aggregate ${report.aggregateFiles}; CI ${report.ciFiles}.`,
);
