import { withRoutePrefix } from '@/shared/navigation/routePrefix';

/** The sign-in address that brings the reader back to an app path afterwards. */
export const getLoginUrl = (targetPath: string) => {
    const settings = window.IARF_Settings || {};
    const fallback = '/wp-login.php';
    // The app path is basename-relative; sign-in returns to the document URL.
    const returnTo = `${window.location.origin}${withRoutePrefix(targetPath)}`;
    try {
        const url = new URL(settings.login_url || fallback, window.location.origin);
        url.searchParams.set('redirect_to', returnTo);
        return url.toString();
    } catch {
        return `${fallback}?redirect_to=${encodeURIComponent(returnTo)}`;
    }
};
