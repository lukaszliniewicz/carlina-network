import { isPandataskOwnedRoute, toDocumentHref } from './networkNavPolicy';

export type NetworkNavigationOptions = {
    replace?: boolean;
    state?: unknown;
};

export function navigateNetworkPath(path: string, options: NetworkNavigationOptions = {}) {
    if (window.IARF_NETWORK_SHELL_MODE || isPandataskOwnedRoute(path)) {
        const href = toDocumentHref(path);
        if (options.replace) {
            window.location.replace(href);
        } else {
            window.location.assign(href);
        }
        return;
    }

    window.dispatchEvent(
        new CustomEvent('iarf-app-navigate', {
            detail: { path, options },
        }),
    );
}

export function handleNetworkLinkClick(
    event: MouseEvent<HTMLAnchorElement>,
    path: string,
    options: NetworkNavigationOptions = {},
) {
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }

    event.preventDefault();
    navigateNetworkPath(path, options);
}
import type { MouseEvent } from 'react';
