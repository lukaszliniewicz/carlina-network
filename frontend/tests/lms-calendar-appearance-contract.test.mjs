import { readAppearanceSource } from './helpers/appearance-source.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const readSrc = (file) => readAppearanceSource(path.join(frontendRoot, file));

const polishCss = () => readSrc('src/shared/appearance/lms-calendar-polish.scss');
const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

test('lms-calendar polish layer is included in the production appearance entry', () => {
    const entry = readSrc('src/shared/appearance/appearance.css');
    assert.ok(
        fs.existsSync(path.join(frontendRoot, 'src/shared/appearance/lms-calendar-polish.scss')),
        'lms-calendar-polish.scss must exist',
    );
    assert.match(entry, /@import ['"]\.\/lms-calendar-polish\.scss['"];/);
    assert.ok(
        entry.indexOf("@import './lms-calendar-polish.scss';") >
            entry.indexOf("@import './content.scss';"),
        'targeted corrections must load after the shared content layer',
    );
});

test('polish layer never uses global inversion or document takeover', () => {
    const css = stripComments(polishCss());
    assert.doesNotMatch(css, /filter\s*:\s*invert\(/, 'must not invert');
    assert.doesNotMatch(css, /(^|\s)\.dark[\s,{]/, 'must not use a .dark class');
    assert.doesNotMatch(css, /(^|\n)\s*(html|body)\s*\{/, 'must not restyle html/body');
    assert.doesNotMatch(css, /@import/, 'must not re-import tokens');
});

test('polish layer only styles owned LMS/Calendar subtrees', () => {
    const css = polishCss();
    const scoped = css.match(/\[data-iarf-appearance=(['"]?)v1\1/g) || [];
    assert.ok(scoped.length > 30, 'expected broad v1 scoping');
    assert.doesNotMatch(
        css,
        /\[data-iarf-appearance=(['"]?)legacy-light\1/,
        'adds no legacy islands',
    );
    for (const scope of [
        '.iarf-lms-catalog',
        '.iarf-course-view-shell',
        '.iarf-personal-calendar',
    ]) {
        assert.ok(css.includes(scope), `must scope through ${scope}`);
    }
});

test('polish layer carries no no-JS mirror (React-only; SSR page owns its fallback)', () => {
    const css = polishCss();
    assert.doesNotMatch(
        css,
        /prefers-color-scheme/,
        'React-only layer must not duplicate the OS-dark mirror',
    );
});

test('polish dark covers catalogue, course view and personal calendar gaps', () => {
    const css = polishCss();
    const required = [
        '.iarf-lms-catalog',
        '.iarf-course-view-shell',
        '.iarf-personal-calendar',
        '.personal-calendar-grid',
        '.bg-white\\/90',
        '.bg-gray-200\\/50',
        '.bg-blue-50\\/50',
        '.bg-green-600\\/90',
        '.bg-blue-600\\/90',
        '.text-primary',
        '.border-primary',
        '.from-blue-50',
        '.bg-teal-50',
        '.text-teal-800',
        '.text-green-900',
        '.bg-black\\/50',
        'button:disabled',
        '.iarf-fc-button-primary',
        '.iarf-fc-button-active',
        '.iarf-fc-event-main',
        '--iarf-appearance-on-action',
        '--iarf-appearance-disabled',
        'forced-colors',
        'prefers-reduced-motion',
    ];
    for (const token of required) {
        assert.ok(css.includes(token), `polish layer must cover ${token}`);
    }
});

test('polish layer consumes tokens without redefining the shared contract', () => {
    const css = stripComments(polishCss());
    const definitions = [...css.matchAll(/(--iarf-appearance-[a-z-]+)\s*:/g)].map((m) => m[1]);
    assert.deepEqual(definitions, [], `must not redefine tokens: ${definitions.join(', ')}`);
    assert.ok(css.includes('color-mix('), 'translucent washes must preserve alpha via color-mix');
});

test('catalogue and personal calendar roots carry their polish scope hooks', () => {
    assert.match(
        readSrc('src/features/lms/pages/CourseCatalog/index.tsx'),
        /iarf-lms-catalog/,
        'catalogue root must carry the polish scope hook',
    );
    assert.match(
        readSrc('src/features/calendar/pages/PersonalCalendar.tsx'),
        /iarf-personal-calendar/,
        'personal calendar root must carry the polish scope hook',
    );
    assert.match(
        readSrc('src/features/lms/pages/CourseView/index.tsx'),
        /iarf-course-view-shell/,
        'course view shell hook must remain',
    );
});

test('enrol and login hover states preserve the semantic action contrast pair', () => {
    const css = stripComments(polishCss());
    const marker = '.bg-primary.hover\\:bg-blue-700:hover:not(:disabled)';
    const start = css.indexOf(marker);
    assert.ok(start >= 0, 'primary enrol/login hover must have a scoped correction');
    const block = css.slice(start, css.indexOf('}', start));
    assert.match(block, /background-color: var\(--iarf-appearance-action-hover\)/);
    assert.match(block, /color: var\(--iarf-appearance-on-action\)/);
});

test('lms cover slider uses tokens with surviving light fallbacks', () => {
    const css = readSrc('src/shared/media/coverPositioner.css');
    assert.ok(css.includes('var(--iarf-appearance-action'), 'thumb must use the action token');
    assert.ok(css.includes('var(--iarf-appearance-focus'), 'focus must use the focus token');
    const bare = css.replace(/var\([^)]*\)/g, '');
    assert.doesNotMatch(bare, /#246fbd/i, 'no bare brand hex outside a token fallback');
    assert.doesNotMatch(bare, /#d8e0e9/i, 'no bare track hex outside a token fallback');
});

test('personal calendar bridges every classic palette color variable', () => {
    // The v7 classic palette defines --fc-classic-* colors (hex or var refs);
    // sizes (px) and opacities (%) are noncolor and must stay untouched.
    const palette = fs.readFileSync(
        path.join(frontendRoot, 'node_modules/@fullcalendar/react/themes/classic/palette.css'),
        'utf8',
    );
    const declarations = [
        ...stripComments(palette).matchAll(/(--fc-classic-[a-z-]+)\s*:\s*([^;]+);/g),
    ];
    assert.ok(declarations.length > 20, 'installed palette must declare the classic keys');
    const colors = declarations
        .filter(([, , value]) => /#|var\(/.test(value))
        .map(([, name]) => name);
    const nonColors = declarations
        .filter(([, , value]) => !/#|var\(/.test(value))
        .map(([, name]) => name);
    assert.ok(nonColors.length > 0, 'palette must keep size/opacity keys out of the bridge');
    const css = stripComments(polishCss());
    for (const key of colors) {
        assert.ok(css.includes(`${key}:`), `bridge must map ${key} (${colors.length} color keys)`);
    }
    for (const key of ['--fc-classic-background', '--fc-classic-today']) {
        assert.ok(colors.includes(key), `palette must define ${key}`);
        assert.ok(css.includes(`${key}:`), `bridge must explicitly map ${key}`);
    }
    for (const key of nonColors) {
        assert.doesNotMatch(
            css,
            new RegExp(`${key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*:`),
            `bridge must preserve noncolor ${key}`,
        );
    }
    assert.ok(css.includes('@media not print'), 'bridge must keep print on the light palette');
    const bridgeStart = css.indexOf('@media not print');
    const bridge = css.slice(bridgeStart, css.indexOf('/* ---', bridgeStart));
    assert.ok(bridge.includes('.iarf-personal-calendar'), 'bridge stays on the calendar root hook');
    assert.ok(bridge.includes('.iarf-fc'), 'bridge targets the owned calendar theme class');
    assert.ok(bridge.includes("[data-iarf-mode='dark']"), 'bridge is dark-owned');
    assert.doesNotMatch(bridge, /#[0-9a-fA-F]{3,8}\b/, 'bridge maps tokens, never raw hex');
});
