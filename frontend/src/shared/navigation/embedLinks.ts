import type { MouseEvent } from 'react';

/**
 * An embedded page can show only the pages its own routes cover. A link to any other page is
 * followed as an ordinary page load, since the embed would otherwise go blank or change only the
 * address. A link that stays in the embed is left to its router, and one that is no page of the app
 * (a file or a picture that opens larger) to its own handler.
 */
export const followLinkOutOfEmbed = (
    event: MouseEvent<HTMLElement>,
    staysInEmbed: (pathname: string) => boolean,
    open: (href: string) => void = (href) => window.location.assign(href),
): void => {
    if (event.defaultPrevented || event.button !== 0) return;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!(link instanceof HTMLAnchorElement)) return;
    if (link.origin !== window.location.origin || (link.target && link.target !== '_self')) return;
    const appRoot = window.IARF_Settings?.app_root || '/network';
    if (!`${link.pathname}/`.startsWith(`${appRoot}/`) || staysInEmbed(link.pathname)) return;
    event.preventDefault();
    open(link.href);
};
