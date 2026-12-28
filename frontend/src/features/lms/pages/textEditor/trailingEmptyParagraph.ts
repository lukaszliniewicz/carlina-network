/**
 * The editor keeps an empty paragraph after a block that ends a text (a list, heading,
 * quote, table or figure), so the reader can click below it. The paragraph is editor
 * state rather than text: the baseline and every saved body leave it out, so a click
 * alone saves nothing.
 */
const TRAILING_EMPTY_PARAGRAPH = /<p><\/p>\s*$/;

export function stripTrailingEmptyParagraph(html: string): string {
    const stripped = html.replace(TRAILING_EMPTY_PARAGRAPH, '');
    // A text that is nothing but an empty paragraph keeps it, so the baseline and the
    // live editor still agree.
    return stripped === '' ? html : stripped;
}
