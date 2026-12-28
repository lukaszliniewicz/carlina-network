import type { ComponentType, HTMLAttributes, ReactNode, Ref } from 'react';

/** A link as the surface follows it: inside the app without loading a page, elsewhere by loading it. */
export type SidebarLinkComponent = ComponentType<
    HTMLAttributes<HTMLAnchorElement> & {
        to: string;
        ref?: Ref<HTMLAnchorElement>;
        children?: ReactNode;
    }
>;

/**
 * Follows an address that needs something saved first. A page load waits a moment for `saved`,
 * so that the next page already counts with it.
 */
export type GoTo = (href: string, saved?: Promise<unknown>) => void;

export interface SidebarGroup {
    id: number | string;
    name: string;
    link: string;
    avatar?: string;
}

/** What every panel gets. */
export interface PanelProps {
    Link: SidebarLinkComponent;
    go: GoTo;
    /** A link in the panel was followed. */
    onNavigate: () => void;
}
