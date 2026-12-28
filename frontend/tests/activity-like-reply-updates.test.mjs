import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// A like, a reply and an edit change one post in the feed. The person sees the change at once, and
// what is shown ends in the state the server holds. The stand-in server applies a like when its
// request arrives and answers when the test says so, which lets the tests delay, reorder and refuse answers.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const clients = [];
let pressLike, refreshActivityThread, pendingLikeCount, QueryClient;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export * from './src/features/activity/utils/activityUpdates.ts';
export { QueryClient } from '@tanstack/react-query';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        logLevel: 'silent',
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ pressLike, refreshActivityThread, pendingLikeCount, QueryClient } = module.exports);
});

after(() => {
    // A query client keeps collection timers alive, which would hold the process open after a failure.
    for (const client of clients) client.clear();
});

const post = (id, extra = {}) => ({
    id,
    type: 'activity_update',
    component: 'groups',
    content: { rendered: `<p>Post ${id}</p>` },
    favorited: false,
    favorite_count: 2,
    comments: [],
    ...extra,
});

// The server as the Network answers it: threads, one viewer's likes and replies.
function serverWith(roots) {
    const nodes = new Map();
    const index = (node) => {
        nodes.set(node.id, node);
        node.comments.forEach(index);
    };
    roots.forEach(index);
    const nest = (node) => ({
        ...node,
        content: { ...node.content },
        comments: node.comments.map(nest),
    });
    return {
        state: (id) => ({
            favorited: nodes.get(id).favorited,
            favorite_count: nodes.get(id).favorite_count,
        }),
        thread: (id) => nest(nodes.get(id)),
        like(id) {
            const node = nodes.get(id);
            node.favorited = !node.favorited;
            node.favorite_count += node.favorited ? 1 : -1;
        },
        reply(parentId, reply) {
            nodes.get(parentId).comments.push(reply);
            index(reply);
        },
    };
}

