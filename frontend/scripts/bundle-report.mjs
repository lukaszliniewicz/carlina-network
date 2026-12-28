import { gzipSync } from 'node:zlib';

function validateAssetPath(assetPath) {
    if (
        typeof assetPath !== 'string' ||
        assetPath.length === 0 ||
        assetPath.includes('\0') ||
        assetPath.includes('\\') ||
        assetPath.startsWith('/') ||
        /^[a-zA-Z]:/.test(assetPath)
    ) {
        throw new Error(`Unsafe manifest asset path: ${assetPath}`);
    }

    const segments = assetPath.split('/');
    if (segments.some((segment) => segment === '' || segment === '.' || segment === '..')) {
        throw new Error(`Unsafe manifest asset path: ${assetPath}`);
    }
}

function getManifestRecord(manifest, key) {
    if (typeof key !== 'string' || !Object.hasOwn(manifest, key)) {
        throw new Error(`Manifest entry is missing: ${key}`);
    }

    const record = manifest[key];
    if (record === null || typeof record !== 'object' || Array.isArray(record)) {
        throw new Error(`Manifest entry is invalid: ${key}`);
    }
    return record;
}

export function collectStaticAssets(manifest, key) {
    if (manifest === null || typeof manifest !== 'object' || Array.isArray(manifest)) {
        throw new Error('Manifest must be an object');
    }

    const javascript = new Set();
    const css = new Set();
    const visited = new Set();

    function visit(manifestKey) {
        if (visited.has(manifestKey)) return;

        const record = getManifestRecord(manifest, manifestKey);
        visited.add(manifestKey);

        if (record.file !== undefined && record.file !== null && typeof record.file !== 'string') {
            throw new Error(`Manifest file must be a string: ${manifestKey}`);
        }
        if (record.file?.endsWith('.js')) {
            validateAssetPath(record.file);
            javascript.add(record.file);
        }

        const cssFiles = record.css ?? [];
        if (!Array.isArray(cssFiles)) {
            throw new Error(`Manifest CSS files must be an array: ${manifestKey}`);
        }
        for (const file of cssFiles) {
            validateAssetPath(file);
            css.add(file);
        }

        const imports = record.imports ?? [];
        if (!Array.isArray(imports)) {
            throw new Error(`Manifest imports must be an array: ${manifestKey}`);
        }
        for (const importedKey of imports) visit(importedKey);
    }

    visit(key);

    return {
        javascript: [...javascript].sort(),
        css: [...css].sort(),
    };
}

export async function measureStaticAssets(manifest, key, readAsset, alreadyLoadedKeys = []) {
    if (typeof readAsset !== 'function') {
        throw new TypeError('readAsset must be a function');
    }
    if (!Array.isArray(alreadyLoadedKeys)) {
        throw new TypeError('alreadyLoadedKeys must be an array');
    }

    const targetAssets = collectStaticAssets(manifest, key);
    const alreadyLoadedFiles = new Set();
    for (const loadedKey of alreadyLoadedKeys) {
        const loadedAssets = collectStaticAssets(manifest, loadedKey);
        for (const file of [...loadedAssets.javascript, ...loadedAssets.css]) {
            alreadyLoadedFiles.add(file);
        }
    }

    const remainingAssets = {
        javascript: targetAssets.javascript.filter((file) => !alreadyLoadedFiles.has(file)),
        css: targetAssets.css.filter((file) => !alreadyLoadedFiles.has(file)),
    };
    const assetsToRead = new Set([...remainingAssets.javascript, ...remainingAssets.css]);
    const contentsByFile = new Map();
    for (const file of [...assetsToRead].sort()) {
        const contents = await readAsset(file);
        if (!(contents instanceof Uint8Array)) {
            throw new TypeError(`readAsset must return a Buffer or Uint8Array for ${file}`);
        }
        contentsByFile.set(file, contents);
    }

    const gzipBytesByFile = new Map();
    function measure(files) {
        let rawBytes = 0;
        let gzipBytes = 0;

        for (const file of files) {
            const contents = contentsByFile.get(file);
            rawBytes += contents.byteLength;
            if (!gzipBytesByFile.has(file)) {
                gzipBytesByFile.set(file, gzipSync(contents).byteLength);
            }
            gzipBytes += gzipBytesByFile.get(file);
        }

        return { rawBytes, gzipBytes, files: [...files] };
    }

    return {
        javascript: measure(remainingAssets.javascript),
        css: measure(remainingAssets.css),
    };
}
