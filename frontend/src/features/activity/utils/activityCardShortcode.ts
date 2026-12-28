const cardShortcode =
    /\[(?:free-library-activity-card|free-library-comment-activity-card|iarf-cal-activity-card)\b/;

/**
 * A card a Network feature draws from a shortcode. The stored text of such a post is the shortcode, so
 * its body is not offered for editing; its title, topic and theme still are.
 */
export function hasActivityCardShortcode(storedText: string): boolean {
    return cardShortcode.test(storedText);
}
