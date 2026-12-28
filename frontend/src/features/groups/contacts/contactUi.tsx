import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { Link } from 'react-router';
import Icon from '@/shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import NetworkNavLink from '@/shared/navigation/NetworkNavLink';
import { Button, joinClasses } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { classifyFollowUp, formatCalendarDate, todayIso } from './contactDates';
import type { ContactStage } from '@/api';

export const inputClass =
    'block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 placeholder-gray-400 focus:border-primary focus:outline-none';
export const textareaClass = `${inputClass} leading-relaxed`;
export const labelClass = 'block text-sm font-medium text-gray-700';
export const hintClass = 'mt-1 text-xs text-gray-500';
export const quietLinkClass = 'text-primary underline-offset-2 hover:underline';

export function Field({
    label,
    hint,
    error,
    htmlFor,
    children,
    className,
}: {
    label: ReactNode;
    hint?: ReactNode;
    error?: string;
    htmlFor?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={className}>
            <label htmlFor={htmlFor} className={labelClass}>
                {label}
            </label>
            <div className="mt-1">{children}</div>
            {hint && <p className={hintClass}>{hint}</p>}
            <FieldError message={error} />
        </div>
    );
}

export function FieldError({ message, id }: { message?: string; id?: string }) {
    return (
        <p id={id} aria-live="polite" className={message ? 'mt-1 text-xs text-red-600' : 'sr-only'}>
            {message || ''}
        </p>
    );
}

/** A labelled part of a record or form, separated from the next by a hairline. */
export function Section({
    title,
    children,
    actions,
}: {
    title: string;
    children: ReactNode;
    actions?: ReactNode;
}) {
    const id = useId();
    return (
        <section aria-labelledby={id} className="border-t border-gray-200 py-5 first:border-t-0">
            <div className="mb-3 flex items-baseline justify-between gap-3">
                <h3 id={id} className="text-sm font-semibold text-gray-900">
                    {title}
                </h3>
                {actions}
            </div>
            {children}
        </section>
    );
}

export function QuietText({ children }: { children: ReactNode }) {
    return (
        <p className="px-4 py-10 text-center text-sm text-gray-500" role="status">
            {children}
        </p>
    );
}

export function LoadingText({ label }: { label?: string }) {
    return <QuietText>{label || __('Loading...', 'iarf-network')}</QuietText>;
}

export function ErrorState({ message, onRetry }: { message: string; onRetry: () => void }) {
    return (
        <ProductState
            kind="error"
            title={__('Something went wrong', 'iarf-network')}
            message={message}
            actions={
                <Button
                    variant="primary"
                    label={__('Try again', 'iarf-network')}
                    onClick={onRetry}
                />
            }
        />
    );
}

/** A reload that failed while what was loaded before stays on screen: the failure, and another try. */
export function ReloadFailure({ message, onRetry }: { message: string; onRetry: () => void }) {
    return (
        <div className="flex flex-wrap items-center gap-3">
            <InlineNotice tone="error">{message}</InlineNotice>
            <Button label={__('Try again', 'iarf-network')} onClick={onRetry} />
        </div>
    );
}

export function NotAvailable() {
    return (
        <ProductState
            kind="not-found"
            title={__('Contacts are not available here.', 'iarf-network')}
            message=""
        />
    );
}

/** Text after the record's own words, preserving the line breaks a member typed. */
export function PlainText({ text, className }: { text: string; className?: string }) {
    return (
        <p
            className={joinClasses(
                'm-0 whitespace-pre-line break-words leading-relaxed text-gray-800',
                className,
            )}
        >
            {text}
        </p>
    );
}

export function LockMark({ label }: { label?: string }) {
    const text = label || __('Limited to some people', 'iarf-network');
    return (
        <span className="inline-flex items-center text-gray-500" title={text}>
            <Icon name="lock" aria-hidden="true" className="h-3.5 w-3.5" />
            <span className="sr-only">{text}</span>
        </span>
    );
}

export function StageText({ stage, stages }: { stage: string; stages: ContactStage[] }) {
    if (!stage) return null;
    const label = stages.find((item) => item.id === stage)?.label || stage;
    return (
        <span className="inline-flex items-center gap-1.5 text-sm text-gray-600">
            <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-gray-400" />
            {label}
        </span>
    );
}

/** A follow-up date, marked with the word "Due" (not only a colour) once its day has come. */
export function FollowUpDate({
    date,
    style = 'short',
    className,
}: {
    date: string | null;
    style?: 'short' | 'long';
    className?: string;
}) {
    const state = classifyFollowUp(date, todayIso());
    if (state === 'none') return null;
    const formatted = formatCalendarDate(date, style);
    return (
        <span
            className={joinClasses(
                'whitespace-nowrap',
                state === 'due' ? 'font-medium text-amber-700' : 'text-gray-500',
                className,
            )}
        >
            {state === 'due'
                ? sprintf(
                      /* translators: %s: a follow-up date that has arrived or passed. */
                      __('Due %s', 'iarf-network'),
                      formatted,
                  )
                : formatted}
        </span>
    );
}

