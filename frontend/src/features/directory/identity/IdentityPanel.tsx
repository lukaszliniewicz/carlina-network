import { useId, type ReactNode } from 'react';
import Icon from '@/shared/components/Icon';

/** The card every Google sign-in step sits in: a mark, a short heading, the step, and quieter ways out. */
export default function IdentityPanel({
    icon,
    eyebrow,
    title,
    children,
    footer,
}: {
    icon: string;
    eyebrow?: string;
    title: string;
    children: ReactNode;
    footer?: ReactNode;
}) {
    const headingId = useId();
    return (
        <div className="mx-auto w-full max-w-xl px-4 py-10 sm:px-6 sm:py-20">
            <section
                aria-labelledby={headingId}
                className="rounded-2xl border border-gray-200 bg-white p-6 sm:p-10"
            >
                <span className="flex h-12 w-12 items-center justify-center rounded-full bg-blue-50 text-primary">
                    <Icon name={icon} width="1.5rem" height="1.5rem" />
                </span>
                {eyebrow && (
                    <p className="mb-0 mt-6 text-sm font-semibold text-gray-600">{eyebrow}</p>
                )}
                <h1
                    id={headingId}
                    className={`${eyebrow ? 'mt-1' : 'mt-6'} mb-0 font-heading text-3xl font-semibold leading-tight text-primary`}
                >
                    {title}
                </h1>
                <div className="mt-5 flex flex-col gap-5 text-base leading-relaxed text-gray-700 *:m-0">
                    {children}
                </div>
                {footer && (
                    <div className="mt-8 flex flex-col items-start gap-3 border-t border-gray-200 pt-6 text-sm sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                        {footer}
                    </div>
                )}
            </section>
        </div>
    );
}

/** A status or error note inside a panel, with its icon. */
export function IdentityNote({
    tone,
    children,
}: {
    tone: 'success' | 'error' | 'info';
    children: ReactNode;
}) {
    const style = {
        success: ['bg-green-50 text-green-800', 'check-circle', 'status'],
        error: ['bg-red-50 text-red-800', 'circle-exclamation', 'alert'],
        info: ['bg-blue-50 text-blue-900', 'circle-info', 'status'],
    }[tone];
    return (
        <div
            role={style[2]}
            className={`flex gap-3 rounded-xl p-4 text-sm leading-relaxed ${style[0]}`}
        >
            <Icon name={style[1]} width="1.25rem" height="1.25rem" className="mt-0.5" />
            <div className="flex min-w-0 flex-col gap-1 *:m-0">{children}</div>
        </div>
    );
}
