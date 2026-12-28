import { NavLink, useLocation } from 'react-router';
import type { NavLinkProps, To } from 'react-router';
import type { MouseEventHandler, ReactNode } from 'react';
import {
    isActiveHref,
    shouldUseDocumentNavigation,
    toHref,
    toDocumentHref,
} from './networkNavPolicy';

interface NetworkNavLinkProps {
    to: To;
    children?: ReactNode;
    className?: NavLinkProps['className'];
    end?: boolean;
    onClick?: MouseEventHandler<HTMLAnchorElement>;
}

export default function NetworkNavLink({
    to,
    children,
    className = '',
    end = false,
    onClick,
}: NetworkNavLinkProps) {
    const location = useLocation();
    const href = toHref(to);

    if (shouldUseDocumentNavigation(to, location.pathname)) {
        const isActive = isActiveHref(href, location.pathname, Boolean(end));
        const resolvedClassName =
            typeof className === 'function'
                ? className({ isActive, isPending: false, isTransitioning: false })
                : className;

        return (
            <a href={toDocumentHref(to)} className={resolvedClassName} onClick={onClick}>
                {children}
            </a>
        );
    }

    return (
        <NavLink to={to} className={className} end={end} onClick={onClick}>
            {children}
        </NavLink>
    );
}
