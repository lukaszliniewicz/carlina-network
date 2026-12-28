import { readFile, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';

import { collectStaticAssets, measureStaticAssets } from './bundle-report.mjs';
import { parseGeneratedPrecache } from './precache-report.mjs';

const root = path.resolve(import.meta.dirname, '..');
const defaultDist = path.join(root, 'dist');
const budgetFile = path.join(import.meta.dirname, 'bundle-budgets.json');
const originalJavaScriptBudgets = new Map([
    ['index.html', 850 * 1024],
    // 520 until Network 1.1.874: the guard against losing unsaved text, which every page needs.
    // 538 until 1.1.878: search says why it found nothing, and questions keep typed text.
    ['shell.html', 555 * 1024],
    ['search.html', 100 * 1024],
]);
const originalSingleJavaScriptBudget = 1500 * 1024;

function errorMessage(error) {
    return error instanceof Error ? error.message : String(error);
}

function parseArguments(args) {
    const options = { dist: defaultDist, reportJson: null };

    for (let index = 0; index < args.length; index += 1) {
        const argument = args[index];
        if (argument !== '--dist' && argument !== '--report-json') {
            throw new Error(`Unknown argument: ${argument}`);
        }

        const value = args[index + 1];
        if (value === undefined || value === '' || value.startsWith('--')) {
            throw new Error(`Missing value for ${argument}`);
        }
        index += 1;

        if (argument === '--dist') {
            options.dist = path.resolve(process.cwd(), value);
        } else {
            options.reportJson = path.resolve(process.cwd(), value);
        }
    }

    return options;
}

function isRecord(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function validateCeilings(ceilings, label) {
    if (!isRecord(ceilings)) throw new Error(`${label} must define JavaScript and CSS ceilings`);

    for (const type of ['javascript', 'css']) {
        const values = ceilings[type];
        if (!isRecord(values)) throw new Error(`${label}.${type} ceilings are missing`);
        for (const metric of ['rawBytes', 'gzipBytes']) {
            if (!Number.isSafeInteger(values[metric]) || values[metric] < 0) {
                throw new Error(`${label}.${type}.${metric} must be a non-negative integer`);
            }
        }
    }
}

function validateBudgets(budgets) {
    if (!isRecord(budgets) || budgets.schema !== 1) {
        throw new Error('bundle-budgets.json must use schema 1');
    }
    if (!Number.isSafeInteger(budgets.singleJavaScriptRawBytes)) {
        throw new Error('bundle-budgets.json singleJavaScriptRawBytes must be an integer');
    }
    if (budgets.singleJavaScriptRawBytes !== originalSingleJavaScriptBudget) {
        throw new Error(
            'bundle-budgets.json must preserve the existing 1500 KiB single-JavaScript cap',
        );
    }
    if (!isRecord(budgets.entries) || !isRecord(budgets.routes)) {
        throw new Error('bundle-budgets.json must define entries and routes objects');
    }

    for (const [entry, ceilings] of Object.entries(budgets.entries)) {
        validateCeilings(ceilings, `entries.${entry}`);
    }
    for (const [entry, originalBudget] of originalJavaScriptBudgets) {
        if (!Object.hasOwn(budgets.entries, entry)) {
            throw new Error(`bundle-budgets.json is missing the existing ${entry} entry`);
        }
        if (budgets.entries[entry].javascript.rawBytes !== originalBudget) {
            throw new Error(
                `bundle-budgets.json must preserve the existing ${entry} JavaScript raw-byte cap`,
            );
        }
    }

    for (const [name, route] of Object.entries(budgets.routes)) {
        if (!isRecord(route) || typeof route.key !== 'string') {
            throw new Error(`routes.${name} must define a manifest key`);
        }
        if (
            !Array.isArray(route.alreadyLoaded) ||
            route.alreadyLoaded.some((key) => typeof key !== 'string')
        ) {
            throw new Error(`routes.${name}.alreadyLoaded must be an array of manifest keys`);
        }
        validateCeilings(route, `routes.${name}`);
    }
}

async function readJson(file, label) {
    let source;
    try {
        source = await readFile(file, 'utf8');
    } catch (error) {
        throw new Error(`Cannot read ${label}: ${errorMessage(error)}`);
    }

    try {
        return JSON.parse(source);
    } catch (error) {
        throw new Error(`Cannot parse ${label}: ${errorMessage(error)}`);
    }
}

function findRichTextEditorKey(manifest) {
    const candidates = Object.entries(manifest)
        .filter(([key, record]) => {
            const sourceMatch =
                typeof record?.src === 'string' && record.src.endsWith('RichTextEditor.tsx');
            const sourceKeyMatch =
                key === 'RichTextEditor.tsx' || key.endsWith('/RichTextEditor.tsx');
            return sourceMatch || sourceKeyMatch || /^_RichTextEditor-.*\.js$/.test(key);
        })
        .map(([key]) => key);

    if (candidates.length === 0) {
        throw new Error('RichTextEditor manifest key is missing');
    }
    if (candidates.length > 1) {
        throw new Error(`RichTextEditor manifest key is ambiguous: ${candidates.join(', ')}`);
    }
    return candidates[0];
}

function localPrecacheFile(urlValue, dist) {
    if (typeof urlValue !== 'string' || urlValue.length === 0) {
        throw new Error('precache URL is empty');
    }

    const url = new URL(urlValue, 'https://precache.invalid/');
    if (url.origin !== 'https://precache.invalid') {
        throw new Error(`precache URL is external: ${urlValue}`);
    }

    let rawPath = urlValue.split(/[?#]/, 1)[0];
    const scheme = rawPath.indexOf('://');
    if (scheme >= 0) {
        const pathStart = rawPath.indexOf('/', scheme + 3);
        rawPath = pathStart < 0 ? '/' : rawPath.slice(pathStart);
    }
    let decodedRawPath;
    try {
        decodedRawPath = decodeURIComponent(rawPath);
    } catch {
        throw new Error(`precache URL has invalid escaping: ${urlValue}`);
    }
    if (decodedRawPath.includes('\\') || decodedRawPath.includes('\0')) {
        throw new Error(`precache URL has an unsafe path: ${urlValue}`);
    }
    const rawSegments = decodedRawPath.replace(/^\/+/, '').split('/');
    if (rawSegments.some((segment) => segment === '' || segment === '.' || segment === '..')) {
        throw new Error(`precache URL has an unsafe path: ${urlValue}`);
    }

    let decodedPath;
    try {
        decodedPath = decodeURIComponent(url.pathname);
    } catch {
        throw new Error(`precache URL has invalid escaping: ${urlValue}`);
    }
    const marker = '/frontend/dist/';
    const markerIndex = decodedPath.lastIndexOf(marker);
    const relativePath =
        markerIndex >= 0
            ? decodedPath.slice(markerIndex + marker.length)
            : decodedPath.replace(/^\/+/, '');
    const segments = relativePath.split('/');
    if (
        relativePath.length === 0 ||
        /^[a-zA-Z]:/.test(relativePath) ||
        segments.some((segment) => segment === '' || segment === '.' || segment === '..')
    ) {
        throw new Error(`precache URL cannot be mapped safely under dist: ${urlValue}`);
    }

    const absolutePath = path.resolve(dist, ...segments);
    const relativeToDist = path.relative(dist, absolutePath);
    if (
        relativeToDist === '' ||
        relativeToDist === '..' ||
        relativeToDist.startsWith(`..${path.sep}`) ||
        path.isAbsolute(relativeToDist)
    ) {
        throw new Error(`precache URL escapes dist: ${urlValue}`);
    }
    return relativeToDist;
}

async function measurePrecache(dist, readAsset) {
    try {
        const source = await readFile(path.join(dist, 'sw.js'), 'utf8');
        const entries = parseGeneratedPrecache(source);
        const files = new Set(entries.map((entry) => localPrecacheFile(entry.url, dist)));
        let rawBytes = 0;
        for (const file of [...files].sort()) {
            try {
                rawBytes += (await readAsset(file)).byteLength;
            } catch (error) {
                throw new Error(`precache asset is unavailable (${file}): ${errorMessage(error)}`);
            }
        }
        return { files: files.size, rawBytes };
    } catch (error) {
        return { status: 'not measured', reason: errorMessage(error) };
    }
}

function formatKiB(bytes) {
    return `${(bytes / 1024).toFixed(1)} KiB`;
}

function printMeasurement(label, measurement, ceilings, editorReachable) {
    const formatPair = (kind, metric) =>
        `${formatKiB(measurement[kind][metric])}/${formatKiB(ceilings[kind][metric])}`;
    console.log(
        `${label}: JS raw ${formatPair('javascript', 'rawBytes')}, gzip ${formatPair('javascript', 'gzipBytes')}; ` +
            `CSS raw ${formatPair('css', 'rawBytes')}, gzip ${formatPair('css', 'gzipBytes')}; ` +
            `RichTextEditor=${editorReachable}`,
    );
}

// A ceiling sits a little above the measured size, so only a material change trips it.
function ceilingFor(bytes) {
    return Math.ceil((bytes + Math.max(2048, bytes * 0.03)) / 1024) * 1024;
}

function collectCeilingFailures(label, measurement, ceilings, failures) {
    for (const type of ['javascript', 'css']) {
        for (const metric of ['rawBytes', 'gzipBytes']) {
            const measured = measurement[type][metric];
            if (measured > ceilings[type][metric]) {
                failures.push(
                    `${label} ${type} ${metric} is ${measured}, above ${ceilings[type][metric]}` +
                        ` (if the growth is meant, the ceiling by the policy is ${ceilingFor(measured)})`,
                );
            }
        }
    }
}

async function main() {
    const options = parseArguments(process.argv.slice(2));
    const budgets = await readJson(budgetFile, 'bundle-budgets.json');
    validateBudgets(budgets);

    const manifest = await readJson(
        path.join(options.dist, '.vite', 'manifest.json'),
        'Vite manifest',
    );
    if (!isRecord(manifest)) throw new Error('Vite manifest must be an object');

    const assetContents = new Map();
    const readAsset = async (file) => {
        if (!assetContents.has(file)) {
            assetContents.set(file, await readFile(path.join(options.dist, file)));
        }
        return assetContents.get(file);
    };
    const failures = [];
    const report = {
        schema: 1,
        compression:
            'sum of gzipSync per asset (default settings); estimate, not observed transfer',
        entries: {},
        routes: {},
        optionalEditorReachability: { entries: {}, routes: {} },
        precache: null,
    };
    const entryAssets = new Map();
    const routeAssets = new Map();

    for (const [entry, ceilings] of Object.entries(budgets.entries)) {
        const measurement = await measureStaticAssets(manifest, entry, readAsset);
        report.entries[entry] = measurement;
        entryAssets.set(entry, collectStaticAssets(manifest, entry).javascript);
        collectCeilingFailures(entry, measurement, ceilings, failures);
    }

    for (const [name, route] of Object.entries(budgets.routes)) {
        const measurement = await measureStaticAssets(
            manifest,
            route.key,
            readAsset,
            route.alreadyLoaded,
        );
        report.routes[name] = {
            key: route.key,
            alreadyLoaded: [...route.alreadyLoaded],
            ...measurement,
        };
        routeAssets.set(name, collectStaticAssets(manifest, route.key).javascript);
        collectCeilingFailures(`route ${name}`, measurement, route, failures);
    }

    const editorKey = findRichTextEditorKey(manifest);
    const editorClosure = collectStaticAssets(manifest, editorKey).javascript;
    const editorAsset = manifest[editorKey]?.file;
    if (typeof editorAsset !== 'string' || !editorClosure.includes(editorAsset)) {
        throw new Error(
            `RichTextEditor manifest entry has no static JavaScript file: ${editorKey}`,
        );
    }
    const isEditorReachable = (files) => files.includes(editorAsset);
    for (const [entry, files] of entryAssets) {
        report.optionalEditorReachability.entries[entry] = isEditorReachable(files);
    }
    for (const [name, files] of routeAssets) {
        report.optionalEditorReachability.routes[name] = isEditorReachable(files);
    }

    const uniqueJavaScriptFiles = new Set();
    for (const key of Object.keys(manifest)) {
        if (typeof manifest[key]?.file !== 'string' || !manifest[key].file.endsWith('.js'))
            continue;
        for (const file of collectStaticAssets(manifest, key).javascript) {
            uniqueJavaScriptFiles.add(file);
        }
    }

    let largestChunk = { file: null, bytes: 0 };
    for (const file of [...uniqueJavaScriptFiles].sort()) {
        const bytes = (await stat(path.join(options.dist, file))).size;
        if (bytes > largestChunk.bytes) largestChunk = { file, bytes };
        if (bytes > budgets.singleJavaScriptRawBytes) {
            failures.push(
                `${file} is ${bytes} bytes, above the ${budgets.singleJavaScriptRawBytes}-byte single-JavaScript cap`,
            );
        }
    }

    report.precache = await measurePrecache(options.dist, readAsset);

    if (options.reportJson !== null) {
        await writeFile(options.reportJson, `${JSON.stringify(report, null, 2)}\n`, 'utf8');
    }

    for (const [entry, measurement] of Object.entries(report.entries)) {
        printMeasurement(
            entry,
            measurement,
            budgets.entries[entry],
            report.optionalEditorReachability.entries[entry],
        );
    }
    for (const [name, route] of Object.entries(report.routes)) {
        printMeasurement(
            `route ${name} (${route.key})`,
            route,
            budgets.routes[name],
            report.optionalEditorReachability.routes[name],
        );
    }
    console.log(
        `single JavaScript: ${uniqueJavaScriptFiles.size} unique files, largest ${largestChunk.file ?? '(none)'} ` +
            `${formatKiB(largestChunk.bytes)} / ${formatKiB(budgets.singleJavaScriptRawBytes)}`,
    );
    if (report.precache.status === 'not measured') {
        console.log(`precache: not measured (${report.precache.reason})`);
    } else {
        console.log(
            `precache: ${report.precache.files} files, ${report.precache.rawBytes} raw bytes`,
        );
    }

    if (failures.length > 0) {
        console.error(`Bundle budgets failed:\n- ${failures.join('\n- ')}`);
        process.exitCode = 1;
    } else {
        console.log('Bundle budgets passed.');
    }
}

main().catch((error) => {
    console.error(`Bundle budget failed: ${errorMessage(error)}`);
    process.exitCode = 1;
});
