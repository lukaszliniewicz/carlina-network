export const YOUTUBE_TITLE_MAX_LENGTH = 100;
export const YOUTUBE_DESCRIPTION_MAX_LENGTH = 5000;

export const normalizeYouTubeTitle = (value: string, fallback = '') =>
    (value.trim() || fallback.trim()).slice(0, YOUTUBE_TITLE_MAX_LENGTH);

export const normalizeYouTubeDescription = (value: string) =>
    value.slice(0, YOUTUBE_DESCRIPTION_MAX_LENGTH);

// Line breaks in the HTML: a br is a line break, a block element starts and ends a paragraph.
const htmlLineBreaks = (value: string) =>
    value
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/?(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|tr|table)(?:\s[^>]*)?>/gi, '\n\n');

// Blank lines between paragraphs stay, and runs of them collapse to one.
const tidyLines = (value: string) =>
    value
        .replace(/[ \t\u00a0]*\n[ \t\u00a0]*/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();

export const youtubeDescriptionDefault = (value: string) => {
    if (!value) return '';
    if (typeof document === 'undefined') {
        return normalizeYouTubeDescription(
            tidyLines(
                htmlLineBreaks(value)
                    .replace(/<[^>]*>/g, ' ')
                    .replace(/[ \t\u00a0]+/g, ' '),
            ),
        );
    }
    const element = document.createElement('div');
    element.innerHTML = htmlLineBreaks(value);
    return normalizeYouTubeDescription(tidyLines(element.textContent || element.innerText || ''));
};
