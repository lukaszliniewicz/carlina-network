import { useEffect, useRef } from 'react';
import { useLocation } from 'react-router';
import { courseEquivalentLanguages, resolvePrefixedNavigation } from './prefixedRoutes';

/**
 * Keeps a language-prefixed page honest about which document it is.
 *
 * Within one course's learner pages the app navigates in place under the
 * prefix. Links elsewhere are document links already; this catches any other
 * router move and opens the document that owns it. The router has already
 * written the new address by then, so the document replaces that history
 * entry instead of adding one after it: Back returns to the page the reader
 * came from, never to a prefixed address the server would not serve.
 */
export default function PrefixedRouteGuard({
    language,
    appRoot,
    prefixedCatalogue,
}: {
    language: string;
    appRoot: string;
    prefixedCatalogue: boolean;
}) {
    const location = useLocation();
    const previousPathnameRef = useRef(location.pathname);

    useEffect(() => {
        const decision = resolvePrefixedNavigation({
            previousPathname: previousPathnameRef.current,
            pathname: location.pathname,
            search: location.search,
            hash: location.hash,
            language,
            appRoot,
            courseLanguages: courseEquivalentLanguages,
            prefixedCatalogue,
        });
        if (decision.kind === 'stay') {
            previousPathnameRef.current = location.pathname;
            return;
        }
        window.location.replace(new URL(decision.href, window.location.origin).toString());
    }, [appRoot, language, location.hash, location.pathname, location.search, prefixedCatalogue]);

    return null;
}
