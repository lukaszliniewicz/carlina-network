import { useLayoutEffect, useMemo } from 'react';
import type { ReactNode } from 'react';
import { bindAppearanceBoundary } from './boundary';

import { AppearanceContext } from './owner';
import type { OwnerContext } from './owner';

export function AppearanceProvider({
    owner,
    localeContext,
    children,
}: OwnerContext & { children: ReactNode }) {
    useLayoutEffect(() => {
        if (!owner) return undefined;
        const priorLang = owner.getAttribute('lang');
        const priorDir = owner.getAttribute('dir');
        if (localeContext) {
            owner.setAttribute('lang', localeContext.htmlLang);
            owner.setAttribute('dir', localeContext.direction);
        }
        const unbind = bindAppearanceBoundary(owner, owner, localeContext);
        return () => {
            unbind();
            if (priorLang === null) owner.removeAttribute('lang');
            else owner.setAttribute('lang', priorLang);
            if (priorDir === null) owner.removeAttribute('dir');
            else owner.setAttribute('dir', priorDir);
        };
    }, [owner, localeContext]);
    const value = useMemo(() => ({ owner, localeContext }), [owner, localeContext]);
    return <AppearanceContext value={value}>{children}</AppearanceContext>;
}
