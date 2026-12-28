import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';
import Icon from '@/shared/components/Icon';

export type RowMenuItem =
    | {
          kind: 'action';
          id?: string;
          label: string;
          onSelect: () => void;
          disabled?: boolean;
          danger?: boolean;
      }
    | { kind: 'label'; id?: string; label: string };

/**
 * A small menu button for an outline row: arrow keys move between items,
 * Escape closes it and returns focus to the button, a click outside closes it.
 */
export default function RowMenu({
    label,
    items,
    disabled = false,
}: {
    label: string;
    items: RowMenuItem[];
    disabled?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const menuId = useId();
    const buttonRef = useRef<HTMLButtonElement>(null);
    const menuRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return undefined;
        menuRef.current
            ?.querySelector<HTMLButtonElement>('[role="menuitem"]:not([disabled])')
            ?.focus();
        const outside = (event: PointerEvent) => {
            if (
                event.target instanceof Node &&
                !menuRef.current?.contains(event.target) &&
                !buttonRef.current?.contains(event.target)
            )
                setOpen(false);
        };
        document.addEventListener('pointerdown', outside);
        return () => document.removeEventListener('pointerdown', outside);
    }, [open]);

    const close = (refocus: boolean) => {
        setOpen(false);
        if (refocus) buttonRef.current?.focus();
    };

    const onKeyDown = (event: KeyboardEvent) => {
        const enabled = [
            ...(menuRef.current?.querySelectorAll<HTMLButtonElement>(
                '[role="menuitem"]:not([disabled])',
            ) ?? []),
        ];
        const at = enabled.indexOf(document.activeElement as HTMLButtonElement);
        if (event.key === 'Escape') {
            event.preventDefault();
            close(true);
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const step = event.key === 'ArrowDown' ? 1 : -1;
            enabled[(at + step + enabled.length) % enabled.length]?.focus();
        } else if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            enabled[event.key === 'Home' ? 0 : enabled.length - 1]?.focus();
        } else if (event.key === 'Tab') {
            close(false);
        }
    };

    return (
        <div className="relative">
            <button
                ref={buttonRef}
                type="button"
                disabled={disabled}
                aria-label={label}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-controls={open ? menuId : undefined}
                onClick={(event) => {
                    event.stopPropagation();
                    setOpen((current) => !current);
                }}
                className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-700 disabled:cursor-not-allowed disabled:bg-transparent disabled:text-gray-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
            >
                <Icon name="ellipsis-vertical" />
            </button>
            {open && (
                <div
                    ref={menuRef}
                    id={menuId}
                    role="menu"
                    aria-label={label}
                    onKeyDown={onKeyDown}
                    onClick={(event) => event.stopPropagation()}
                    className="absolute right-0 top-full z-30 mt-1 max-h-80 w-64 overflow-y-auto rounded-xl border border-gray-200 bg-white py-1 shadow-lg"
                >
                    {items.map((item) =>
                        item.kind === 'label' ? (
                            <div
                                key={`label:${item.id ?? item.label}`}
                                role="presentation"
                                className="px-3 pb-1 pt-2 text-[11px] font-bold uppercase tracking-wide text-gray-500"
                            >
                                {item.label}
                            </div>
                        ) : (
                            <button
                                key={`action:${item.id ?? item.label}`}
                                type="button"
                                role="menuitem"
                                disabled={item.disabled}
                                onClick={() => {
                                    close(true);
                                    item.onSelect();
                                }}
                                className={`block w-full truncate px-3 py-2 text-left text-sm disabled:cursor-default disabled:text-gray-400 ${item.danger ? 'text-red-700 hover:bg-red-50' : 'text-gray-700 hover:bg-gray-50'} focus-visible:bg-gray-100 focus-visible:outline-none`}
                            >
                                {item.label}
                            </button>
                        ),
                    )}
                </div>
            )}
        </div>
    );
}
