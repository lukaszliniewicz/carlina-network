import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// A reader in Warsaw whose site is set to Auckland. Without a zone, a date is shown in the
// reader's zone; a caller that wants the site's zone names it.

process.env.TZ = 'Europe/Warsaw';
globalThis.window = { IARF_Settings: { timezone: 'Pacific/Auckland', locale: 'en_GB' } };
globalThis.document = { documentElement: { lang: 'en-GB' } };

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const compiled = await build({
    entryPoints: [path.join(frontend, 'src/shared/i18n/index.ts')],
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    external: ['react'],
    logLevel: 'silent',
});
const module = { exports: {} };
new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
    require,
    module,
    module.exports,
);
const { formatDateTime } = module.exports;

// 08:05 UTC on 20 November: 09:05 in Warsaw, 21:05 in Auckland.
const instant = Date.UTC(2026, 10, 20, 8, 5);

test('a date without a zone is shown in the reader\u2019s zone, not the site\u2019s', () => {
    assert.equal(
        formatDateTime(instant, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }),
        '09:05',
    );
});

test('a caller that asks for the site\u2019s zone gets the site\u2019s time', () => {
    assert.equal(
        formatDateTime(instant, {
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
            timeZone: 'Pacific/Auckland',
        }),
        '21:05',
    );
});
