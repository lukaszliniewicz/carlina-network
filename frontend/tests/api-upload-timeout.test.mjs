import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

// Uploads are not cut off by the API's default timeout, while a timeout a caller sets still applies.
// The real upload functions run through the real client; a stand-in adapter records what it would send.

const require = createRequire(import.meta.url);
let dom, api;
const sent = [];

before(async () => {
    dom = new JSDOM('', { url: 'https://network.invalid' });
    globalThis.window = dom.window;
    globalThis.CustomEvent = dom.window.CustomEvent;
    window.IARF_Settings = { root: 'https://network.invalid/wp-json/', user_id: 8 };
    const compiled = await build({
        stdin: {
            contents: `
                export { default as client, UPLOAD_REQUEST_TIMEOUT_MS } from './client.ts';
                export { getGroupDocs, uploadGroupDoc } from './docs.ts';
                export { uploadMeetingArtifact } from './meetings.ts';
                export { uploadAssessmentArtifact } from './lms/assessments.ts';
            `,
            resolveDir: fileURLToPath(new URL('../src/api/', import.meta.url)),
            sourcefile: 'api-upload-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['axios'],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    api = module.exports;
    api.client.defaults.adapter = async (config) => {
        sent.push(config);
        return { data: {}, status: 200, statusText: 'OK', headers: {}, config, request: {} };
    };
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.CustomEvent;
});

async function timeoutOf(send) {
    sent.length = 0;
    await send();
    assert.equal(sent.length, 1, 'the request is sent once');
    return sent[0].timeout;
}

const file = () => new File(['fixture'], 'minutes.pdf', { type: 'application/pdf' });

test('a group document upload is not cut off by the default timeout', async () => {
    const timeout = await timeoutOf(() => api.uploadGroupDoc(5, file(), null));
    assert.equal(timeout, api.UPLOAD_REQUEST_TIMEOUT_MS);
});

test('a meeting recording upload is not cut off by the default timeout', async () => {
    const timeout = await timeoutOf(() => api.uploadMeetingArtifact(5, 9, file(), {}));
    assert.equal(timeout, api.UPLOAD_REQUEST_TIMEOUT_MS);
});

test('an assignment file upload is not cut off by the default timeout', async () => {
    const timeout = await timeoutOf(() =>
        api.uploadAssessmentArtifact(3, 4, 'item-uuid', file(), 2),
    );
    assert.equal(timeout, api.UPLOAD_REQUEST_TIMEOUT_MS);
});

test('a request that is not an upload keeps the default API timeout', async () => {
    const timeout = await timeoutOf(() => api.getGroupDocs(5, null));
    assert.equal(timeout, 20 * 1000);
});

test('a timeout the caller sets on an upload still applies', async () => {
    const body = new FormData();
    body.append('file', file());
    const timeout = await timeoutOf(() =>
        api.client.post('iarf/v1/fixture-upload', body, { timeout: 5000 }),
    );
    assert.equal(timeout, 5000);
});
