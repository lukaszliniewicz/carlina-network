// Plain text from rich HTML, for excerpts, previews and generated titles.
//
// Reading textContent alone runs adjacent blocks together ("reformers.</p><p>What" becomes
// "reformers.What"), so block elements and line breaks read as a space. DOMParser builds an
// inert document: nothing in the markup runs or loads while it is read. The server does the
// same in `iarf_plain_text()` (inc/plain-text.php).

const BLOCKS =
    'p, div, li, dd, dt, h1, h2, h3, h4, h5, h6, blockquote, pre, tr, td, th, table, ul, ol, dl, ' +
    'section, article, aside, main, nav, header, footer, figure, figcaption, address, details, ' +
    'summary, option, br, hr';
const NOT_TEXT = 'script, style, template, noscript, iframe, object, embed';

export const htmlToPlainText = (html: unknown): string => {
    if (typeof html !== 'string' || html === '') return '';
    if (typeof DOMParser === 'undefined') {
        return html
            .replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ')
            .replace(/<[^>]+>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }
    const body = new DOMParser().parseFromString(html, 'text/html').body;
    body.querySelectorAll(NOT_TEXT).forEach((node) => node.remove());
    body.querySelectorAll(BLOCKS).forEach((node) => {
        node.before(' ');
        node.after(' ');
    });
    return (body.textContent || '').replace(/\s+/g, ' ').trim();
};
