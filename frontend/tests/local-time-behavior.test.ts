import test from 'node:test';
import assert from 'node:assert/strict';
import {
    convertLocalTimeCommandsToHtml,
    parseLocalTimeInput,
} from '../src/shared/time/localTime.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

test('UTC input is stored as the exact supplied instant', () => {
    const result = parseLocalTimeInput('12-12-2026 12:30 UTC', 'Europe/Warsaw');

    assert.equal(result.ok, true);
    if (!result.ok) return;
    assert.deepEqual(result.content, {
        instant: '2026-12-12T12:30:00.000Z',
        sourceLocal: '12-12-2026 12:30',
        sourceTimezone: 'UTC',
    });
});

test('browser-zone input is converted to UTC and retains its editorial source', () => {
    const result = parseLocalTimeInput('12-12-2026 12:30', 'Europe/Warsaw');

    assert.equal(result.ok, true);
    if (!result.ok) return;
    assert.deepEqual(result.content, {
        instant: '2026-12-12T11:30:00.000Z',
        sourceLocal: '12-12-2026 12:30',
        sourceTimezone: 'Europe/Warsaw',
    });
});

test('nonexistent and ambiguous daylight-saving times are rejected', () => {
    const gap = parseLocalTimeInput('29-03-2026 02:30', 'Europe/Warsaw');
    const overlap = parseLocalTimeInput('25-10-2026 02:30', 'Europe/Warsaw');

    assert.equal(gap.ok, false);
    assert.equal(overlap.ok, false);
    assert.match('error' in gap ? gap.error : '', /does not exist/);
    assert.match('error' in overlap ? overlap.error : '', /occurs twice/);
});

test('invalid calendar and clock values are rejected', () => {
    assert.equal(parseLocalTimeInput('31-02-2026 12:30', 'UTC').ok, false);
    assert.equal(parseLocalTimeInput('12-12-2026 24:00', 'UTC').ok, false);
    assert.equal(parseLocalTimeInput('2026-12-12 12:30', 'UTC').ok, false);
});

test('message commands become inert semantic time HTML without eating punctuation', () => {
    const html = convertLocalTimeCommandsToHtml(
        'See you at /time 12-12-2026 12:30 UTC.',
        'Europe/Warsaw',
    );

    assert.match(html, /^See you at <time class="iarf-local-time"/);
    assert.match(html, /datetime="2026-12-12T12:30:00\.000Z"/);
    assert.match(html, /data-iarf-source-local="12-12-2026 12:30"/);
    assert.match(html, /data-iarf-source-timezone="UTC"/);
    assert.match(html, /<\/time>\.$/);
});

test('unrecognized slash text remains ordinary text', () => {
    const input = 'Use /timezone 12-12-2026 12:30 or /time tomorrow.';
    assert.equal(convertLocalTimeCommandsToHtml(input, 'UTC'), input);
});
