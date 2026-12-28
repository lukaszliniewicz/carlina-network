const BLOCK =
    'p|div|h[1-6]|ul|ol|li|blockquote|table|thead|tbody|tr|td|th|figure|figcaption|hr|details|summary|iframe|section|article';
const hasBlock = new RegExp(`<(?:${BLOCK})\\b`, 'i');
const endsWithBlock = new RegExp(`(?:^|</?(?:${BLOCK})\\b[^>]*>|<br\\s*/?>)$`, 'i');
const startsWithBlock = new RegExp(`^(?:$|</?(?:${BLOCK})\\b|<br\\b)`, 'i');

/**
 * The stored text of a post as the editor needs it. Posts written over the API, by e-mail or in an older
 * editor keep plain line breaks, which WordPress turns into paragraphs when it shows them. The editor reads
 * HTML, where a line break is only a space, so the breaks are written out before it opens.
 */
export function storedTextForEditor(stored: string): string {
    const text = stored.replace(/\r\n?/g, '\n');
    if (!text.includes('\n') || /<pre\b/i.test(text)) return stored;
    if (!hasBlock.test(text)) {
        return text
            .split(/\n\s*\n/)
            .map((paragraph) =>
                paragraph
                    .trim()
                    .replace(/(<br\s*\/?>)[ \t]*\n[ \t]*/gi, '$1')
                    .replace(/[ \t]*\n[ \t]*/g, '<br>'),
            )
            .filter(Boolean)
            .map((paragraph) => `<p>${paragraph}</p>`)
            .join('');
    }
    return text.replace(/\s*\n\s*/g, (gap: string, offset: number) => {
        const before = text.slice(Math.max(0, offset - 400), offset);
        const after = text.slice(offset + gap.length, offset + gap.length + 20);
        if (endsWithBlock.test(before) || startsWithBlock.test(after)) return gap;
        return gap.indexOf('\n') === gap.lastIndexOf('\n') ? '<br>' : '<br><br>';
    });
}
