// The hashed app files are precached without a revision. Their names already carry a content hash,
// and a revision makes the worker fetch each one again with the browser's own cache bypassed, so a
// visitor who has just loaded the page downloads the same files twice.
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseGeneratedPrecache } from './precache-report.mjs';

const HASHED_ASSET_PATH = '/frontend/dist/assets/';
const DIST = resolve(dirname(fileURLToPath(import.meta.url)), '..', 'dist');

export function precacheRevisionReport(source) {
    const entries = parseGeneratedPrecache(source);
    const assets = entries.filter((entry) => entry.url.includes(HASHED_ASSET_PATH));
    return {
        entries: entries.length,
        assets: assets.length,
        revisioned: assets.filter((entry) => entry.revision !== null).map((entry) => entry.url),
    };
}

const isMain = process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1]);
if (isMain) {
    const report = precacheRevisionReport(readFileSync(join(DIST, 'sw.js'), 'utf8'));
    if (report.revisioned.length) {
        console.error(
            `${report.revisioned.length} of ${report.assets} hashed app files are precached with a revision; ` +
                'leave them out of injectManifest.dontCacheBustURLsMatching in frontend/vite.config.js:\n  ' +
                report.revisioned.slice(0, 5).join('\n  '),
        );
        process.exit(1);
    }
    console.log(
        `Precache: ${report.entries} entries, ${report.assets} hashed app files, none with a revision.`,
    );
}
