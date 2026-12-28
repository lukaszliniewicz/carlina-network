/** The Library owns the personal workspace, including saved books and settings. */
export function getLibraryWorkspaceUrl() {
    const base = window.IARF_Settings?.library_page_url;
    if (!base) return '';
    try {
        const url = new URL(base, window.location.origin);
        if (!['http:', 'https:'].includes(url.protocol)) return '';
        url.pathname = `${url.pathname.replace(/\/+$/, '')}/my-library`;
        url.search = '';
        url.hash = '';
        return url.href;
    } catch {
        return '';
    }
}
