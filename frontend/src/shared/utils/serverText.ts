/**
 * Text the server sends with HTML entities in it, such as "Women&#8217;s Network". It is decoded once,
 * where the answer arrives, so a name reads the same in a heading, a sentence and an alt text.
 */
export const decodeHtmlText = (value: string): string => {
    if (!value.includes('&')) return value;
    return new DOMParser().parseFromString(value, 'text/html').documentElement.textContent ?? value;
};
