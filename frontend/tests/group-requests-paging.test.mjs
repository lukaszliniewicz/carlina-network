import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// The membership requests of a group are all reached. The server answers as BuddyPress does: ten to a page
// unless a page size is asked for (at most 100), with the number of pages in a header.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let getGroupRequests;
let calls;
let requestsOnServer;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { getGroupRequests } from './src/api/groups.ts';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^\.\/client$/ }, () => ({
                        path: 'client',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        loader: 'js',
                        contents: `export default {
                            get(url, config) {
                                globalThis.groupRequestsCalls.push({ url, params: config.params });
                                const perPage = Number(config.params.per_page) || 10;
                                const page = Number(config.params.page) || 1;
                                const all = globalThis.groupRequestsOnServer();
                                const data = all.slice((page - 1) * perPage, page * perPage);
                                return Promise.resolve({
                                    data,
                                    headers: { 'x-wp-totalpages': String(Math.max(1, Math.ceil(all.length / perPage))) },
                                });
                            },
                        };`,
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    globalThis.groupRequestsCalls = [];
    globalThis.groupRequestsOnServer = () => requestsOnServer;
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ getGroupRequests } = module.exports);
});

beforeEach(() => {
    calls = globalThis.groupRequestsCalls;
    calls.length = 0;
});

const requests = (count) =>
    Array.from({ length: count }, (_, index) => ({
        id: index + 1,
        user_id: index + 100,
        user_name: `Member ${index + 1}`,
    }));

test('every membership request of a group is returned, not only the first ten', async () => {
    requestsOnServer = requests(14);
    const result = await getGroupRequests(9);
    assert.equal(result.length, 14);
    assert.deepEqual(
        result.map((request) => request.id),
        requests(14).map((request) => request.id),
    );
});

test('the requests are asked for a hundred at a time, for the group asked about', async () => {
    requestsOnServer = requests(14);
    await getGroupRequests(9);
    assert.equal(calls[0].params.group_id, 9);
    assert.equal(calls[0].params.per_page, 100);
});

test('a group with more requests than one page is read to the last page', async () => {
    requestsOnServer = requests(250);
    const result = await getGroupRequests(9);
    assert.equal(result.length, 250);
    assert.deepEqual(
        calls.map((call) => call.params.page),
        [1, 2, 3],
    );
});

test('a group with no requests asks once', async () => {
    requestsOnServer = [];
    assert.deepEqual(await getGroupRequests(9), []);
    assert.equal(calls.length, 1);
});
