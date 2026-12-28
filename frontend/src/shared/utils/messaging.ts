import { __ } from '../i18n/wordpress.ts';
import { displayLocale } from '../i18n/locale.ts';

export const formatTime = (dateString: string | null | undefined): string => {
    if (!dateString) return __('Just now', 'iarf-network');
    const date = new Date(dateString);
    if (isNaN(date.getTime())) return '';
    return date.toLocaleTimeString(displayLocale(), { hour: '2-digit', minute: '2-digit' });
};
