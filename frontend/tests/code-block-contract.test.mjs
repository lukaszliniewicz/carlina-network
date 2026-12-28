import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

test('RichTextEditor exposes safe inline and block code authoring', () => {
    const editor = read('src/shared/components/RichTextEditor.tsx');
    const markdownImport = read('src/shared/editor/markdownImport.ts');
    const content = read('src/shared/components/codeBlockContent.ts');

    assert.match(editor, /toggleCode\(\)/);
    assert.match(editor, /toggleCodeBlock\(\)/);
    assert.match(editor, /label: __\('Inline code', 'iarf-network'\)/);
    assert.match(editor, /label: __\('Code Block', 'iarf-network'\)/);
    assert.match(editor, /id: 'code-block'/);
    assert.match(editor, /list=\{codeLanguageListId\}/);
    assert.match(markdownImport, /const \{ Marked, Renderer \} = await import\('marked'\)/);
    assert.match(markdownImport, /language === 'mermaid'/);
    assert.match(markdownImport, /serializeMermaidFigure/);
    assert.match(markdownImport, /sanitizeCodeBlockHtml\(await parser\.parse\(markdown\)\)/);
    assert.match(content, /startsWith\('language-'\)/);
});

test('code-block sanitiser filters language classes and rebuilds the safe one', () => {
    const content = read('src/shared/components/codeBlockContent.ts');

    assert.match(content, /language-\$\{language\}/);
    assert.match(content, /nextClasses = originalClasses\.filter/);
    assert.match(content, /document\.body\.innerHTML/);
});

test('runtime-only code copy action excludes editor, Mermaid, and figures', () => {
    const runtime = read('src/shared/components/CodeBlockRuntime.tsx');
    const main = read('src/main.tsx');

    assert.match(main, /CodeBlockRuntime/);
    assert.match(runtime, /\.iarf-network pre > code/);
    assert.match(runtime, /\.ProseMirror, figure, \.iarf-mermaid/);
    assert.match(runtime, /iarf-code-block-copy/);
    assert.match(runtime, /navigator\.clipboard\?\.writeText/);
    assert.match(runtime, /document\.execCommand\('copy'\)/);
    assert.match(runtime, /MutationObserver/);
    assert.match(runtime, /textContent \|\| ''/);
});

test('code-copy runtime coalesces mutations and processes only affected subtrees', () => {
    const runtime = read('src/shared/components/CodeBlockRuntime.tsx');
    const observerBody = runtime.slice(
        runtime.indexOf('const observer = new MutationObserver'),
        runtime.indexOf('observer.observe'),
    );

    assert.match(runtime, /const pendingRoots = new Set<Element>\(\)/);
    assert.match(runtime, /queueMicrotask\(flush\)/);
    assert.match(runtime, /Array\.from\(record\.addedNodes\)/);
    assert.match(runtime, /Array\.from\(record\.removedNodes\)/);
    assert.match(runtime, /roots\.some\(\(other\) => other !== root && other\.contains\(root\)\)/);
    assert.match(runtime, /canIgnoreGeneratedButtons/);
    assert.match(runtime, /relevantRoot\.querySelectorAll<HTMLElement>\(copyCandidateSelector\)/);
    assert.doesNotMatch(observerBody, /document\.querySelectorAll/);
    assert.doesNotMatch(
        observerBody,
        /document\.querySelectorAll<HTMLElement>\(copyCandidateSelector\)/,
    );
});

test('generic code blocks retain authored whitespace and scroll responsively', () => {
    const css = read('src/index.css');

    assert.match(css, /\.prose pre:not\(\.iarf-mermaid-source\)/);
    assert.match(css, /\.ProseMirror pre:not\(\.iarf-mermaid-source\)/);
    assert.match(css, /overflow-x:\s*auto/);
    assert.match(css, /white-space:\s*pre !important/);
    assert.match(css, /font-family:\s*ui-monospace/);
    assert.match(css, /max-width:\s*100%/);
});
