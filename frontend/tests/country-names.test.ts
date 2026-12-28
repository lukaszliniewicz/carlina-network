import assert from 'node:assert/strict';
import path from 'node:path';
import test, { afterEach } from 'node:test';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const scope = globalThis as Record<string, unknown>;
const bundled = await build({
    absWorkingDir: root,
    entryPoints: ['src/shared/i18n/countryNames.ts'],
    bundle: true,
    write: false,
    format: 'esm',
    platform: 'node',
    logLevel: 'silent',
});
const { countryCode, countryName, localiseCountryOptions } = await import(
    `data:text/javascript,${encodeURIComponent(bundled.outputFiles[0].text)}`
);

function interfaceLanguage(tag: string) {
    Object.defineProperty(globalThis, 'navigator', {
        value: { language: '', languages: [] },
        configurable: true,
        writable: true,
    });
    scope.window = { IARF_Settings: { interface_language: tag } };
}

afterEach(() => {
    delete scope.window;
});

test('stored names and codes resolve to ISO codes', () => {
    assert.equal(countryCode('Germany'), 'DE');
    assert.equal(countryCode('Holy See'), 'VA');
    assert.equal(countryCode('pl'), 'PL');
    assert.equal(countryCode('Atlantis'), undefined);
});

test('English keeps the stored name', () => {
    interfaceLanguage('en-US');
    assert.equal(countryName('Germany'), 'Germany');
    assert.equal(countryName('Cabo Verde'), 'Cabo Verde');
});

test('English spells out a stored code and leaves unknown text', () => {
    interfaceLanguage('en-GB');
    assert.equal(countryName('CH'), 'Switzerland');
    assert.equal(countryName('de'), 'Germany');
    assert.equal(countryName('Atlantis'), 'Atlantis');
    assert.equal(countryName('XX'), 'XX');
});

test('other languages read the name in their language; unknown values stay', () => {
    interfaceLanguage('pl-PL');
    assert.equal(countryName('Germany'), 'Niemcy');
    assert.equal(countryName('DE'), 'Niemcy');
    assert.equal(countryName('Atlantis'), 'Atlantis');
    assert.equal(countryName(''), '');
});

test('options keep their values, take localised labels and sort by them', () => {
    interfaceLanguage('de-DE');
    const options = localiseCountryOptions([
        { value: 'Germany', label: 'Germany' },
        { value: 'Austria', label: 'Austria' },
        { value: 'Egypt', label: 'Egypt' },
    ]);
    assert.deepEqual(
        options.map((option) => option.value),
        ['Egypt', 'Germany', 'Austria'],
    );
    assert.equal(options[0].label, 'Ägypten');
    interfaceLanguage('en-GB');
    const english = [{ value: 'Germany', label: 'Germany' }];
    assert.equal(localiseCountryOptions(english), english);
});
