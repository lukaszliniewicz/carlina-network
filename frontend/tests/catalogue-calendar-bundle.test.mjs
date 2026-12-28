import assert from 'node:assert/strict';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// The catalogue route and its calendar chunk stay light: no FullCalendar and no
// date-fns-tz in their static import graphs. Dynamic imports load on intent
// and are left out, as the bundle budget leaves them out.
const frontend = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const catalogue = 'src/features/lms/pages/CourseCatalog';
const heavy = /node_modules\/(?:@fullcalendar|fullcalendar|date-fns-tz)\//;

const staticInputs = async (entry) => {
    const result = await build({
        entryPoints: [path.join(frontend, entry)],
        bundle: true,
        write: false,
        format: 'esm',
        logLevel: 'silent',
        metafile: true,
        outdir: path.join(frontend, '.esbuild-contract'),
        tsconfig: path.join(frontend, 'tsconfig.json'),
        jsx: 'automatic',
        loader: { '.css': 'empty', '.svg': 'empty', '.png': 'empty', '.woff2': 'empty' },
        plugins: [
            {
                name: 'static-graph-only',
                setup(builder) {
                    builder.onResolve({ filter: /.*/ }, (args) =>
                        args.kind === 'dynamic-import' ? { path: args.path, external: true } : null,
                    );
                },
            },
        ],
    });
    return Object.keys(result.metafile.inputs).map((input) => input.replaceAll('\\', '/'));
};

for (const entry of [`${catalogue}/index.tsx`, `${catalogue}/CatalogueCalendar.tsx`]) {
    test(`${path.basename(entry)} statically imports neither FullCalendar nor date-fns-tz`, async () => {
        const inputs = await staticInputs(entry);
        assert.ok(inputs.length > 10, 'the static graph was walked');
        assert.deepEqual(
            inputs.filter((input) => heavy.test(input)),
            [],
        );
        if (entry.endsWith('index.tsx')) {
            assert.ok(
                !inputs.some((input) => input.endsWith('CatalogueCalendar.tsx')),
                'the calendar view loads on intent, outside the route closure',
            );
        } else {
            assert.ok(
                inputs.some((input) => input.endsWith('TimezoneCombobox.tsx')),
                'the time zone picker is part of the calendar chunk',
            );
        }
    });
}
