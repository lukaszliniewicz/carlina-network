import { __ } from '@/shared/i18n/wordpress';
import { copyParts } from './copyLinks';

/** Renders administrator copy; only valid link tokens become links (see copyLinks.ts). */
export default function CopyText({ text }: { text: string }) {
    return (
        <>
            {copyParts(text).map((part, index) =>
                part.href ? (
                    <a
                        // eslint-disable-next-line @eslint-react/no-array-index-key -- Parts are derived from immutable copy; position is their identity.
                        key={index}
                        href={part.href}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="relative z-10 font-medium text-primary underline underline-offset-2 hover:no-underline"
                    >
                        {part.text}
                        <span className="sr-only">
                            {' '}
                            {__('(opens in a new tab)', 'iarf-network')}
                        </span>
                    </a>
                ) : (
                    part.text
                ),
            )}
        </>
    );
}
