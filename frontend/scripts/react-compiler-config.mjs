import { mkdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import babel from '@rolldown/plugin-babel';
import { reactCompilerPreset } from '@vitejs/plugin-react';

const FILES = [
    'src/features/lms/pages/CourseCatalog/index.tsx',
    'src/features/lms/pages/CourseCatalog/CourseGrid.tsx',
];
const PACKAGES = [
    'babel-plugin-react-compiler',
    '@vitejs/plugin-react',
    '@rolldown/plugin-babel',
    '@babel/core',
    'react',
    'vite',
];
const EVENT_FIELDS = [
    'kind',
    'fnName',
    'fnLoc',
    'memoSlots',
    'memoBlocks',
    'memoValues',
    'prunedMemoBlocks',
    'prunedMemoValues',
];

function copySerializable(target, source, fields) {
    for (const key of fields) {
        try {
            const encoded = JSON.stringify(source?.[key]);
            if (encoded !== undefined) target[key] = JSON.parse(encoded);
        } catch {}
    }
}

function captureEvent(filename, event, root) {
    const record =
        typeof filename === 'string'
            ? {
                  file: path
                      .relative(root, path.resolve(root, filename.split('?')[0]))
                      .split(path.sep)
                      .join('/'),
              }
            : {};
    copySerializable(record, event, EVENT_FIELDS);
    const detail = {};
    copySerializable(detail, event?.detail, ['reason', 'description', 'loc', 'suggestions']);
    if (Object.keys(detail).length) record.detail = detail;
    return record;
}

async function packageVersions(root) {
    return Object.fromEntries(
        await Promise.all(
            PACKAGES.map(async (name) => {
                try {
                    const file = path.join(
                        root,
                        'node_modules',
                        ...name.split('/'),
                        'package.json',
                    );
                    const { version } = JSON.parse(await readFile(file, 'utf8'));
                    return [name, typeof version === 'string' ? version : null];
                } catch {
                    return [name, null];
                }
            }),
        ),
    );
}

function createEvidencePlugin(root, mode, reportPath, state) {
    let command;
    let started = false;
    let summarized = false;

    async function finish(completed) {
        if (summarized) return;
        summarized = true;
        const counts = {};
        for (const { kind } of state.events) {
            if (typeof kind === 'string') counts[kind] = (counts[kind] ?? 0) + 1;
        }
        const countsByKind = Object.fromEntries(
            Object.entries(counts).sort(([a], [b]) => a.localeCompare(b)),
        );
        console.info(
            `[react-compiler] mode=${mode} completed=${completed} counts=${JSON.stringify(countsByKind)}`,
        );
        if (!reportPath) return;

        const report = {
            schemaVersion: 1,
            mode,
            target: '19',
            compilationMode: 'annotation',
            fileAllowlist: FILES,
            packages: await packageVersions(root),
            completedScope: 'client-bundle-output',
            completed,
            events: [...state.events].sort(
                (a, b) =>
                    (a.file ?? '').localeCompare(b.file ?? '') ||
                    JSON.stringify(a).localeCompare(JSON.stringify(b)),
            ),
            countsByKind,
        };
        await mkdir(path.dirname(reportPath), { recursive: true });
        await writeFile(reportPath, `${JSON.stringify(report, null, 2)}\n`, 'utf8');
    }

    return {
        name: 'iarf-react-compiler-evidence',
        applyToEnvironment(environment) {
            return environment.config.consumer === 'client';
        },
        configResolved(config) {
            command = config.command;
        },
        buildStart() {
            state.events.length = 0;
            Object.assign(state, { failed: false, buildEnded: false, outputWritten: false });
            started = true;
            summarized = false;
        },
        async buildEnd(error) {
            if (error) {
                state.failed = true;
                if (command === 'build' && started) await finish(false);
            } else state.buildEnded = true;
        },
        async renderError() {
            state.failed = true;
            if (command === 'build' && started) await finish(false);
        },
        writeBundle() {
            state.outputWritten = true;
        },
        async closeBundle() {
            if (command === 'build' && started) {
                await finish(state.buildEnded && state.outputWritten && !state.failed);
            }
        },
    };
}

function escapeRegExp(value) {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

export function createReactCompilerPlugins({
    root,
    mode = process.env.IARF_REACT_COMPILER || 'on',
    reportPath = process.env.IARF_COMPILER_REPORT,
} = {}) {
    if (mode !== 'off' && mode !== 'on') {
        throw new TypeError(`IARF_REACT_COMPILER must be 'off' or 'on'; received ${String(mode)}`);
    }

    const normalizedRoot = path.resolve(root);
    const outputPath =
        typeof reportPath === 'string' && reportPath.length
            ? path.resolve(normalizedRoot, reportPath)
            : null;
    const state = { events: [], failed: false, buildEnded: false, outputWritten: false };
    const evidence = createEvidencePlugin(normalizedRoot, mode, outputPath, state);
    if (mode === 'off') return [evidence];

    const preset = reactCompilerPreset({
        compilationMode: 'annotation',
        target: '19',
        logger: {
            logEvent: (filename, event) =>
                state.events.push(captureEvent(filename, event, normalizedRoot)),
        },
    });
    preset.rolldown.filter.id = {
        include: FILES.map((file) => {
            const id = path.resolve(normalizedRoot, file).replace(/\\/g, '/');
            return new RegExp(`^${escapeRegExp(id).replace(/\//g, '[\\\\/]')}(?:\\?.*)?$`);
        }),
    };
    // The package's default top-level include takes precedence over preset filters.
    // Bound the transform hook too, so excluded owners never pay for Babel work.
    return [babel({ include: preset.rolldown.filter.id.include, presets: [preset] }), evidence];
}
