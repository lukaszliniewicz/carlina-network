import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

test('shared rich-text editor owns Mermaid as an editable atomic node', () => {
    const editor = read('src/shared/components/RichTextEditor.tsx');
    // Markdown import is shared with the course text editor.
    const markdown = read('src/shared/editor/markdownImport.ts');
    const extensions = read('src/shared/editor/richTextExtensions.ts');
    const node = read('src/shared/mermaid/MermaidNode.ts');
    const dialog = read('src/shared/mermaid/MermaidEditorDialog.tsx');

    assert.match(editor, /createRichTextExtensions\(/);
    // The re-export line also names MermaidNode: look inside the factory's array.
    const start = extensions.indexOf('export const createRichTextExtensions');
    assert.ok(start >= 0, 'createRichTextExtensions is exported');
    const factory = extensions.slice(start);
    assert.match(factory, /^\s*MermaidNode,$/m);
    assert.match(editor, /Insert Mermaid diagram/);
    assert.match(editor, /updateAttributes\('mermaid'/);
    assert.match(editor, /parseMarkdownForEditor\(/);
    assert.match(markdown, /serializeMermaidFigure/);
    assert.match(markdown, /new Marked\(\{ renderer \}\)/);
    assert.match(node, /name:\s*'mermaid'/);
    assert.match(node, /atom:\s*true/);
    assert.match(node, /figure\.iarf-mermaid/);
    assert.match(node, /language-mermaid/);
    assert.match(dialog, /Accessible description/);
    assert.match(dialog, /accept="\.mmd,\.mermaid/);
    // Focus, Escape and the rest are tested where they live: shared-dialog-browser.test.mjs.
    assert.match(dialog, /<Dialog\b/);
});

test('renderer is local, lazy, strict, IARF-themed, bounded, and defensively sanitizes SVG', () => {
    const renderer = read('src/shared/mermaid/renderMermaid.ts');
    const pkg = JSON.parse(read('package.json'));

    assert.match(pkg.dependencies.mermaid, /^\^12\./);
    assert.match(renderer, /import\('mermaid'\)/);
    assert.match(renderer, /securityLevel:\s*'strict'/);
    assert.match(renderer, /htmlLabels:\s*false/);
    assert.match(renderer, /maxTextSize:\s*50_000/);
    assert.match(renderer, /maxEdges:\s*500/);
    // Diagrams take the page's colours; the light palette keeps the IARF editorial values.
    const palette = read('src/shared/mermaid/mermaidPalette.ts');
    assert.match(renderer, /themeVariables: themeVariablesFor\(palette\)/);
    assert.match(palette, /primarySubtle:\s*'#e8f2ff'/);
    assert.match(palette, /primary:\s*'#246fbd'/);
    assert.match(palette, /primaryColor:\s*palette\.primarySubtle/);
    assert.match(renderer, /fontFamily:\s*'Lato/);
    assert.match(renderer, /script, foreignObject, iframe, object, embed/);
    assert.match(renderer, /name\.startsWith\('on'\)/);
    assert.match(renderer, /isSafeSvgReference/);
    assert.match(renderer, /normalized\.startsWith\('#'\)/);
    assert.match(renderer, /fitMermaidSvgToContent/);
    assert.match(renderer, /graph\.getBBox\(\)/);
    assert.doesNotMatch(renderer, /data:image/);
    assert.doesNotMatch(renderer, /bindFunctions/);
    assert.doesNotMatch(renderer, /cdn|jsdelivr|unpkg/i);
});

test('runtime waits for a nearby diagram and reuses the vector lightbox for browsing', () => {
    const runtime = read('src/shared/mermaid/MermaidRuntime.tsx');
    const main = read('src/main.tsx');

    assert.match(main, /MermaidRuntime/);
    assert.match(runtime, /IntersectionObserver/);
    assert.match(runtime, /rootMargin:\s*'500px 0px'/);
    assert.match(runtime, /new Blob\(\[rendered\.svg\], \{ type: 'image\/svg\+xml' \}\)/);
    assert.match(runtime, /URL\.revokeObjectURL/);
    assert.match(runtime, /media_kind:\s*'diagram'/);
    assert.match(runtime, /<Lightbox/);
    assert.match(runtime, /Promise\.all\(\s*figures\.map/);
    assert.match(runtime, /closest<HTMLElement>\('\[data-iarf-app="network"\]'\)/);
    assert.match(runtime, /!figure\.closest\('\.ProseMirror'\)/);
    assert.match(runtime, /if \(isRuntimeFigure\(node\)\) schedule/);
});

test('editorial styling uses IARF tokens and retains readable source/error fallbacks', () => {
    const css = read('src/index.css');

    assert.match(css, /\.iarf-network \.iarf-mermaid\s*\{/);
    assert.match(css, /var\(--iarf-ui-primary,\s*#246fbd\)/);
    assert.match(css, /var\(\s*--iarf-ui-font-heading,\s*'Instrument Sans'/);
    assert.match(css, /\.iarf-mermaid-source\s*\{/);
    assert.match(css, /\[data-iarf-mermaid-state=[\'"]rendered[\'"]\]\s+\.iarf-mermaid-source/);
    assert.match(css, /\.iarf-mermaid-error\s*\{/);
    assert.match(css, /\.ProseMirror \.iarf-mermaid\.ProseMirror-selectednode/);
});
