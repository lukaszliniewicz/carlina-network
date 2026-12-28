import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import test from 'node:test';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
const require = createRequire(import.meta.url);

// The app's i18n bridge, locale and network name only exist inside the running app.
const standIns = {
    '@/shared/i18n/wordpress': `
        export const __ = (text) => text;
        export const _n = (single, plural, count) => (count === 1 ? single : plural);
        export const sprintf = (format, ...args) => format.replace(/%s/g, () => String(args.shift()));
    `,
    '@/shared/i18n/locale': 'export const displayLocale = () => "en-US";',
    '@/shared/utils/networkIdentity': 'export const networkShortName = () => "IARF";',
};

const compiled = await build({
    entryPoints: [path.join(root, 'src/shared/mermaid/mermaidContent.ts')],
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    alias: { '@': path.join(root, 'src') },
    plugins: [
        {
            name: 'stand-ins',
            setup(b) {
                b.onResolve(
                    {
                        filter: /^@\/shared\/(i18n\/wordpress|i18n\/locale|utils\/networkIdentity)$/,
                    },
                    ({ path: name }) => ({ path: name, namespace: 'stand-in' }),
                );
                b.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                    contents: standIns[name],
                    loader: 'js',
                }));
            },
        },
    ],
});
const loaded = { exports: {} };
new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
    require,
    loaded,
    loaded.exports,
);
const { MERMAID_MAX_SOURCE_LENGTH, serializeMermaidFigure, validateMermaidSource } = loaded.exports;

test('Mermaid source limit is 50,000 characters', () => {
    assert.equal(MERMAID_MAX_SOURCE_LENGTH, 50000);
});

test('Mermaid source rules accept plain diagrams and refuse directives, frontmatter config and oversize input', () => {
    assert.equal(validateMermaidSource('flowchart LR\nA-->B'), null);
    assert.equal(validateMermaidSource('flowchart LR\r\nA-->B'), null);
    assert.equal(validateMermaidSource('---\ntitle: Plan\n---\nflowchart LR\nA-->B'), null);
    assert.equal(validateMermaidSource('  '), 'Enter a Mermaid diagram definition.');
    assert.equal(
        validateMermaidSource('%%{init: {"theme": "dark"}}%%\nflowchart LR\nA-->B'),
        'Mermaid init directives are not supported; IARF controls diagram presentation and security.',
    );
    assert.equal(
        validateMermaidSource('---\nconfig:\n  theme: dark\n---\nflowchart LR\nA-->B'),
        'Mermaid frontmatter configuration is not supported; use the IARF editorial diagram style.',
    );
    assert.equal(
        validateMermaidSource(`flowchart LR\n${'A'.repeat(MERMAID_MAX_SOURCE_LENGTH)}`),
        'Diagram source must be 50,000 characters or fewer.',
    );
});

test('serialised Mermaid figures escape their source, title, caption and description', () => {
    const html = serializeMermaidFigure({
        source: 'flowchart LR\nA<-->B<svg onload="x">',
        title: '<b>Plan</b>',
        caption: 'Fig & notes',
        description: "It's 'quoted'",
    });

    assert.match(html, /^<figure class="iarf-mermaid">/);
    assert.ok(
        html.includes(
            '<pre class="iarf-mermaid-source"><code class="language-mermaid">flowchart LR\nA&lt;--&gt;B&lt;svg onload=&quot;x&quot;&gt;</code></pre>',
        ),
    );
    assert.equal(html.includes('<svg'), false);
    assert.ok(html.includes('<strong class="iarf-mermaid-title">&lt;b&gt;Plan&lt;/b&gt;</strong>'));
    assert.ok(
        html.includes('<figcaption class="iarf-mermaid-caption">Fig &amp; notes</figcaption>'),
    );
    assert.ok(
        html.includes('<span class="iarf-mermaid-description">It&#039;s &#039;quoted&#039;</span>'),
    );
});
