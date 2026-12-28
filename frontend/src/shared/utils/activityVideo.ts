/** Only recognized video embeds are removed from the message when editing. */
export function videoEmbedUrl(value: string): string | null {
    try {
        const url = new URL(value);
        if (!['https:', 'http:'].includes(url.protocol)) return null;
        const host = url.hostname.toLowerCase().replace(/^www\./, '');
        let id = '';
        if (host === 'youtu.be') id = url.pathname.split('/')[1] || '';
        if (['youtube.com', 'm.youtube.com', 'youtube-nocookie.com'].includes(host)) {
            id =
                url.searchParams.get('v') ||
                url.pathname.match(/^\/(?:embed|shorts|live|v|e)\/([^/]+)/)?.[1] ||
                '';
        }
        if (/^[\w-]{11}$/.test(id)) return `https://www.youtube-nocookie.com/embed/${id}`;
        if (['vimeo.com', 'player.vimeo.com'].includes(host)) {
            const match = url.pathname.match(/^\/(?:video\/)?(\d+)(?:\/([\da-f]+))?\/?$/i);
            if (match) {
                const hash = url.searchParams.get('h') || match[2];
                return `https://player.vimeo.com/video/${match[1]}${hash ? `?h=${encodeURIComponent(hash)}` : ''}`;
            }
        }
    } catch {
        /* Invalid URLs stay in the form for correction. */
    }
    return null;
}

/** The YouTube id in a video address of any form YouTube uses, the privacy-enhanced host included. */
export function youtubeVideoId(value: string): string | null {
    const embed = videoEmbedUrl(value);
    return embed?.match(/^https:\/\/www\.youtube-nocookie\.com\/embed\/([\w-]{11})$/)?.[1] ?? null;
}

export function videoEmbedHtml(value: string): string {
    const src = videoEmbedUrl(value);
    return src
        ? `<div class="aspect-video"><iframe src="${src.replace(/&/g, '&amp;')}" title="Video" referrerpolicy="strict-origin-when-cross-origin" allow="fullscreen; picture-in-picture" allowfullscreen></iframe></div>`
        : '';
}

export function extractActivityVideos(html: string): { content: string; videoUrls: string[] } {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const videoUrls: string[] = [];
    doc.body.querySelectorAll('iframe, video').forEach((node) => {
        const src =
            node.getAttribute('src') || node.querySelector('source')?.getAttribute('src') || '';
        const isEmbed = node.tagName === 'IFRAME' && videoEmbedUrl(src);
        const isFile = node.tagName === 'VIDEO' && /^https?:\/\//i.test(src);
        if (!isEmbed && !isFile) return;
        videoUrls.push(src);
        const wrapper = node.parentElement;
        node.remove();
        if (
            wrapper &&
            wrapper !== doc.body &&
            !wrapper.textContent?.trim() &&
            !wrapper.querySelector('img, iframe, video, audio')
        )
            wrapper.remove();
    });
    return { content: videoUrls.length ? doc.body.innerHTML.trim() : html, videoUrls };
}

/**
 * The address a press starts. YouTube plays from its privacy-enhanced host with the settings the feed
 * always used; other embeds only gain autoplay. Empty when the address is not valid.
 */
export function playableVideoSrc(embedUrl: string): string {
    let url: URL;
    try {
        url = new URL(embedUrl);
    } catch {
        return '';
    }
    if (['www.youtube.com', 'www.youtube-nocookie.com'].includes(url.hostname)) {
        url.hostname = 'www.youtube-nocookie.com';
        url.searchParams.set('rel', '0');
        url.searchParams.set('iv_load_policy', '3');
        url.searchParams.set('playsinline', '1');
    }
    url.searchParams.set('autoplay', '1');
    return url.href;
}

/**
 * What a video address adds to a post: its embed when videoEmbedUrl() can embed it, otherwise the address
 * as a plain link. The server keeps no video element, so a link is the only form that survives saving.
 */
export function activityVideoHtml(url: string): string {
    const embed = videoEmbedHtml(url);
    if (embed) return embed;
    try {
        const parsed = new URL(url);
        if (!['http:', 'https:'].includes(parsed.protocol)) return '';
        const escaped = parsed.href
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;');
        return `<p><a href="${escaped}" rel="noopener noreferrer">${escaped}</a></p>`;
    } catch {
        return '';
    }
}