export function BackLink({ to, label, state }: { to: string; label: string; state?: unknown }) {
    return (
        <Link
            to={to}
            state={state}
            className="inline-flex min-h-[2.75rem] items-center gap-2 text-sm font-medium text-gray-600 no-underline hover:text-primary md:min-h-0"
        >
            <Icon name="arrow-left" aria-hidden="true" />
            {label}
        </Link>
    );
}

export interface MenuItem {
    key: string;
    label: string;
    onSelect: () => void;
    tone?: 'danger';
}

/** A small disclosure menu with arrow-key movement, closing on Escape or a click outside. */
export function Menu({
    label,
    items,
    trigger,
    align = 'right',
}: {
    label: string;
    items: MenuItem[];
    trigger: (props: {
        'aria-expanded': boolean;
        'aria-haspopup': 'menu';
        'aria-controls': string;
        onClick: () => void;
    }) => ReactNode;
    align?: 'left' | 'right';
}) {
    const [open, setOpen] = useState(false);
    const id = useId();
    const wrapperRef = useRef<HTMLDivElement | null>(null);
    const listRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        if (!open) return;
        listRef.current?.querySelector<HTMLButtonElement>('[role="menuitem"]')?.focus();
        const onPointer = (event: PointerEvent) => {
            if (!wrapperRef.current?.contains(event.target as Node)) setOpen(false);
        };
        document.addEventListener('pointerdown', onPointer);
        return () => document.removeEventListener('pointerdown', onPointer);
    }, [open]);

    const close = (refocus: boolean) => {
        setOpen(false);
        if (refocus)
            wrapperRef.current?.querySelector<HTMLButtonElement>('[aria-haspopup]')?.focus();
    };

    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        const buttons = Array.from(
            listRef.current?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]') ?? [],
        );
        const index = buttons.indexOf(document.activeElement as HTMLButtonElement);
        if (event.key === 'Escape') {
            event.preventDefault();
            close(true);
        } else if (event.key === 'ArrowDown') {
            event.preventDefault();
            buttons[(index + 1) % buttons.length]?.focus();
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            buttons[(index - 1 + buttons.length) % buttons.length]?.focus();
        } else if (event.key === 'Tab') {
            setOpen(false);
        }
    };

    if (items.length === 0) return null;
    return (
        <div className="relative" ref={wrapperRef}>
            {trigger({
                'aria-expanded': open,
                'aria-haspopup': 'menu',
                'aria-controls': id,
                onClick: () => setOpen((value) => !value),
            })}
            {open && (
                <div
                    id={id}
                    ref={listRef}
                    role="menu"
                    aria-label={label}
                    onKeyDown={onKeyDown}
                    className={joinClasses(
                        'iarf-ui-menu absolute top-full z-30 mt-1',
                        align === 'right' ? 'right-0' : 'left-0',
                    )}
                >
                    {items.map((item) => (
                        <Button
                            key={item.key}
                            role="menuitem"
                            variant={item.tone === 'danger' ? 'danger' : 'ghost'}
                            size="sm"
                            label={item.label}
                            className="iarf-ui-menu-item min-h-[2.75rem] whitespace-nowrap md:min-h-0"
                            onClick={() => {
                                close(false);
                                item.onSelect();
                            }}
                        />
                    ))}
                </div>
            )}
        </div>
    );
}

export function Chip({ children }: { children: ReactNode }) {
    return (
        <span className="inline-flex items-center gap-1 rounded-full border border-gray-200 px-2.5 py-0.5 text-xs text-gray-700">
            {children}
        </span>
    );
}

export function InlineNotice({
    children,
    tone = 'info',
    onDismiss,
}: {
    children: ReactNode;
    tone?: 'info' | 'warning' | 'error';
    onDismiss?: () => void;
}) {
    return (
        <div
            role={tone === 'error' ? 'alert' : 'status'}
            className={joinClasses(
                'flex items-start gap-3 rounded-lg border px-3 py-2.5 text-sm leading-relaxed',
                tone === 'error'
                    ? 'border-red-200 bg-red-50 text-red-800'
                    : tone === 'warning'
                      ? 'border-amber-200 bg-amber-50 text-amber-900'
                      : 'border-gray-200 bg-gray-50 text-gray-800',
            )}
        >
            <div className="min-w-0 flex-1">{children}</div>
            {onDismiss && (
                <button
                    type="button"
                    onClick={onDismiss}
                    className="-m-1 rounded p-1 text-gray-500 hover:text-gray-800"
                    aria-label={__('Dismiss', 'iarf-network')}
                >
                    <Icon name="xmark" aria-hidden="true" />
                </button>
            )}
        </div>
    );
}

/**
 * A record's link. Pages of this site (a meeting in the app) open in place; anything else opens
 * in a new tab without handing this page to it.
 */
