import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import test from 'node:test';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const require = createRequire(import.meta.url);
const compiled = await build({
    entryPoints: [path.join(root, 'src/shared/utils/heic.ts')],
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    alias: { '@': path.join(root, 'src') },
    plugins: [
        {
            name: 'stand-ins',
            setup(b) {
                b.onResolve(
                    { filter: /^(@\/shared\/i18n\/wordpress|heic2any)$/ },
                    ({ path: name }) => ({ path: name, namespace: 'stand-in' }),
                );
                b.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                    contents:
                        name === 'heic2any'
                            ? 'export default (options) => globalThis.heic2anyStandIn(options);'
                            : 'export const __ = (text) => text;',
                }));
            },
        },
    ],
});
const loaded = { exports: {} };
new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
    require,
    loaded,
    loaded.exports,
);
const { convertHeicToJpeg, HeicConversionError } = loaded.exports;

const heic = () =>
    new File([new Uint8Array([0, 0, 0, 24])], 'IMG_0001.HEIC', {
        type: 'image/heic',
        lastModified: 1700000000000,
    });

/** A canvas whose encoded output names the quality it was asked for, so the source is visible. */
const canvasStandIn = () => ({
    width: 0,
    height: 0,
    getContext: () => ({ drawImage() {} }),
    toBlob(callback, type, quality) {
        callback(new Blob([`${type} at ${quality}`], { type }));
    },
});

/** Convert with the browser's decoder and heic2any replaced by the given stand-ins. */
const convertWith = async ({ bitmap, library }, file) => {
    const saved = {
        createImageBitmap: globalThis.createImageBitmap,
        document: globalThis.document,
        heic2anyStandIn: globalThis.heic2anyStandIn,
    };
    globalThis.createImageBitmap = bitmap;
    globalThis.document = { createElement: () => canvasStandIn() };
    globalThis.heic2anyStandIn = library;
    try {
        return await convertHeicToJpeg(file);
    } finally {
        Object.assign(globalThis, saved);
    }
};

const refuse = async () => {
    throw new Error('InvalidStateError: The source image could not be decoded.');
};

test('a HEIC photo the browser decodes never reaches the library, and comes out as a JPEG', async () => {
    let libraryCalls = 0;
    const converted = await convertWith(
        {
            bitmap: async () => ({ width: 4, height: 3, close() {} }),
            library: async () => {
                libraryCalls += 1;
                return new Blob(['from the library'], { type: 'image/jpeg' });
            },
        },
        heic(),
    );
    assert.equal(libraryCalls, 0);
    assert.equal(converted.type, 'image/jpeg');
    assert.equal(converted.name, 'IMG_0001.jpg');
    assert.equal(converted.lastModified, 1700000000000);
    assert.equal(await converted.text(), 'image/jpeg at 0.9');
});

test('when the browser cannot read the photo, the library converts it', async () => {
    const converted = await convertWith(
        {
            bitmap: refuse,
            library: async () => [new Blob(['first image'], { type: 'image/jpeg' }), new Blob()],
        },
        heic(),
    );
    assert.equal(converted.type, 'image/jpeg');
    assert.equal(converted.name, 'IMG_0001.jpg');
    assert.equal(await converted.text(), 'first image');
});

test('when no decoder reads the photo, the member is told to save it as a JPEG', async () => {
    await assert.rejects(
        convertWith({ bitmap: refuse, library: refuse }, heic()),
        (error) =>
            error instanceof HeicConversionError &&
            /Save a copy as a JPEG and try again\./.test(error.message),
    );
});

test('a photo that is not HEIC is returned as it is, without any decoder', async () => {
    const jpeg = new File([new Uint8Array([1])], 'photo.jpg', { type: 'image/jpeg' });
    let decoderCalls = 0;
    const counted = async () => {
        decoderCalls += 1;
        throw new Error('not expected');
    };
    const result = await convertWith({ bitmap: counted, library: counted }, jpeg);
    assert.equal(result, jpeg);
    assert.equal(decoderCalls, 0);
});
