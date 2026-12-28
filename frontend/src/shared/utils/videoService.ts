/**
 * The video service a meeting's link points to, by its host. The names are the services' own, so they are
 * not translated. A link to any other host has no name, and the app then calls it an online meeting.
 */
const SERVICES: ReadonlyArray<readonly [RegExp, string]> = [
    [/(^|\.)zoom\.us$/i, 'Zoom'],
    [/(^|\.)meet\.google\.com$/i, 'Google Meet'],
    [/(^|\.)teams\.microsoft\.com$/i, 'Teams'],
    [/(^|\.)teams\.live\.com$/i, 'Teams'],
    [/(^|\.)jit\.si$/i, 'Jitsi'],
    [/(^|\.)webex\.com$/i, 'Webex'],
];

/** The name of the video service a link is for, or '' when its host is not one that has a name. */
export function videoServiceName(url: string): string {
    let host: string;
    try {
        host = new URL(url).hostname;
    } catch {
        return '';
    }
    return SERVICES.find(([pattern]) => pattern.test(host))?.[1] ?? '';
}
