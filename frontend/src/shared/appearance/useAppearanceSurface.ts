import { useLayoutEffect } from 'react';
import type { RefObject } from 'react';
import { bindAppearanceBoundary } from './boundary';
import { useAppearanceOwner } from './owner';

export function useAppearanceSurface(ref: RefObject<HTMLElement | null>) {
    const { localeContext } = useAppearanceOwner();
    useLayoutEffect(
        () =>
            ref.current
                ? bindAppearanceBoundary(ref.current, ref.current, localeContext)
                : undefined,
        [ref, localeContext],
    );
}

/**
 * Bind a descendant element to the nearest owned v1 boundary (the context
 * owner). Unlike useAppearanceSurface (self-owned), this keeps plain
 * in-tree roots — e.g. the Layout route canvas — on the owner's palette in
 * neutral-theme standalone installs where no document host sets
 * `html[data-iarf-mode]`, without watching or mutating the document.
 */
export function useAppearanceDescendant(ref: RefObject<HTMLElement | null>) {
    const { owner, localeContext } = useAppearanceOwner();
    useLayoutEffect(
        () => (ref.current ? bindAppearanceBoundary(ref.current, owner, localeContext) : undefined),
        [ref, owner, localeContext],
    );
}
