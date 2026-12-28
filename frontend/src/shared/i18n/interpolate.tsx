import { cloneElement, isValidElement, type ReactElement, type ReactNode } from 'react';

const SELF_CLOSING = /^<([a-z][a-z0-9]*)\s*\/>/;
const CLOSING = /^<\/([a-z][a-z0-9]*)\s*>/;
const OPENING = /^<([a-z][a-z0-9]*)>/;
const MARKUP = /<\/?[a-z][a-z0-9]*\s*\/?>/g;

function withoutMarkup(text: string): string {
    return text.replace(MARKUP, '');
}

/**
 * Renders a translated sentence containing one level of named markup.
 *
 * `interpolate('Read <link>the guide</link>.', { link: <a href="/guide" /> })`
 * returns the text with `the guide` inside the supplied element. Paired and
 * self-closing tags are supported; unknown names, nesting and unbalanced tags
 * fall back to the text with its markup removed. Plain text is never parsed as
 * HTML.
 */
export function interpolate(text: string, elements: Record<string, ReactElement>): ReactNode {
    const children: ReactNode[] = [];
    let plain = '';
    let cursor = 0;
    let key = 0;

    const flushText = () => {
        if (!plain) return;
        children.push(plain);
        plain = '';
    };

    while (cursor < text.length) {
        const open = text.indexOf('<', cursor);
        if (open === -1) {
            plain += text.slice(cursor);
            break;
        }
        plain += text.slice(cursor, open);
        const rest = text.slice(open);

        const selfClosing = SELF_CLOSING.exec(rest);
        if (selfClosing) {
            const element = elements[selfClosing[1]];
            if (!isValidElement(element)) return withoutMarkup(text);
            flushText();
            // eslint-disable-next-line @eslint-react/no-clone-element -- keep the element's own props and children
            children.push(cloneElement(element, { key: `i18n-${key++}` }));
            cursor = open + selfClosing[0].length;
            continue;
        }

        if (CLOSING.test(rest)) return withoutMarkup(text);

        const opening = OPENING.exec(rest);
        if (!opening) {
            plain += '<';
            cursor = open + 1;
            continue;
        }

        const name = opening[1];
        const closingTag = `</${name}>`;
        const end = text.indexOf(closingTag, open + opening[0].length);
        if (end === -1) return withoutMarkup(text);
        const inner = text.slice(open + opening[0].length, end);
        const element = elements[name];
        if (!isValidElement(element) || inner.includes('<')) return withoutMarkup(text);
        flushText();
        // eslint-disable-next-line @eslint-react/no-clone-element -- keep the element's own props and children
        children.push(cloneElement(element, { key: `i18n-${key++}` }, inner));
        cursor = end + closingTag.length;
    }
    flushText();

    return children.length === 1 ? children[0] : children;
}
