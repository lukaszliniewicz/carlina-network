import { useState, useEffect, useCallback, type RefObject } from 'react';
import { releaseEmbeds } from '@/shared/security/heldEmbeds';

export interface TextSelection {
    html: string;
    activityId: string;
    authorName: string;
    position: { top: number; left: number };
}

export default function useTextSelection(containerRef: RefObject<HTMLElement | null>) {
    const [selection, setSelection] = useState<TextSelection | null>(null);

    const handleSelection = useCallback(
        (event: Event) => {
            if (
                event.type === 'mouseup' &&
                event.target instanceof Element &&
                event.target.closest('.iarf-quote-tooltip')
            ) {
                return;
            }

            const sel = window.getSelection();

            if (!sel || sel.rangeCount === 0 || sel.isCollapsed) {
                setSelection(null);
                return;
            }

            const container = containerRef.current;
            if (
                !container ||
                !container.contains(sel.anchorNode) ||
                !container.contains(sel.focusNode)
            ) {
                setSelection(null);
                return;
            }

            const getActivityElement = (node: Node | null): Element | null => {
                const element = node?.nodeType === Node.ELEMENT_NODE ? node : node?.parentElement;
                return element instanceof Element ? element.closest('[data-activity-id]') : null;
            };

            const activityEl = getActivityElement(sel.anchorNode);
            const focusActivityEl = getActivityElement(sel.focusNode);

            if (!activityEl || activityEl !== focusActivityEl) {
                setSelection(null);
                return;
            }

            const range = sel.getRangeAt(0);
            const rect = range.getBoundingClientRect();

            const div = document.createElement('div');
            div.appendChild(range.cloneContents());
            const html = releaseEmbeds(div.innerHTML);

            const activityId = activityEl.getAttribute('data-activity-id');
            if (!activityId) {
                setSelection(null);
                return;
            }

            setSelection({
                html,
                activityId,
                authorName: activityEl.getAttribute('data-author') || '',
                position: {
                    top: rect.top,
                    left: rect.left + rect.width / 2,
                },
            });
        },
        [containerRef],
    );

    useEffect(() => {
        document.addEventListener('mouseup', handleSelection);
        document.addEventListener('keyup', handleSelection);
        document.addEventListener('selectionchange', handleSelection);

        return () => {
            document.removeEventListener('mouseup', handleSelection);
            document.removeEventListener('keyup', handleSelection);
            document.removeEventListener('selectionchange', handleSelection);
        };
    }, [handleSelection]);

    const clearSelection = () => {
        window.getSelection()?.removeAllRanges();
        setSelection(null);
    };

    return { selection, clearSelection };
}
