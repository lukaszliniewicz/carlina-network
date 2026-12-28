import type { SimpleIcon } from 'simple-icons';
import { joinClasses } from './ui/classNames';

/** One brand's mark in the colour of the text around it. Simple Icons is CC0-1.0. */
export default function BrandMark({ icon, className }: { icon: SimpleIcon; className?: string }) {
    return (
        <svg
            aria-hidden="true"
            focusable="false"
            viewBox="0 0 24 24"
            fill="currentColor"
            className={joinClasses('size-4 shrink-0', className)}
        >
            <path d={icon.path} />
        </svg>
    );
}
