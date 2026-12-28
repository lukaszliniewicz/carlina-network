/** The bottom of whatever the site keeps fixed at the top: the admin bar, the theme's header. */
export function coveredTop(): number {
    let bottom = 0;
    for (const selector of ['#wpadminbar', '#masthead']) {
        const element = document.querySelector(selector);
        if (!element) continue;
        const { position } = window.getComputedStyle(element);
        if (position !== 'fixed' && position !== 'sticky') continue;
        bottom = Math.max(bottom, element.getBoundingClientRect().bottom);
    }
    return Math.max(0, Math.round(bottom));
}
