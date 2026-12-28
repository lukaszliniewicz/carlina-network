import { useCallback, useEffect, useState } from 'react';

/** Below this width the menu is a drawer that the button in the page header opens. */
const DRAWER = '(max-width: 1023px)';

export const isDrawerWidth = () => window.matchMedia(DRAWER).matches;

export function onDrawerWidthChange(listener: () => void) {
    const query = window.matchMedia(DRAWER);
    query.addEventListener('change', listener);
    return () => query.removeEventListener('change', listener);
}

/** The drawer's state, tied to the header button of the theme (or the Network's own). */
export function useSidebarDrawer() {
    const [isOpen, setIsOpen] = useState(false);

    useEffect(() => {
        const button = document.getElementById('sidebar-toggle');
        const toggle = (event: MouseEvent) => {
            event.preventDefault();
            event.stopPropagation();
            setIsOpen((current) => !current);
        };
        button?.setAttribute('aria-controls', 'iarf-network-sidebar');
        button?.setAttribute('aria-expanded', String(isOpen));
        button?.addEventListener('click', toggle);
        return () => button?.removeEventListener('click', toggle);
    }, [isOpen]);

    const close = useCallback(() => {
        setIsOpen(false);
        document.getElementById('sidebar-toggle')?.focus();
    }, []);

    useEffect(() => {
        if (!isOpen) return undefined;
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !event.defaultPrevented) close();
        };
        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [close, isOpen]);

    return { isOpen, setIsOpen, close };
}