// The requests in the order they arrived. Each answer waits until the test gives it.
function networkFor(server) {
    const sent = [];
    const waiting = [];
    let refuseNext = false;
    const api = {
        get(url, { params = {} } = {}) {
            sent.push({ method: 'GET', url, params });
            const snapshot = server.thread(params.include);
            return new Promise((resolve, reject) =>
                waiting.push({
                    method: 'GET',
                    answer: () => resolve({ data: [snapshot] }),
                    refuse: () => reject(new Error('The read failed.')),
                }),
            );
        },
        post(url) {
            const id = Number(/activity\/(\d+)\//.exec(url)[1]);
            sent.push({ method: 'POST', url });
            if (refuseNext) refuseNext = false;
            else server.like(id);
            return new Promise((resolve, reject) =>
                waiting.push({
                    method: 'POST',
                    answer: () => resolve({ data: {} }),
                    refuse: () => reject(new Error('The like was refused.')),
                }),
            );
        },
    };
    return {
        api,
        sent,
        refuseNextPost() {
            refuseNext = true;
        },
        answer(method, outcome = 'ok') {
            const index = waiting.findIndex((entry) => entry.method === method);
            assert.notEqual(index, -1, `a ${method} is waiting for its answer`);
            const [entry] = waiting.splice(index, 1);
            if (outcome === 'ok') entry.answer();
            else entry.refuse();
        },
    };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

function setup(roots = [post(5)]) {
    const server = serverWith(roots);
    const net = networkFor(server);
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(queryClient);
    const failures = [];
    const deps = { client: net.api, queryClient, onFailure: (error) => failures.push(error) };
    queryClient.setQueryData(['activity', 'feed'], {
        pages: [{ items: [server.thread(5)] }],
        pageParams: [1],
    });
    queryClient.setQueryData(['single-activity', 5, 'original'], server.thread(5));
    queryClient.setQueryData(['members', 1], { name: 'Member' });
    return { server, net, queryClient, deps, failures };
}

// The post as the feed page holds it, or the reply inside it.
const feedPost = (queryClient, id = 5) => {
    const [root] = queryClient.getQueryData(['activity', 'feed']).pages[0].items;
    if (root.id === id) return root;
    return root.comments.find((reply) => reply.id === id);
};

const press = (deps, activityId = 5, rootId = 5) =>
    pressLike(deps, { activityId, rootId, translationLanguage: 'original', current: {} });

test('a like shows at once, is sent once, and is read back once; no list is fetched again', async () => {
    const { server, net, queryClient, deps, failures } = setup();
    const members = queryClient.getQueryData(['members', 1]);

    press(deps);
    assert.equal(feedPost(queryClient).favorited, true);
    assert.equal(feedPost(queryClient).favorite_count, 3);

    await flush();
    assert.deepEqual(
        net.sent.map((request) => request.method),
        ['POST'],
        'the read waits for the answer to the like',
    );
    net.answer('POST');
    await flush();
    net.answer('GET');
    await flush();

    assert.deepEqual(
        net.sent.map((request) => request.method),
        ['POST', 'GET'],
    );
    assert.deepEqual(net.sent[1].params, {
        include: 5,
        display_comments: 'threaded',
        translation_language: 'original',
    });
    assert.equal(feedPost(queryClient).favorited, true);
    assert.equal(feedPost(queryClient).favorite_count, 3);
    assert.equal(
        queryClient.getQueryData(['members', 1]),
        members,
        'other data keeps its identity',
    );
    assert.deepEqual(failures, []);
    assert.deepEqual(server.state(5), { favorited: true, favorite_count: 3 });
    assert.equal(pendingLikeCount(5), 0);
});

test('a like does not look into values that are no server answer', () => {
    // A response object refers to itself through its request; walking it would not end.
    class Response {
        constructor() {
            this.self = this;
        }
    }
    const queryClient = new QueryClient();
    clients.push(queryClient);
    const response = new Response();
    queryClient.setQueryData(['other'], { response });
    queryClient.setQueryData(['activity'], [post(1)]);
    pressLike(
        {
            client: { get: async () => ({ data: [] }), post: async () => ({ data: [] }) },
            queryClient,
            onFailure: () => {},
        },
        { activityId: 1, rootId: 1, current: {} },
    );
    assert.equal(queryClient.getQueryData(['activity'])[0].favorited, true);
    assert.equal(queryClient.getQueryData(['other']).response, response);
});

test('a like the server refuses goes back to the state the server holds, and the person is told', async () => {
    const { server, net, queryClient, deps, failures } = setup();
    net.refuseNextPost();

    press(deps);
    assert.equal(feedPost(queryClient).favorited, true, 'the like shows at once');

    await flush();
    net.answer('POST', 'fail');
    await flush();
    assert.equal(failures.length, 1, 'the refusal is reported once');
    net.answer('GET');
    await flush();

    assert.equal(feedPost(queryClient).favorited, false);
    assert.equal(feedPost(queryClient).favorite_count, 2);
    assert.deepEqual(server.state(5), { favorited: false, favorite_count: 2 });
});

test('two quick presses are sent one after the other and end in the state of the last one', async () => {
    const { server, net, queryClient, deps, failures } = setup();

    press(deps);
    press(deps);
    assert.equal(feedPost(queryClient).favorited, false, 'the second press shows at once');

    await flush();
    assert.deepEqual(
        net.sent.map((request) => request.method),
        ['POST'],
        'the second press waits for the answer to the first',
    );
    net.answer('POST');
    await flush();
    assert.deepEqual(
        net.sent.map((request) => request.method),
        ['POST', 'POST'],
    );
    net.answer('POST');
    await flush();
    net.answer('GET');
    await flush();

    assert.equal(feedPost(queryClient).favorited, false);
    assert.equal(feedPost(queryClient).favorite_count, 2);
    assert.deepEqual(server.state(5), { favorited: false, favorite_count: 2 });
    assert.deepEqual(failures, []);
});

test('a read that arrives while a newer like is being sent does not undo that like', async () => {
    const { server, net, queryClient, deps } = setup();

    press(deps);
    press(deps);
    await flush();
    net.answer('POST');
    await flush();
    net.answer('POST');
    await flush();
    // The read after the two presses is on its way and holds the state before the next press.
    press(deps);
    assert.equal(feedPost(queryClient).favorited, true);

    net.answer('GET');
    await flush();
    assert.equal(feedPost(queryClient).favorited, true, 'the newer like still shows');
    assert.equal(feedPost(queryClient).favorite_count, 3);

    net.answer('POST');
    await flush();
    net.answer('GET');
    await flush();
    assert.equal(feedPost(queryClient).favorited, true);
    assert.equal(feedPost(queryClient).favorite_count, 3);
    assert.deepEqual(server.state(5), { favorited: true, favorite_count: 3 });
});

test('a like on a reply changes the reply inside its thread and reads the thread once', async () => {
    const { server, net, queryClient, deps, failures } = setup([
        post(5, { comments: [post(9, { type: 'activity_comment' })] }),
    ]);

    press(deps, 9, 5);
    assert.equal(feedPost(queryClient, 9).favorited, true);
    assert.equal(feedPost(queryClient, 5).favorited, false, 'the post itself is unchanged');

    await flush();
    net.answer('POST');
    await flush();
    net.answer('GET');
    await flush();

    assert.equal(net.sent[1].params.include, 5);
    assert.equal(feedPost(queryClient, 9).favorited, true);
    assert.deepEqual(server.state(9), { favorited: true, favorite_count: 3 });
    assert.deepEqual(failures, []);
});

test('a reply appears where it belongs after one read of its thread', async () => {
    const { server, net, queryClient } = setup();
    server.reply(5, post(9, { type: 'activity_comment', favorite_count: 0 }));

    const reading = refreshActivityThread(net.api, queryClient, 5, 'original');
    await flush();
    net.answer('GET');
    await reading;

    assert.deepEqual(
        feedPost(queryClient).comments.map((reply) => reply.id),
        [9],
    );
    assert.deepEqual(
        net.sent.map((request) => request.method),
        ['GET'],
    );
    assert.equal(net.sent[0].params.include, 5);
});

test('when the thread cannot be read, the lists that hold it are read again and no other', async () => {
    const { server, net, queryClient } = setup();
    server.reply(5, post(9, { type: 'activity_comment', favorite_count: 0 }));

    const reading = refreshActivityThread(net.api, queryClient, 5, 'original');
    await flush();
    net.answer('GET', 'fail');
    await reading;

    const stale = (key) => queryClient.getQueryState(key).isInvalidated;
    assert.equal(stale(['activity', 'feed']), true, 'the feed is read again');
    assert.equal(stale(['single-activity', 5, 'original']), true, 'the single post is read again');
    assert.equal(stale(['members', 1]), false, 'a list without the post is left alone');
});

test('a refused like whose read fails too does not stay on the screen as saved', async () => {
    const { net, queryClient, deps, failures } = setup();
    net.refuseNextPost();

    press(deps);
    await flush();
    net.answer('POST', 'fail');
    await flush();
    net.answer('GET', 'fail');
    await flush();

    assert.equal(failures.length, 1, 'the refusal is reported once');
    assert.equal(queryClient.getQueryState(['activity', 'feed']).isInvalidated, true);
});

test('a like still reaches the server, and the post is read, after the page holding it is left', async () => {
    const { server, net, queryClient, deps, failures } = setup();

    press(deps);
    queryClient.clear();
    await flush();
    net.answer('POST');
    await flush();
    net.answer('GET');
    await flush();

    assert.deepEqual(failures, []);
    assert.deepEqual(server.state(5), { favorited: true, favorite_count: 3 });
    assert.equal(pendingLikeCount(5), 0);
});
