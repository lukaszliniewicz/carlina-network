/**
 * The feed's address after a choice of theme and topic. Choosing the hub itself, which has neither,
 * also leaves any tag filter, so that the posts it shows are the whole feed again.
 */
export function feedAddressForTheme(
    current: URLSearchParams,
    theme: string | null,
    topic: string | null,
): URLSearchParams {
    const params = new URLSearchParams(current);
    if (theme) params.set('theme', theme);
    else params.delete('theme');
    if (topic) params.set('topic', topic);
    else params.delete('topic');
    if (!theme && !topic) params.delete('tag');
    return params;
}
