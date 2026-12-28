import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import test from 'node:test';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const require = createRequire(import.meta.url);
const compiled = await build({
    entryPoints: [path.join(root, 'src/shared/utils/errors.ts')],
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    external: ['axios'],
    alias: { '@': path.join(root, 'src') },
    plugins: [
        {
            name: 'offline',
            setup(b) {
                b.onResolve(
                    { filter: /^@\/(api\/client|shared\/i18n\/wordpress)$/ },
                    ({ path: name }) => ({
                        path: name,
                        namespace: 'fixture',
                    }),
                );
                b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                    contents: name.endsWith('client')
                        ? `export const getApiFailure=(error)=>({kind:error.code==='ERR_NETWORK'?'offline':'unknown'});`
                        : `export const __=(text)=>text;`,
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
const { getApiErrorMessage, getCodedErrorMessage } = module.exports;
const { AxiosError } = require('axios');

// The error axios builds for an answer that is not a success.
const answered = (status, data) =>
    new AxiosError(
        `Request failed with status code ${status}`,
        'ERR_BAD_RESPONSE',
        undefined,
        undefined,
        {
            status,
            statusText: '',
            headers: {},
            config: {},
            data,
        },
    );

test('what failed and what to do are two sentences', () => {
    const offline = new AxiosError('Network Error', 'ERR_NETWORK');
    const advice = 'Check the network connection and retry.';
    for (const [failed, sentence] of [
        ['Could not save the message', 'Could not save the message.'],
        ['The page could not be saved.', 'The page could not be saved.'],
        ['保存できませんでした。', '保存できませんでした。'],
        ['सहेजा नहीं जा सका।', 'सहेजा नहीं जा सका।'],
    ])
        assert.equal(getApiErrorMessage(offline, failed), `${sentence} ${advice}`);
});

test('a server failure gives the task and a request to try again, never the library text or markup', () => {
    for (const error of [
        answered(500, {
            code: 'internal',
            message: '<p>There has been a critical error on this website.</p>',
        }),
        answered(502, '<html><body><h1>502 Bad Gateway</h1></body></html>'),
        answered(503, ''),
    ])
        assert.equal(
            getApiErrorMessage(error, 'The page could not be saved.'),
            'The page could not be saved. Please try again.',
        );
});

test('a sentence the server wrote for the reader is shown, and markup is not', () => {
    assert.equal(
        getApiErrorMessage(
            answered(422, { message: 'This title is already in use.' }),
            'The page could not be saved.',
        ),
        'This title is already in use.',
    );
    assert.equal(
        getApiErrorMessage(
            answered(503, {
                code: 'contacts_unavailable',
                message: 'The links could not be read. Please try again.',
            }),
            'The page could not be loaded.',
        ),
        'The links could not be read. Please try again.',
        'a failure the server explains is shown in its own words',
    );
    assert.equal(
        getApiErrorMessage(
            answered(400, { message: '<strong>Name</strong> is required.' }),
            'The group could not be created.',
        ),
        'The group could not be created. Please try again.',
    );
    assert.equal(
        getApiErrorMessage(answered(404, {}), 'The event could not be found.'),
        'The event could not be found. Please try again.',
    );
});

test('a coded refusal gets the screen’s own sentence; other refusals get the screen’s fallback, not the server’s English', () => {
    const refused = (code, message) =>
        Object.assign(new Error('Request failed with status code 403'), {
            isAxiosError: true,
            response: { status: 403, data: { code, message } },
        });
    const sentences = {
        google_identity_local_proof_required:
            'Your password is not correct. Check it and try again.',
    };
    assert.equal(
        getCodedErrorMessage(
            refused(
                'google_identity_local_proof_required',
                'Identity request could not be completed.',
            ),
            'The connection could not be changed.',
            sentences,
        ),
        'Your password is not correct. Check it and try again.',
    );
    assert.equal(
        getCodedErrorMessage(
            refused('google_identity_unavailable', 'Identity service is unavailable.'),
            'The connection could not be changed.',
            sentences,
        ),
        'The connection could not be changed.',
    );
    const offline = new AxiosError('Network Error', 'ERR_NETWORK');
    assert.equal(
        getCodedErrorMessage(offline, 'Could not save.', sentences),
        'Could not save. Check the network connection and retry.',
    );
});