export function ContactLinkAnchor({
    url,
    className,
    children,
}: {
    url: string;
    className?: string;
    children: ReactNode;
}) {
    let local: URL | null = null;
    try {
        const parsed = new URL(url, window.location.origin);
        if (parsed.origin === window.location.origin) local = parsed;
    } catch {
        local = null;
    }
    if (local)
        return (
            <NetworkNavLink
                to={`${local.pathname}${local.search}${local.hash}`}
                className={className}
            >
                {children}
            </NetworkNavLink>
        );
    return (
        <a href={url} target="_blank" rel="noopener noreferrer" className={className}>
            {children}
        </a>
    );
}

export interface SegmentOption<Value> {
    value: Value;
    label: string;
    disabled?: boolean;
}

let measuringCanvas: HTMLCanvasElement | null = null;

/**
 * The width the choices need side by side, each name on one line. Measured from the text, not
 * the layout, so the answer is the same whether the choices are side by side or stacked.
 */
function singleRowWidth(row: HTMLElement): number {
    measuringCanvas ??= document.createElement('canvas');
    const context = measuringCanvas.getContext('2d');
    if (!context) return 0;
    const px = (value: string) => Number.parseFloat(value) || 0;
    const rowStyle = getComputedStyle(row);
    const items = Array.from(row.children) as HTMLElement[];
    let width =
        px(rowStyle.paddingLeft) +
        px(rowStyle.paddingRight) +
        px(rowStyle.borderLeftWidth) +
        px(rowStyle.borderRightWidth) +
        px(rowStyle.columnGap) * Math.max(0, items.length - 1);
    for (const item of items) {
        const style = getComputedStyle(item);
        // The chosen option is drawn heavier; measuring every option that way keeps the answer
        // from changing with the choice.
        context.font = `${style.fontStyle} 500 ${style.fontSize} ${style.fontFamily}`;
        const text = Math.ceil(context.measureText(item.textContent ?? '').width);
        width += Math.max(
            px(style.minWidth),
            text + px(style.paddingLeft) + px(style.paddingRight),
        );
    }
    return width;
}

/**
 * Side by side while every choice fits on one line; otherwise one full-width choice per row,
 * never a partial grid.
 */
function useStacked(labels: string) {
    const rowRef = useRef<HTMLDivElement | null>(null);
    const [stacked, setStacked] = useState(false);
    useLayoutEffect(() => {
        const row = rowRef.current;
        if (!row) return;
        let live = true;
        let lastWidth = -1;
        const update = () => {
            if (!live) return;
            const width = row.getBoundingClientRect().width;
            lastWidth = width;
            setStacked(singleRowWidth(row) > width + 0.5);
        };
        update();
        if ('fonts' in document) void document.fonts.ready.then(update);
        // Stacking changes the height only, so only a new width is worth measuring again.
        const observer =
            typeof ResizeObserver === 'undefined'
                ? null
                : new ResizeObserver(() => {
                      if (row.getBoundingClientRect().width !== lastWidth) update();
                  });
        observer?.observe(row);
        return () => {
            live = false;
            observer?.disconnect();
        };
    }, [labels]);
    return { rowRef, stacked };
}

/**
 * Mutually exclusive choices drawn like the list's segments. Native radios underneath, so the
 * group reads as a radio group and the arrow keys move between the choices that can be taken.
 */
export function SegmentedRadios<Value extends string | number | null>({
    legend,
    hideLegend = false,
    options,
    value,
    onChange,
    describedBy,
    className,
}: {
    legend: string;
    hideLegend?: boolean;
    options: Array<SegmentOption<Value>>;
    value: Value;
    onChange: (value: Value) => void;
    describedBy?: string;
    className?: string;
}) {
    const id = useId();
    const { rowRef, stacked } = useStacked(options.map((option) => option.label).join('\n'));
    return (
        <div role="radiogroup" aria-labelledby={`${id}-legend`} className={className}>
            <p id={`${id}-legend`} className={hideLegend ? 'sr-only' : labelClass}>
                {legend}
            </p>
            <div
                ref={rowRef}
                className={joinClasses(
                    'flex gap-0.5 rounded-lg border border-gray-200 bg-gray-50 p-0.5',
                    stacked ? 'flex-col' : 'flex-nowrap',
                    !hideLegend && 'mt-1',
                )}
            >
                {options.map((option) => {
                    const checked = option.value === value;
                    return (
                        <label
                            key={String(option.value)}
                            className={joinClasses(
                                'relative flex min-h-[2.5rem] min-w-[6.5rem] items-center justify-center rounded-md px-2.5 py-1 text-center text-sm leading-snug has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary md:min-h-[2rem]',
                                stacked ? 'w-full' : 'flex-1 whitespace-nowrap',
                                checked
                                    ? 'bg-white font-medium text-gray-900 shadow-sm'
                                    : 'text-gray-600',
                                option.disabled
                                    ? 'cursor-not-allowed opacity-50'
                                    : !checked && 'cursor-pointer hover:text-gray-900',
                            )}
                        >
                            <input
                                type="radio"
                                name={id}
                                className="sr-only"
                                checked={checked}
                                disabled={option.disabled}
                                aria-describedby={describedBy}
                                onChange={() => onChange(option.value)}
                            />
                            {option.label}
                        </label>
                    );
                })}
            </div>
        </div>
    );
}
