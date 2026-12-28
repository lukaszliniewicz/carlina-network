import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// After a session is ticked or unticked, the learner's record, their course work and the course list
// are read again: the course page keeps them mounted and they are not refetched on focus.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let invalidateAfterProgress;
let QueryClient;

const stand = {
    '@/api': `export const getCourseWork = async () => ({}); export const getLearningRecord = async () => ({});`,
    '@/shared/utils/errors': `export const getApiErrorStatus = () => undefined;`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { invalidateAfterProgress } from './src/features/lms/pages/CourseView/useCourseLearning.ts';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/(api|shared\/utils\/errors)$/ }, (args) => ({
                        path: args.path,
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name],
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ invalidateAfterProgress } = module.exports);
    ({ QueryClient } = require('@tanstack/react-query'));
});

test('a ticked session marks the learner record, the course work and the course list for a fresh read', async () => {
    const client = new QueryClient();
    const keys = [
        ['lms-learning-record', 5],
        ['lms-course-work', 5],
        ['lms-courses'],
        ['lms-learning-record', 6],
    ];
    for (const key of keys) client.setQueryData(key, { loaded: true });

    await invalidateAfterProgress(client, 5);

    const stale = keys.map((key) => client.getQueryState(key)?.isInvalidated);
    assert.deepEqual(stale, [true, true, true, false]);
});
