import { useEffect, useId, useState, type KeyboardEvent, type MouseEvent } from 'react';

const ITEMS = '[role^="menuitem"]:not(:disabled)';

/**
 * How every open menu behaves: focus starts on the item that is chosen, or on the first; the arrow
 * keys, Home and End move; Escape closes; Tab or a press elsewhere closes and leaves focus alone.
 *
 * `close` closes and returns focus, `dismiss` only closes.
 */
export function useMenuList(close: () => void, dismiss: () => void, button?: HTMLElement | null) {
    const [list, setList] = useState<HTMLElement | null>(null);

    useEffect(() => {
        (
            list?.querySelector<HTMLElement>(`${ITEMS}[aria-checked="true"]`) ??
            list?.querySelector<HTMLElement>(ITEMS)
        )?.focus({ preventScroll: true });
    }, [list]);

    useEffect(() => {
        if (!list) return undefined;
        const outside = (event: PointerEvent) => {
            const target = event.target as Node | null;
            if (!list.contains(target) && !button?.contains(target)) dismiss();
        };
        document.addEventListener('pointerdown', outside);
        return () => document.removeEventListener('pointerdown', outside);
    });

    const onKeyDown = (event: KeyboardEvent) => {
        if (event.key === 'Escape') {
            // A dialog around the menu stays open.
            event.preventDefault();
            close();
            return;
        }
        if (event.key === 'Tab') {
            dismiss();
            return;
        }
        const items = Array.from(list?.querySelectorAll<HTMLElement>(ITEMS) ?? []);
        const at = items.indexOf(document.activeElement as HTMLElement);
        const to = {
            ArrowDown: at + 1,
            ArrowUp: at < 0 ? items.length - 1 : at - 1,
            Home: 0,
            End: items.length - 1,
        }[event.key];
        if (to === undefined || !items.length) return;
        event.preventDefault();
        items[(to + items.length) % items.length].focus();
    };

    return { ref: setList, role: 'menu', onKeyDown } as const;
}

/**
 * A menu behind a button.
 *
 *     const menu = useMenuButton();
 *     <button {...menu.button} aria-label={label}>…</button>
 *     {menu.isOpen && <div {...menu.list} aria-label={label}><button role="menuitem" onClick={menu.choose(edit)}>…
 */
export default function useMenuButton() {
    const [isOpen, setIsOpen] = useState(false);
    const [button, setButton] = useState<HTMLElement | null>(null);
    const id = useId();
    const dismiss = () => setIsOpen(false);
    const close = () => {
        dismiss();
        button?.focus({ preventScroll: true });
    };
    const list = useMenuList(close, dismiss, button);

    return {
        isOpen,
        close,
        /** Closes the menu, returns to the button, and then does what the item says. */
        choose: (action: () => void) => (event: MouseEvent) => {
            event.stopPropagation();
            close();
            action();
        },
        button: {
            ref: setButton,
            type: 'button',
            'aria-haspopup': 'menu',
            'aria-expanded': isOpen,
            'aria-controls': isOpen ? id : undefined,
            onClick: (event: MouseEvent) => {
                event.stopPropagation();
                setIsOpen((current) => !current);
            },
        } as const,
        list: { ...list, id },
    };
}
