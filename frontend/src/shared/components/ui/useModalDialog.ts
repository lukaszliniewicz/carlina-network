import { useEffect, useRef, useState, type MouseEvent } from 'react';
import useDocumentScrollLock from '../../hooks/useDocumentScrollLock';

/**
 * What every dialog does, whatever it looks like: focus moves in, stays in and returns to where it
 * was; Escape closes the topmost dialog only; the page behind does not scroll.
 *
 *     const dialog = useModalDialog(onClose);
 *     <div {...dialog.backdrop} className="fixed inset-0 …">
 *         <div {...dialog.frame} aria-labelledby={titleId} className="…">
 *
 * Focus goes to the element marked `data-autofocus` (`="select"` also selects its text), or else to the frame, so that a screen reader
 * starts with the title and a phone does not open its keyboard unasked. A menu or list inside the
 * dialog that has its own use for Escape calls `preventDefault()`, and the dialog stays. The text
 * editor prevents the default of every Escape, so a list or menu of the editor stops the event.
 *
 * Layers: full pages lie at 10020 to 10058, windows at 10050 to 10080, notices at 10100, questions
 * at 10200. A window above the questions would hide "Leave without saving?" behind itself.
 */
type Layer = { frame: HTMLElement; close: () => void };

const layers: Layer[] = [];

/** The controls used last, newest first. Safari does not focus a button that is clicked. */
let recent: Element[] = [];
const remember = (event: Event) => {
    const control = (event.target as Element | null)?.closest?.(
        'a[href], button, input, select, textarea, summary, [tabindex]',
    );
    if (control) recent = [control, ...recent.filter((other) => other !== control)].slice(0, 6);
};
if (typeof document !== 'undefined') {
    document.addEventListener('focusin', remember, true);
    document.addEventListener('click', remember, true);
}

const TABBABLE =
    'a[href], button, input, select, textarea, summary, iframe, audio[controls], video[controls], [contenteditable="true"], [tabindex]';

function tabbable(frame: HTMLElement): HTMLElement[] {
    return Array.from(frame.querySelectorAll<HTMLElement>(TABBABLE)).filter((element) => {
        if (element.tabIndex < 0 || element.matches(':disabled') || element.closest('[inert]'))
            return false;
        // Tab stops once in a group of radio buttons: at the one that is chosen.
        if (element instanceof HTMLInputElement && element.type === 'radio' && !element.checked) {
            const group = frame.querySelector(
                `input[type="radio"][name="${CSS.escape(element.name)}"]:checked`,
            );
            if (group && element.name) return false;
        }
        return (
            element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden'
        );
    });
}

function onKeyDown(event: KeyboardEvent) {
    const top = layers.at(-1);
    const inEditor =
        event.key === 'Escape' && (event.target as Element | null)?.closest?.('.ProseMirror');
    if (!top || (event.defaultPrevented && !inEditor) || event.isComposing) return;
    // A <dialog> of the browser's own lies above everything here and looks after its own keys.
    const native = document.activeElement?.closest('dialog[open]');
    if (native && !native.contains(top.frame)) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        top.close();
        return;
    }
    if (event.key !== 'Tab') return;
    const active = document.activeElement;
    const inside = active === top.frame || top.frame.contains(active);
    // A list that a field of the dialog has opened elsewhere on the page keeps its own focus.
    if (!inside && active && active !== document.body) return;
    const stops = tabbable(top.frame);
    const edge = event.shiftKey ? stops[0] : stops.at(-1);
    if (!inside || !stops.length || active === edge || active === top.frame) {
        // From the frame itself, Tab goes on by itself to the first control.
        if (active === top.frame && stops.length && !event.shiftKey) return;
        event.preventDefault();
        (event.shiftKey ? stops.at(-1) : stops[0])?.focus();
    }
}

function open(layer: Layer): () => void {
    const { frame } = layer;
    const active = document.activeElement;
    const before =
        active && active !== document.body && !frame.contains(active)
            ? active
            : recent.find((control) => !frame.contains(control));
    if (!layers.length) document.addEventListener('keydown', onKeyDown);
    layers.push(layer);
    if (!frame.contains(active)) {
        const first = frame.querySelector<HTMLElement>('[data-autofocus]') ?? frame;
        first.focus({ preventScroll: true });
        if (first.dataset.autofocus === 'select' && 'select' in first)
            (first as HTMLInputElement).select();
    }
    return () => {
        const wasOnTop = layers.at(-1) === layer;
        layers.splice(layers.indexOf(layer), 1);
        if (!layers.length) document.removeEventListener('keydown', onKeyDown);
        // Focus that has already moved on to something else stays there.
        const now = document.activeElement;
        const free = !now || now === document.body || frame.contains(now);
        if (wasOnTop && free && before instanceof HTMLElement && before.isConnected)
            before.focus({ preventScroll: true });
    };
}

export default function useModalDialog(
    onClose: () => void,
    {
        role = 'dialog',
        closeOnBackdrop = true,
    }: { role?: 'dialog' | 'alertdialog'; closeOnBackdrop?: boolean } = {},
) {
    const [frame, setFrame] = useState<HTMLElement | null>(null);
    const closeRef = useRef(onClose);
    useEffect(() => {
        closeRef.current = onClose;
    });
    useEffect(
        () => (frame ? open({ frame, close: () => closeRef.current() }) : undefined),
        [frame],
    );
    useDocumentScrollLock(Boolean(frame));

    return {
        frame: {
            ref: setFrame,
            role,
            'aria-modal': true,
            'data-iarf-dialog': '',
            tabIndex: -1,
        } as const,
        backdrop: {
            role: 'presentation',
            // On pressing, not on letting go: selecting text and ending outside does not close.
            onMouseDown: (event: MouseEvent) => {
                if (event.button !== 0 || event.target !== event.currentTarget) return;
                // Pressing on nothing would take the focus away: from the dialog, or from where it returns to.
                event.preventDefault();
                if (closeOnBackdrop) onClose();
            },
        } as const,
    };
}
