import { serializeMermaidFigure } from '@/shared/mermaid/mermaidContent';
import { sanitizeCodeBlockHtml } from '@/shared/components/codeBlockContent';

/**
 * Markdown to editor HTML, for "Import Markdown" in the post editor and the course text
 * editor. Marked loads only when someone imports.
 */
export const parseMarkdownForEditor = async (markdown: string) => {
    const { Marked, Renderer } = await import('marked');
    const renderer = new Renderer();
    const renderCode = renderer.code.bind(renderer);

    // Render Mermaid fences atomically while Marked still owns the fence token.
    // Pre-serializing the figure into Markdown is unsafe: a blank line inside
    // Mermaid source can terminate the raw HTML block and make Marked reinterpret
    // the rest of the diagram as Markdown.
    renderer.code = (token) => {
        const language = String(token.lang || '')
            .trim()
            .split(/\s+/, 1)[0]
            ?.toLowerCase();
        if (language === 'mermaid') {
            return serializeMermaidFigure({
                source: token.text,
                title: 'Imported diagram',
                description: 'Mermaid diagram imported from Markdown.',
            });
        }
        return renderCode(token);
    };

    const parser = new Marked({ renderer });
    return sanitizeCodeBlockHtml(await parser.parse(markdown));
};
