import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import test, { afterEach } from 'node:test';
import { networkName, networkShortName, siteLabel } from '../src/shared/utils/networkIdentity.ts';
import { buildCourseIcsCalendar } from '../src/features/lms/utils/courseCalendarExport.ts';

type Identity = { name?: string; short_name?: string; site_label?: string };

const setIdentity = (identity?: Identity) => {
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { identity },
        wp: { i18n: { __: (text: string) => text } },
    };
};
const source = (path: string) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');

afterEach(() => {
    delete (globalThis as { window?: unknown }).window;
});

test('the app uses the names PHP sends', () => {
    setIdentity({
        name: 'Riverside Online',
        short_name: 'Riverside',
        site_label: 'riverside.example',
    });
    assert.equal(networkName(), 'Riverside Online');
    assert.equal(networkShortName(), 'Riverside');
    assert.equal(siteLabel(), 'riverside.example');
});

test('a page with the search dialog alone takes the names from its settings', () => {
    (globalThis as { window?: unknown }).window = {
        IARF_Search_Settings: { identity: { short_name: 'Riverside' } },
    };
    assert.equal(networkShortName(), 'Riverside');
});

test('a page without the settings still has a word for the network', () => {
    assert.equal(networkName(), 'Network');
    setIdentity(undefined);
    assert.deepEqual([networkName(), networkShortName(), siteLabel()], Array(3).fill('Network'));
});

test('a saved course calendar names the network, and a name cannot split the identifier', () => {
    setIdentity({ name: 'IARF Network' });
    assert.match(
        buildCourseIcsCalendar('Course', []),
        /^PRODID:-\/\/IARF Network\/\/LMS Course\/\/EN\r$/m,
    );
    setIdentity({ name: 'North//South' });
    assert.match(
        buildCourseIcsCalendar('Course', []),
        /^PRODID:-\/\/North South\/\/LMS Course\/\/EN\r$/m,
    );
});

const sourceFiles = (folder: string): string[] =>
    readdirSync(new URL(`../${folder}/`, import.meta.url), { recursive: true, encoding: 'utf8' })
        .filter((file) => /\.tsx?$/.test(file) && !/\.(?:test|d)\.tsx?$/.test(file))
        .map((file) => `${folder}/${file}`);

test('no screen, script or built manifest names the organisation itself', () => {
    const named = [
        ...sourceFiles('src'),
        'vite.config.js',
        'early.html',
        'search.html',
        'shell.html',
        '../wp-content/plugins/iarf-network/assets/pwa/install-bridge.js',
    ].filter((path) => {
        // Comments and console lines are for developers; a member never sees them.
        const shown = source(path)
            .replace(/\/\*[\s\S]*?\*\//g, '')
            .replace(/^\s*\/\/.*$/gm, '')
            .replace(/console\.\w+\([^)]*\)/g, '');
        return /(?<![-_\w])IARF(?![-_\w])|International Association/.test(shown);
    });
    assert.deepEqual(named, []);
});
