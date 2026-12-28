/**
 * Headings of imported or pasted HTML, fitted to a course text (h2-h4; the text's title is its
 * own field). Markdown and Google Docs both start at level 1, so:
 *
 * - Markdown whose only `#` heading opens the document has written the title there: it is
 *   dropped (the title field holds it) and the `##` sections stay Heading 2.
 * - Any other fragment that uses level 1 moves every heading down one level, so Docs' Heading 1
 *   sections with Heading 2 subsections become Heading 2 and 3 rather than one flat level.
 * - Whatever ends deeper than 4 becomes Heading 4.
 */
export const fitImportedHeadings = (html: string, source: 'markdown' | 'paste'): string => {
    if (typeof DOMParser === 'undefined' || !/<h[1-6][\s>]/i.test(html)) return html;
    const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
    const headings = Array.from(doc.body.querySelectorAll<HTMLElement>('h1, h2, h3, h4, h5, h6'));
    const titles = headings.filter((heading) => heading.tagName === 'H1');
    const first = doc.body.firstElementChild;
    let shift = titles.length > 0 ? 1 : 0;
    if (source === 'markdown' && titles.length === 1 && first === titles[0]) {
        titles[0].remove();
        shift = 0;
    }
    for (const heading of doc.body.querySelectorAll<HTMLElement>('h1, h2, h3, h4, h5, h6')) {
        const level = Math.min(4, Math.max(2, Number(heading.tagName[1]) + shift));
        if (`H${level}` === heading.tagName) continue;
        const replacement = doc.createElement(`h${level}`);
        for (const attribute of Array.from(heading.attributes))
            replacement.setAttribute(attribute.name, attribute.value);
        replacement.append(...Array.from(heading.childNodes));
        heading.replaceWith(replacement);
    }
    return doc.body.innerHTML;
};
