import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/* Package-backed: validates the BUILT dist bundle (not source) carries the
 * appearance layer. Catches code-split loss, minifier damage, and selector
 * drift between source CSS and shipped bytes. Skips only when dist was never
 * built (e.g. a source-only checkout); build/package gates always build. */
const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const distAssets = path.join(frontendRoot, 'dist', 'assets');

const distCss = () => {
    if (!fs.existsSync(distAssets)) return null;
    const files = fs
        .readdirSync(distAssets)
        .filter((name) => name.endsWith('.css'))
        .map((name) => fs.readFileSync(path.join(distAssets, name), 'utf8'));
    return files.length ? files.join('\n') : null;
};

test('dist bundle ships the owned dark layer intact', (t) => {
    const css = distCss();
    if (!css) {
        t.skip('dist not built; run after vite build');
        return;
    }
    for (const token of [
        '--iarf-appearance-surface',
        '--iarf-appearance-on-action',
        'iarf-app-content[data-iarf-appearance',
        'data-iarf-mode',
    ]) {
        assert.ok(css.includes(token), `dist must contain ${token}`);
    }
    assert.match(
        css,
        /\.bg-white\{[^}]*--iarf-appearance-surface/,
        'dist must remap bg-white to the surface token in dark',
    );
    assert.match(css, /prefers-color-scheme:dark/, 'dist must carry the guarded OS-dark fallback');
    assert.doesNotMatch(
        css,
        /\.bg-red-50\.text-red-700\{[^}]*--iarf-appearance-selection/,
        'dist must not hijack danger washes into selection tones',
    );
});
