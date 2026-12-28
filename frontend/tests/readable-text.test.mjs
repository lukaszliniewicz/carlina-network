import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { hardToRead } from './helpers/readable-text.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const files = (folder) =>
    readdirSync(path.join(root, folder), { recursive: true, encoding: 'utf8' }).map((file) =>
        path.join(folder, file),
    );
const classesIn = (jsx) => hardToRead('example.tsx', jsx).flatMap((hit) => hit.classes);

test('the rule knows words from icons, counters and decoration', () => {
    assert.deepEqual(classesIn('<p className="text-gray-400">When</p>'), ['text-gray-400']);
    assert.deepEqual(classesIn('<p className={`mt-1 text-[10px] ${x}`}>When</p>'), ['text-[10px]']);
    assert.deepEqual(classesIn('<p className={late ? "text-[11px]" : ""}>When</p>'), [
        'text-[11px]',
    ]);
    assert.deepEqual(classesIn('<p className="text-[11px] uppercase">New</p>'), []);
    assert.deepEqual(classesIn('<Icon className="text-[10px] text-gray-300" />'), []);
    assert.deepEqual(classesIn('<div className="text-4xl text-gray-300"><Icon /></div>'), []);
    assert.deepEqual(classesIn('<b className="h-4 w-4 rounded-full text-[10px]">3</b>'), []);
});

test('no words in the app are paler or smaller than older members can read', () => {
    const hits = files('src')
        .filter((file) => /\.tsx?$/.test(file))
        .flatMap((file) =>
            hardToRead(file, readFileSync(path.join(root, file), 'utf8')).map(
                ({ line, classes }) => `${file}:${line} ${classes.join(' ')}`,
            ),
        );
    assert.deepEqual(hits, [], 'use text-xs (12 px) and text-gray-500 or darker');
});

test('no words turn a fixed blue under the pointer that the dark theme does not know', () => {
    const washes = readFileSync(
        path.join(root, 'src/shared/appearance/content-washes.scss'),
        'utf8',
    );
    const hits = files('src')
        .filter((file) => /\.tsx?$/.test(file))
        .flatMap((file) =>
            [
                ...readFileSync(path.join(root, file), 'utf8').matchAll(
                    /(?<![\w:/-])(?:group-)?hover(?:\/\w+)?:text-(?:blue|indigo)-\d+/g,
                ),
            ]
                .filter(([name]) => !washes.includes(`[class~='${name}']:hover`))
                .map(([name]) => `${file} ${name}`),
        );
    assert.deepEqual(hits, [], 'use hover:text-primary or hover:text-primary-dark');
});

test('no stylesheet writes words below 11 px, counters excepted', () => {
    const COUNTERS = [
        '.counter',
        '.iarf-network-search__selection-alert::before',
        '.iarf-network-search__source-check',
        '.iarf-universal-action-menu-item-badge',
        '.quick-message-unread-badge',
    ];
    const hits = files('src')
        .filter((file) => /\.s?css$/.test(file))
        .flatMap((file) =>
            [
                ...readFileSync(path.join(root, file), 'utf8').matchAll(
                    /([^{};]+)\{[^{}]*?font-size:\s*([\d.]+)(px|rem)/g,
                ),
            ]
                .filter(([, , size, unit]) => Number(size) * (unit === 'rem' ? 16 : 1) < 11)
                .filter(([, selector]) => !COUNTERS.some((name) => selector.includes(name)))
                .map(([, selector, size, unit]) => `${file} ${selector.trim()} ${size}${unit}`),
        );
    assert.deepEqual(hits, []);
});
