import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test, { after, afterEach } from 'node:test';
import { build } from 'esbuild';
import {
    displayLocale,
    firstDayOfWeek,
    formatDuration,
    formatFileSize,
    formatList,
    formatMinutes,
    formatPercent,
    languageName,
} from '../src/shared/i18n/locale.ts';

const root = path.resolve(import.meta.dirname, '..');
const scope = globalThis as Record<string, unknown>;
const navigatorDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'navigator');

type Environment = {
    settings?: Record<string, unknown>;
    documentLanguage?: string;
    languages?: string[];
};

function setEnvironment({ settings, documentLanguage, languages = [] }: Environment) {
    Object.defineProperty(globalThis, 'navigator', {
        value: { language: languages[0] ?? '', languages },
        configurable: true,
        writable: true,
    });
    if (settings) scope.window = { IARF_Settings: settings };
    else delete scope.window;
    if (documentLanguage !== undefined) {
        scope.document = { documentElement: { lang: documentLanguage } };
    } else delete scope.document;
}

afterEach(() => {
    delete scope.window;
    delete scope.document;
    if (navigatorDescriptor) Object.defineProperty(globalThis, 'navigator', navigatorDescriptor);
});

test('the browser supplies the region for the interface language', () => {
    setEnvironment({ settings: { locale: 'en_US' }, languages: ['en-GB', 'en'] });
    assert.equal(displayLocale(), 'en-GB');

    setEnvironment({ settings: { locale: 'en_US' }, languages: ['en-US'] });
    assert.equal(displayLocale(), 'en-US');

    setEnvironment({ settings: { localeContext: { htmlLang: 'es-ES' } }, languages: ['es-MX'] });
    assert.equal(displayLocale(), 'es-MX');
});

test('English without a matching browser region uses British conventions', () => {
    setEnvironment({ settings: { locale: 'en_US' }, languages: ['pl-PL', 'en'] });
    assert.equal(displayLocale(), 'en-GB');

    setEnvironment({ documentLanguage: 'en', languages: [] });
    assert.equal(displayLocale(), 'en-GB');

    setEnvironment({});
    assert.equal(displayLocale(), 'en-GB');
});

test('other languages keep the interface tag unless the browser has a regional variant', () => {
    setEnvironment({
        settings: { localeContext: { htmlLang: 'pl-PL' }, locale: 'en_US' },
        languages: ['en-GB', 'pl'],
    });
    assert.equal(displayLocale(), 'pl-PL');

    setEnvironment({ settings: { interface_language: 'de_DE' }, languages: ['de-AT'] });
    assert.equal(displayLocale(), 'de-AT');
});

test('a browser variant in another script is not used', () => {
    setEnvironment({ settings: { locale: 'zh_CN' }, languages: ['zh-TW'] });
    assert.equal(displayLocale(), 'zh-CN');
});

test('malformed tags fall back instead of throwing', () => {
    setEnvironment({ settings: { locale: 'not a locale!' }, languages: ['%%'] });
    assert.equal(displayLocale(), 'en-GB');
});

test('lists, sizes, durations and language names follow the display locale', () => {
    setEnvironment({ settings: { locale: 'en_US' }, languages: ['en-GB'] });
    assert.equal(formatList(['Monday', 'Tuesday', 'Friday']), 'Monday, Tuesday and Friday');
    assert.equal(formatList(['email', 'push'], 'disjunction'), 'email or push');
    assert.equal(formatList([]), '');
    assert.equal(formatFileSize(1), '1 byte');
    assert.equal(formatFileSize(512), '512 bytes');
    assert.equal(formatFileSize(12 * 1024), '12 kB');
    assert.equal(formatFileSize(1.5 * 1024 * 1024), '1.5 MB');
    assert.equal(formatFileSize(2.5 * 1024 * 1024 * 1024), '2.5 GB');
    assert.equal(formatDuration({ hours: 1, minutes: 20 }), '1h 20m');
    assert.equal(formatDuration({ hours: 0, minutes: 4, seconds: 9 }), '4m 9s');
    assert.equal(formatDuration({ minutes: 5, seconds: 0 }), '5m');
    assert.equal(formatDuration({ minutes: 0, seconds: 0 }), '0s');
    assert.equal(formatDuration({ minutes: 45 }), '45m');
    assert.equal(formatMinutes(90), '1h 30m');
    assert.equal(formatMinutes(60), '1h');
    assert.equal(formatMinutes(0), '0m');
    assert.equal(formatMinutes(Number.NaN), '0m');
    assert.equal(languageName('pl'), 'Polish');
    assert.equal(languageName('pt-BR'), 'Brazilian Portuguese');

    setEnvironment({ settings: { locale: 'pl_PL' }, languages: ['pl'] });
    assert.equal(formatList(['A', 'B', 'C']), 'A, B i C');
    assert.equal(formatFileSize(1.5 * 1024 * 1024), '1,5 MB');
    assert.equal(formatDuration({ hours: 1, minutes: 20 }), '1 h i 20 min');
    assert.equal(languageName('de'), 'niemiecki');
});

test('percentages and the first day of the week follow the display locale', () => {
    setEnvironment({ settings: { locale: 'en_US' }, languages: ['en-GB'] });
    assert.equal(formatPercent(45), '45%');
    assert.equal(formatPercent(12.345, 1), '12.3%');
    assert.equal(firstDayOfWeek(), 1);

    setEnvironment({ settings: { locale: 'en_US' }, languages: ['en-US'] });
    assert.equal(firstDayOfWeek(), 0);

    setEnvironment({ settings: { locale: 'fr_FR' }, languages: ['fr'] });
    assert.equal(formatPercent(45), '45\u00a0%');
    assert.equal(firstDayOfWeek(), 1);
});

test('language names fall back for codes Intl rejects', () => {
    setEnvironment({ languages: ['en-GB'] });
    assert.equal(languageName('not a code!'), 'not a code!');
    assert.equal(languageName('not a code!', 'Unknown'), 'Unknown');
});

const directory = await mkdtemp(path.join(tmpdir(), 'iarf-locale-format-'));
after(() => rm(directory, { recursive: true, force: true }));

test('the i18n entry imports without window or document', async () => {
    delete scope.window;
    delete scope.document;
    const outfile = path.join(directory, 'i18n.mjs');
    await build({
        absWorkingDir: root,
        entryPoints: ['src/shared/i18n/index.ts'],
        outfile,
        bundle: true,
        format: 'esm',
        platform: 'node',
        logLevel: 'silent',
    });
    const source = await readFile(outfile, 'utf8');
    const i18n = await import(`data:text/javascript,${encodeURIComponent(source)}`);
    setEnvironment({ languages: ['en-GB'] });
    assert.equal(i18n.formatNumber(1234.5), '1,234.5');
    assert.equal(
        i18n.formatDateTime(new Date(Date.UTC(2026, 10, 20, 9, 5)), {
            dateStyle: 'long',
            timeZone: 'UTC',
        }),
        '20 November 2026',
    );
});
