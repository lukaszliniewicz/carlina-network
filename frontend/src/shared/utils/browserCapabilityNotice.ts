import type { ShellIconName } from '@/shared/components/ShellIcon';
import { toast } from '@/shared/feedback/toast';

export type BrowserCapabilityNoticeKind = 'info' | 'success' | 'warning' | 'error';

export type BrowserCapabilityNotice = {
    title: string;
    message: string;
    kind?: BrowserCapabilityNoticeKind;
    icon?: ShellIconName;
    primaryLabel?: string;
};

export const BROWSER_CAPABILITY_NOTICE_EVENT = 'iarf-browser-capability-notice';

export function showBrowserCapabilityNotice(notice: BrowserCapabilityNotice): void {
    const event = new CustomEvent<BrowserCapabilityNotice>(BROWSER_CAPABILITY_NOTICE_EVENT, {
        detail: notice,
        cancelable: true,
    });

    window.dispatchEvent(event);

    if (!event.defaultPrevented) {
        toast.show({
            kind: notice.kind || 'info',
            title: notice.title,
            message: notice.message,
            duration: notice.kind === 'error' ? 8000 : 7000,
        });
    }
}
