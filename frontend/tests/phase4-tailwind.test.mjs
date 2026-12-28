import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');
const packageJson = JSON.parse(read('package.json'));

test('Network uses Tailwind 4 with the Vite integration', () => {
    assert.match(packageJson.devDependencies.tailwindcss, /^\^?4\./);
    assert.match(packageJson.devDependencies['@tailwindcss/vite'], /^\^?4\./);

    const viteConfig = read('vite.config.js');
    assert.match(viteConfig, /@tailwindcss\/vite/);
    assert.match(viteConfig, /tailwindcss\(\)/);
});

test('Network Tailwind CSS imports theme and unlayered scoped utilities without Preflight', () => {
    const css = read('src/index.css');

    assert.match(css, /@layer\s+theme,\s*base,\s*components,\s*utilities;/);
    assert.match(css, /@import\s+['"]tailwindcss\/theme\.css['"]\s+layer\(theme\)/);
    assert.match(css, /@import\s+['"]tailwindcss\/utilities\.css['"]\s*;/);
    assert.doesNotMatch(css, /@import\s+['"]tailwindcss\/utilities\.css['"]\s+layer\(utilities\)/);
    assert.match(css, /@config\s+['"]..\/tailwind\.config\.js['"]/);
    assert.doesNotMatch(css, /@tailwind\s+(base|components|utilities)/);
    assert.doesNotMatch(css, /tailwindcss\/preflight|tailwindcss\/base/);

    const config = read('tailwind.config.js');
    assert.match(config, /important:\s*['"]\.iarf-network['"]/);
});

test('Network no longer uses the old Tailwind PostCSS plugin path', () => {
    const postcss = read('postcss.config.js');
    const config = read('tailwind.config.js');

    assert.doesNotMatch(postcss, /tailwindcss\s*:/);
    assert.doesNotMatch(config, /corePlugins/);
});

test('Network uses Lucide helpers instead of local icon aliases', () => {
    const css = read('src/index.css');
    const iconComponent = read('src/shared/components/Icon.tsx');

    assert.doesNotMatch(JSON.stringify(packageJson), /@fortawesome|font-awesome/i);
    assert.match(packageJson.dependencies['lucide-react'], /^\^?1\./);
    assert.doesNotMatch(css, /--iarf-local-icon-glyph/);
    assert.match(iconComponent, /lucide-react/);
    assert.match(iconComponent, /width\s*=\s*'1em'/);
    assert.match(iconComponent, /height\s*=\s*'1em'/);
});

test('Network restores space-y spacing against host element margins', () => {
    const css = read('src/styles/utilities.css');

    // Tailwind's own space-y is :where(...) with zero specificity, so theme and reset
    // margins on p, h1-h6, fieldset and li beat it. The override keeps one class of
    // specificity (below a child's own margin utility, above any element selector).
    assert.match(
        css,
        /@utility\s+space-y-\*\s*\{\s*&\s*>\s*:where\(:not\(:last-child\)\)\s*\{\s*margin-block-end:\s*calc\(var\(--spacing, 0\.25rem\)\s*\*\s*--value\(number\)\)/,
    );
});
