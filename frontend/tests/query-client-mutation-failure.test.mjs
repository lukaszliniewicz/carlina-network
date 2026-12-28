import assert from 'node:assert/strict';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'esbuild';

// A failed mutation tells the member it failed, unless the mutation has its own failure handler or shows
// the failure on its own screen (meta.showsOwnError). The client is the real createNetworkQueryClient.
// The toast and the message helper are stand-ins.

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const toasts = [];
let directory;
let createNetworkQueryClient;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-query-client-'));
    const { outputFiles } = await build({
        entryPoints: [path.join(frontend, 'src/shared/query/createNetworkQueryClient.ts')],
        bundle: true,
        write: false,
        format: 'esm',
        platform: 'node',
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/utils\/errors$/ }, () => ({
                        path: 'errors',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/i18n\/wordpress$/ }, () => ({
                        path: 'wordpress',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents:
                            name === 'feedback'
                                ? 'export const toast = { error: (message) => globalThis.recordedToasts.push(message) };'
                                : name === 'errors'
                                  ? 'export const getApiErrorMessage = (error, fallback) => error?.serverMessage || fallback;'
                                  : 'export const __ = (text) => text;',
                    }));
                },
            },
        ],
    });
    const file = path.join(directory, 'createNetworkQueryClient.mjs');
    await writeFile(file, outputFiles[0].text);
    globalThis.recordedToasts = toasts;
    ({ createNetworkQueryClient } = await import(pathToFileURL(file).href));
});

after(async () => {
    if (directory) await rm(directory, { recursive: true, force: true });
    delete globalThis.recordedToasts;
});

beforeEach(() => {
    toasts.length = 0;
});

const failingMutation = (client, options = {}) =>
    client.getMutationCache().build(client, {
        mutationFn: async () => {
            throw new Error('The server refused the change.');
        },
        ...options,
    });

test('a mutation that says nothing about its failure tells the member it failed', async () => {
    const client = createNetworkQueryClient();

    await assert.rejects(failingMutation(client).execute(undefined));

    assert.deepEqual(toasts, ['The change could not be saved. Please try again.']);
});

test('a mutation with its own failure handler is not given a second message', async () => {
    const client = createNetworkQueryClient();
    const own = [];

    await assert.rejects(
        failingMutation(client, { onError: () => own.push('own message') }).execute(undefined),
    );

    assert.deepEqual(own, ['own message']);
    assert.deepEqual(toasts, []);
});

test('a mutation that shows its failure on its own screen is not given a second message', async () => {
    const client = createNetworkQueryClient();

    await assert.rejects(
        failingMutation(client, { meta: { showsOwnError: true } }).execute(undefined),
    );

    assert.deepEqual(toasts, []);
});
