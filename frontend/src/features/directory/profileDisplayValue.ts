import type { XProfileField } from '@/api';

const escapeHtml = (text: string): string =>
    text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/**
 * A choice answer in the reader's language, as markup for the views that print stored answers
 * as HTML. The server sends `display_value` (plain text) only when a translation differs; the
 * stored `value` still decides membership status and entity links.
 */
export function displayValueHtml(field?: XProfileField | null): string | null {
    const shown = field?.display_value;
    if (shown === undefined || shown === null) return null;
    const text = Array.isArray(shown) ? shown.join(', ') : String(shown);
    return text === '' ? null : escapeHtml(text);
}
