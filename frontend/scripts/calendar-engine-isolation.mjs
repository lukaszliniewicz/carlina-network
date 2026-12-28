import { readFile, readdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

// React and vanilla FullCalendar ship different generated skeleton class maps.
// Namespace the React map AND its CSS so co-loaded engines, including body portals,
// cannot interpret the other engine's utility classes. Theme classes stay intact.
export function createCalendarEngineIsolationPlugin({ root }) {
    const require = createRequire(path.join(root, 'package.json'));
    const skeletonFile = require.resolve('@fullcalendar/react/skeleton.css');
    const chunksDirectory = path.join(path.dirname(skeletonFile), 'chunks');
    let classMapFile;
    let tokenPattern;
    let utilityClasses;
    const transformed = new Set();
    const normalize = (file) => file.replaceAll('\\', '/');

    return {
        name: 'iarf-calendar-engine-isolation',
        enforce: 'pre',
        async buildStart() {
            transformed.clear();
            const candidates = [];
            for (const file of await readdir(chunksDirectory)) {
                if (!file.endsWith('.js')) continue;
                const source = await readFile(path.join(chunksDirectory, file), 'utf8');
                const match = source.match(/var classNames = (\{[^\n]+\});/);
                if (match) candidates.push({ file, map: JSON.parse(match[1]) });
            }
            if (candidates.length !== 1) {
                throw new Error(
                    'FullCalendar skeleton class map changed; review engine isolation.',
                );
            }
            classMapFile = path.join(chunksDirectory, candidates[0].file);
            utilityClasses = new Set(Object.values(candidates[0].map));
            if (![...utilityClasses].every((name) => /^fc-[A-Za-z0-9]+$/.test(name))) {
                throw new Error('Unexpected FullCalendar utility class; review engine isolation.');
            }
            const css = await readFile(skeletonFile, 'utf8');
            const selectors = [...css.matchAll(/\.(fc-[A-Za-z0-9_-]+)/g)].map((m) => m[1]);
            if (selectors.some((name) => !utilityClasses.has(name))) {
                throw new Error(
                    'FullCalendar CSS and utility map differ; review engine isolation.',
                );
            }
            tokenPattern = new RegExp(
                `(?<![\\w-])(?:${[...utilityClasses].join('|')})(?![\\w-])`,
                'g',
            );
        },
        transform(source, id) {
            const file = normalize(id.split('?')[0]);
            if (![skeletonFile, classMapFile].some((target) => normalize(target) === file)) {
                return null;
            }
            transformed.add(file);
            return {
                code: source.replace(tokenPattern, (name) => `iarf-native-${name}`),
                map: null,
            };
        },
        generateBundle() {
            if (![skeletonFile, classMapFile].every((file) => transformed.has(normalize(file)))) {
                throw new Error(
                    'Both React Calendar skeleton assets must be isolated in the build.',
                );
            }
        },
    };
}
