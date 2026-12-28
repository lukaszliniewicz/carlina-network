/** Elements that are a post's content on their own: a picture, a video or embed, a table or a figure. */
const MEDIA_SELECTOR = 'img, iframe, video, audio, table, figure';

/**
 * Whether a post's HTML holds anything a reader sees: text, or one of the media elements above.
 * Every composer and reply form asks this one question. DOMParser builds an inert document, so the
 * markup is not run or loaded while it is read.
 */
export function hasPostContent(html: string): boolean {
    if (!html) return false;
    const body = new DOMParser().parseFromString(html, 'text/html').body;
    const text = (body.textContent || '').replace(/\u00a0/g, ' ').trim();
    return text.length > 0 || body.querySelector(MEDIA_SELECTOR) !== null;
}
