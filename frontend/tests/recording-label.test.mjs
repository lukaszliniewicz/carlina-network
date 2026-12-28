import assert from 'node:assert/strict';
import { before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
let recordingLabel;

before(async () => {
    installWpI18nStub();
    const result = await build({
        entryPoints: [
            path.join(root, 'src/features/lms/pages/CourseWizard/components/recordingLabel.ts'),
        ],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'esm',
        alias: { '@': path.join(root, 'src') },
        logLevel: 'silent',
    });
    recordingLabel = (
        await import(
            'data:text/javascript;base64,' +
                Buffer.from(result.outputFiles[0].contents).toString('base64')
        )
    ).recordingLabel;
});

const timelines = ['original', 'edit-1734000000000', 'recut-pl', 'edit-1734000100000'];

test('the course recording is named Original, whatever its key', () => {
    assert.equal(recordingLabel('original', { timelines }), 'Original');
    assert.equal(
        recordingLabel('edit-1734000000000', {
            canonical: 'edit-1734000000000',
            timelines,
        }),
        'Original',
    );
});

test('edits are named by their place among the recordings, earliest first', () => {
    assert.equal(recordingLabel('edit-1734000000000', { timelines }), 'Second edit');
    assert.equal(recordingLabel('edit-1734000100000', { timelines }), 'Third edit');
});

test('a re-cut is named by its language', () => {
    assert.equal(recordingLabel('recut-pl', { timelines }), 'Polish re-cut');
});

test('no internal key reaches a label, including one the course does not list', () => {
    for (const key of [...timelines, 'edit-1734000200000', 'recut-pt-br', 'unknown-key']) {
        const label = recordingLabel(key, { timelines });
        assert.doesNotMatch(label, /edit-|recut-|unknown-key|pt-br/, `${key} leaked as ${label}`);
    }
    assert.equal(recordingLabel('unknown-key', { timelines }), 'Other recording');
});

test('each edit name is one phrase to translate, so a translation can word it whole', () => {
    const i18n = installWpI18nStub();
    const translated = {
        'Second edit': 'Zweite Bearbeitung',
        'Third edit': 'Dritte Bearbeitung',
        'Edit %1$d': 'Bearbeitung %1$d',
    };
    const original = i18n.__;
    i18n.__ = (text) => translated[text] ?? text;
    try {
        assert.equal(recordingLabel('edit-1734000000000', { timelines }), 'Zweite Bearbeitung');
        assert.equal(recordingLabel('edit-1734000100000', { timelines }), 'Dritte Bearbeitung');
        const many = [
            'original',
            ...Array.from({ length: 6 }, (_, index) => `edit-${1734000000000 + index * 100}`),
        ];
        assert.equal(recordingLabel('edit-1734000000500', { timelines: many }), 'Bearbeitung 7');
    } finally {
        i18n.__ = original;
    }
});
