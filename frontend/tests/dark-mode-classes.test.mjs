import assert from 'node:assert/strict';
import { globSync, readFileSync } from 'node:fs';
import test from 'node:test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { compile } from 'sass';

const src = path.join(path.dirname(path.dirname(fileURLToPath(import.meta.url))), 'src');
// Only these two hold on every screen. The other sheets dress single screens.
const dark = ['content.scss', 'content-washes.scss']
    .map((file) => compile(path.join(src, 'shared/appearance', file)).css)
    .join('\n')
    .replace(/\\(.)/g, '$1');

const COLOUR =
    '(?:gray|slate|blue|sky|indigo|violet|purple|green|emerald|teal|amber|yellow|orange|red|rose|pink)';
const STATE = '(?:(?:sm|md|lg|xl|hover|focus|group-hover):)*!?';
const LIGHT = new RegExp(
    `(?<![\\w:/-])${STATE}(?:bg|from|via|to)-(?:white|${COLOUR}-(?:50|100|200))(?:/\\d+)?(?![\\w/-])`,
    'g',
);
const DARK_WORD = new RegExp(
    `(?<![\\w:/-])${STATE}text-${COLOUR}-(?:700|800|900|950)(?:/\\d+)?(?![\\w/-])`,
    'g',
);

/** A highlight on a picture, a player or a dark bar, or a tint too faint to matter. */
const isFaint = (name) =>
    /(?:^|:)bg-white\/(?:5|10|15|20|25)$/.test(name) || /-\d+\/(?:5|10)$/.test(name);
/** Fields have one rule of their own for every state. */
const onField = (name) => name.startsWith('focus:bg-');

const isKnown = (name) =>
    dark.includes(`[class~="${name}"]`) ||
    dark.includes(`[class~=${name}]`) ||
    new RegExp(`\\.${name.replace(/[/!]/g, '\\$&')}(?![\\w/-])`).test(dark);

test('the dark theme knows every light background and dark word in use', () => {
    const missing = {};
    for (const file of globSync('**/*.tsx', { cwd: src })) {
        const text = readFileSync(path.join(src, file), 'utf8');
        for (const [name] of [...text.matchAll(LIGHT), ...text.matchAll(DARK_WORD)])
            if (!isFaint(name) && !onField(name) && !isKnown(name))
                (missing[name] ??= new Set()).add(file);
    }
    assert.deepEqual(
        Object.entries(missing).map(([name, files]) => `${name} in ${[...files][0]}`),
        [],
        'give it a role in shared/appearance/content-washes.scss, or use a class that has one',
    );
});

test('the check sees a class nobody named', () => {
    assert.equal(isKnown('bg-white'), true);
    assert.equal(isKnown('hover:bg-red-50'), true);
    assert.equal(isKnown('bg-white/98'), true);
    assert.equal(isKnown('bg-teal-50/35'), false);
});
