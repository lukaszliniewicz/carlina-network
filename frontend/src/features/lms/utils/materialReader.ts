import type { CourseMaterial } from '@/types';
import { isSafeHttpUrl } from './resourceDocumentTranslations';

/** A protected download carries the current REST nonce; other safe addresses pass unchanged. */
export const withCurrentRestNonce = (rawUrl: string): string => {
    if (!isSafeHttpUrl(rawUrl)) return '';
    try {
        const url = new URL(rawUrl, window.location.origin);
        const isProtectedDownload =
            url.origin === window.location.origin &&
            (url.pathname.includes('/wp-json/iarf-lms/v1/courses/') ||
                url.pathname.includes('/wp-json/free-library/v1/downloads/'));
        if (!isProtectedDownload) return url.toString();
        const nonce = window.IARF_Settings?.nonce;
        url.searchParams.delete('_wpnonce');
        if (nonce) url.searchParams.set('_wpnonce', nonce);
        return url.toString();
    } catch {
        return '';
    }
};

/** The same-origin Library reader address of a PDF or EPUB material, or ''. */
export const getReaderUrl = (att: CourseMaterial): string => {
    if (!att.reader_url || !['pdf', 'epub'].includes(att.reader_format || '')) return '';
    if (!isSafeHttpUrl(att.reader_url)) return '';
    try {
        const url = new URL(att.reader_url, window.location.origin);
        return url.origin === window.location.origin && /\/reader\/[1-9]\d*\/?$/.test(url.pathname)
            ? url.toString()
            : '';
    } catch {
        return '';
    }
};
