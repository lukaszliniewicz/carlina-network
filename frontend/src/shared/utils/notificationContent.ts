import { sanitizeHtml } from '@/shared/security/sanitizeHtml';
import { __ } from '@/shared/i18n/wordpress';

export interface NotificationContent {
    bp_formatted?: {
        text?: string;
        link?: string;
    };
    description?: { rendered?: string };
}

export function getNotificationText(note: NotificationContent): string {
    for (const value of [note.bp_formatted?.text, note.description?.rendered]) {
        if (!value?.trim()) continue;

        // Plugin formatters may include anchors. The notification card already owns
        // navigation, so keep their readable text without nesting links or markup.
        const template = document.createElement('template');
        template.innerHTML = sanitizeHtml(value, 'inline');
        const text = template.content.textContent?.trim();
        if (text) return text;
    }

    return __('Notification details are unavailable.', 'iarf-network');
}

export function getNotificationLink(note: NotificationContent): string {
    return note.bp_formatted?.link?.trim() || '';
}
