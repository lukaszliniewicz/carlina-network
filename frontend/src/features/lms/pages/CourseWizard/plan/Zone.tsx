import type { ReactNode } from 'react';
import Icon from '@/shared/components/Icon';

/**
 * One part of a unit's editor (description, recording, text, materials, more):
 * a row with a one-line summary that opens to the part's own controls. The
 * title names the button; the summary describes it.
 */
export default function Zone({
    id,
    title,
    summary,
    open,
    onToggle,
    children,
}: {
    id: string;
    title: string;
    summary: string;
    open: boolean;
    onToggle: () => void;
    children: ReactNode;
}) {
    return (
        <section className="rounded-xl border border-gray-200 bg-white">
            <button
                type="button"
                aria-expanded={open}
                aria-controls={`${id}-body`}
                aria-labelledby={`${id}-title`}
                aria-describedby={`${id}-summary`}
                onClick={onToggle}
                className="flex w-full items-center gap-3 rounded-xl px-4 py-3 text-left hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
            >
                <span id={`${id}-title`} className="shrink-0 font-bold text-gray-800">
                    {title}
                </span>
                <span
                    id={`${id}-summary`}
                    className="min-w-0 flex-1 truncate text-right text-sm text-gray-500"
                >
                    {summary}
                </span>
                <Icon
                    name="chevron-down"
                    className={`shrink-0 text-gray-400 transition-transform ${open ? 'rotate-180' : ''}`}
                />
            </button>
            {open && (
                <div id={`${id}-body`} className="space-y-6 border-t border-gray-200 p-4 sm:p-6">
                    {children}
                </div>
            )}
        </section>
    );
}
