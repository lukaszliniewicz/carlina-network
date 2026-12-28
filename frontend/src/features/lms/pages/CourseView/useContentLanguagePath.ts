import { useCallback } from 'react';
import { useLocation } from 'react-router';
import { searchWithoutLanguage } from '@/shared/navigation/prefixedRoutes';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import { preserveCourseContentLanguage } from './contentLanguagePreference';

/**
 * An in-course path that keeps the content language of the address. Under a language prefix the
 * path carries the content language, so only a draft preview flag travels with in-course links.
 */
export function useContentLanguagePath(): (path: string) => string {
    const location = useLocation();
    return useCallback(
        (path: string) =>
            preserveCourseContentLanguage(
                path,
                ROUTE_PREFIX ? searchWithoutLanguage(location.search) : location.search,
            ),
        [location.search],
    );
}
