import { useMemo, type ElementType, type HTMLAttributes, type Ref } from 'react';
import { sanitizeHtml, type HtmlPolicy } from '@/shared/security/sanitizeHtml';
import { holdEmbeds } from '@/shared/security/heldEmbeds';
import { addQuoteHeadings } from './quoteHeading';

type SafeHtmlProps = HTMLAttributes<HTMLElement> & {
    as?: ElementType;
    html: unknown;
    policy?: HtmlPolicy;
    href?: string;
    rel?: string;
    target?: string;
    ref?: Ref<HTMLElement>;
};

export default function SafeHtml({
    as: Component = 'span',
    html,
    policy = 'rich',
    ref,
    ...props
}: SafeHtmlProps) {
    // Quotes are stored with their author; their headings are written here, in the reader's language.
    // A frame of another site waits for a press.
    const sanitized = useMemo(
        () => holdEmbeds(addQuoteHeadings(sanitizeHtml(html, policy))),
        [html, policy],
    );

    // eslint-disable-next-line @eslint-react/dom-no-dangerously-set-innerhtml -- This is the single audited HTML sink; every value is sanitized by policy above.
    return <Component ref={ref} {...props} dangerouslySetInnerHTML={{ __html: sanitized }} />;
}
