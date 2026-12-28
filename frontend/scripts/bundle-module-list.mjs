import fs from 'node:fs';
import path from 'node:path';

/** Where the frontend build writes what each of its outputs holds, relative to frontend/. */
export const BUNDLE_MODULE_LIST = '.build-inventory/bundle-modules.json';

const STYLESHEET = /\.(?:s?css|less)$/;
// A chunk and the stylesheet it makes carry the same name, before the content hash.
const NAME_BEFORE_HASH = /^(.+?)-[A-Za-z0-9_-]{8}\.(?:js|css)$/;

const byFileName = (items) => items.sort((a, b) => a.fileName.localeCompare(b.fileName));

const nameOf = (fileName) => NAME_BEFORE_HASH.exec(path.posix.basename(fileName))?.[1] ?? null;

/**
 * The modules each output of a build holds, as the bundler reports them, for the files that
 * `exists` confirms are written. Scripts list their modules; other files list the source files
 * they were made from. A stylesheet also takes the stylesheet modules of the chunk with its name:
 * the bundler records the page that imports a stylesheet as its source, not the module that holds
 * the CSS, and it writes no script for a chunk that held only a stylesheet. `renamed` names an
 * output that the build's own tooling renames after the bundle is written.
 */
export function listBundleModules(bundle, { renamed = {}, exists = () => true } = {}) {
    const items = Object.values(bundle);
    const stylesheetsByName = new Map();
    for (const item of items) {
        if (item.type !== 'chunk') continue;
        const name = nameOf(item.fileName);
        const styles = item.moduleIds.filter((id) => STYLESHEET.test(id));
        if (name && styles.length) {
            const known = stylesheetsByName.get(name) ?? [];
            stylesheetsByName.set(name, [...new Set([...known, ...styles])]);
        }
    }
    const outputs = [];
    const assets = [];
    for (const item of items) {
        if (!exists(item.fileName)) continue;
        const fileName = renamed[item.fileName] ?? item.fileName;
        if (item.type === 'chunk') {
            outputs.push({
                fileName,
                isEntry: item.isEntry,
                moduleIds: [...item.moduleIds].sort(),
            });
            continue;
        }
        const originals = new Set([
            ...(item.originalFileNames ?? []),
            ...(item.originalFileName ? [item.originalFileName] : []),
        ]);
        if (STYLESHEET.test(item.fileName)) {
            for (const style of stylesheetsByName.get(nameOf(item.fileName)) ?? []) {
                originals.add(style);
            }
        }
        assets.push({ fileName, originalFileNames: [...originals].sort() });
    }
    return { outputs: byFileName(outputs), assets: byFileName(assets) };
}

/**
 * A Vite plugin per build. Each build records its outputs once they are on disk; the file keeps
 * every build seen so far, so the last write holds the app build and the service worker, whichever
 * closes first.
 */
export function createBundleModuleListWriter(outFile) {
    const builds = {};
    const write = () => {
        fs.mkdirSync(path.dirname(outFile), { recursive: true });
        fs.writeFileSync(outFile, `${JSON.stringify({ schema: 1, builds }, null, 2)}\n`);
    };
    return {
        plugin(buildName, options) {
            let generated;
            return {
                name: `iarf-bundle-module-list-${buildName}`,
                apply: 'build',
                generateBundle(_outputOptions, bundle) {
                    generated = bundle;
                },
                // The bundler writes no script for a chunk that held only a stylesheet, so the list
                // names only the files that were written.
                writeBundle(outputOptions) {
                    if (!generated) return;
                    const directory = outputOptions.dir ?? path.dirname(outputOptions.file);
                    builds[buildName] = listBundleModules(generated, {
                        ...options,
                        exists: (fileName) => fs.existsSync(path.join(directory, fileName)),
                    });
                },
                closeBundle() {
                    write();
                },
            };
        },
    };
}
