import { useLayoutEffect, useRef } from 'react';
import { useAppearanceOwner } from '../appearance/owner';
import { bindAppearanceBoundary } from '../appearance/boundary';
import type { CSSProperties, FormEvent, ReactNode } from 'react';
import { createPortal } from 'react-dom';

type ScopedPortalProps = {
    children: ReactNode;
    target?: Element | DocumentFragment | null;
    className?: string;
    style?: CSSProperties;
};

export default function ScopedPortal({
    children,
    target,
    className = '',
    style,
}: ScopedPortalProps) {
    const { owner, localeContext } = useAppearanceOwner();
    const boundaryRef = useRef<HTMLDivElement>(null);
    useLayoutEffect(
        () =>
            boundaryRef.current
                ? bindAppearanceBoundary(boundaryRef.current, owner, localeContext)
                : undefined,
        [owner, localeContext, target],
    );
    const portalTarget = target ?? (typeof document !== 'undefined' ? document.body : null);

    if (!portalTarget) return null;

    const classes = ['iarf-network', className].filter(Boolean).join(' ');

    return createPortal(
        <div
            ref={boundaryRef}
            className={classes}
            style={{ display: 'contents', ...style }}
            onSubmit={stopSubmitBubbling}
        >
            {children}
        </div>,
        portalTarget,
    );
}

// React bubbles submit events through portals, so without this a form inside
// the dialog would also submit the form that encloses the dialog in the tree.
function stopSubmitBubbling(event: FormEvent<HTMLDivElement>) {
    event.stopPropagation();
}
