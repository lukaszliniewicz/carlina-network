/**
 * The frames a post may embed. Only https addresses on these hosts are shown, and a shown frame runs
 * sandboxed. The display path and the rich-text editor read the same list.
 */
export const TRUSTED_EMBED_HOSTS: ReadonlySet<string> = new Set([
    'drive.google.com',
    'docs.google.com',
    'player.vimeo.com',
    'vimeo.com',
    'www.youtube.com',
    'youtube.com',
    'www.youtube-nocookie.com',
    'youtube-nocookie.com',
]);

export const EMBED_FRAME_SANDBOX =
    'allow-downloads allow-forms allow-popups allow-presentation allow-same-origin allow-scripts';

/** An absolute https address on a trusted host. Relative addresses and every other scheme are refused. */
export const isTrustedEmbedSource = (value: string): boolean => {
    try {
        const url = new URL(value);
        return url.protocol === 'https:' && TRUSTED_EMBED_HOSTS.has(url.hostname.toLowerCase());
    } catch {
        return false;
    }
};
