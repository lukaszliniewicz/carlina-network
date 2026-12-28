import { matchPath } from 'react-router';

const courseSections = new Set([
    'about',
    'content',
    'resources',
    'work',
    'progress',
    'contributors',
    'students',
    'discussion',
    'notifications',
]);

/** Section and session changes share a canvas; editors and other items do not. */
export function courseScrollScope(pathname: string, appRoot: string): string | undefined {
    for (const pattern of [
        `${appRoot}/courses/:id`,
        `${appRoot}/courses/:id/:tab`,
        `${appRoot}/courses/:id/content/:session`,
    ]) {
        const match = matchPath(pattern, pathname);
        if (
            match &&
            match.params.id !== 'create' &&
            (!match.params.tab || courseSections.has(match.params.tab))
        ) {
            return match.params.id;
        }
    }
    return undefined;
}
