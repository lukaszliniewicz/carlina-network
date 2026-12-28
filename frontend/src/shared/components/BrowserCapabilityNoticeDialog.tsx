import { useEffect, useMemo, useState } from 'react';
import Icon, { type ShellIconName } from './ShellIcon';
import { Button, Dialog } from './ui';
import {
    BROWSER_CAPABILITY_NOTICE_EVENT,
    type BrowserCapabilityNotice,
    type BrowserCapabilityNoticeKind,
} from '@/shared/utils/browserCapabilityNotice';
import { __ } from '@/shared/i18n/wordpress';

const looks: Record<BrowserCapabilityNoticeKind, { icon: ShellIconName; badge: string }> = {
    info: { icon: 'download', badge: 'bg-blue-50 text-blue-700' },
    success: { icon: 'check', badge: 'bg-green-50 text-green-700' },
    warning: { icon: 'bell-slash', badge: 'bg-amber-50 text-amber-700' },
    error: { icon: 'bell-slash', badge: 'bg-red-50 text-red-700' },
};

function NoticeBody({ message }: { message: string }) {
    const parts = useMemo(() => {
        const lines = message
            .split('\n')
            .map((line) => line.trim())
            .filter(Boolean);
        const prose: string[] = [];
        const steps: string[] = [];

        for (const line of lines) {
            const step = line.match(/^\d+\.\s+(.+)$/);
            if (step) {
                steps.push(step[1]);
            } else {
                prose.push(line);
            }
        }

        return { prose, steps };
    }, [message]);

    return (
        <div className="space-y-3 text-sm leading-6 text-slate-700">
            {parts.prose.map((line) => (
                <p key={line} className="m-0">
                    {line}
                </p>
            ))}
            {parts.steps.length > 0 && (
                <ol className="m-0 list-decimal space-y-2 pl-5">
                    {parts.steps.map((step) => (
                        <li key={step} className="pl-1">
                            {step}
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}

export default function BrowserCapabilityNoticeDialog() {
    const [notice, setNotice] = useState<BrowserCapabilityNotice | null>(null);

    useEffect(() => {
        const handleNotice = (event: Event) => {
            event.preventDefault();
            event.stopImmediatePropagation();
            setNotice((event as CustomEvent<BrowserCapabilityNotice>).detail);
        };

        window.addEventListener(BROWSER_CAPABILITY_NOTICE_EVENT, handleNotice);
        return () => window.removeEventListener(BROWSER_CAPABILITY_NOTICE_EVENT, handleNotice);
    }, []);

    if (!notice) return null;

    const look = looks[notice.kind || 'info'];
    const close = () => setNotice(null);

    return (
        <Dialog
            title={
                <span className="flex items-center gap-3">
                    <span
                        className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full ${look.badge}`}
                    >
                        <Icon name={notice.icon || look.icon} size={20} />
                    </span>
                    {notice.title}
                </span>
            }
            onClose={close}
            footer={
                <Button variant="primary" onClick={close}>
                    {notice.primaryLabel || __('Got it', 'iarf-network')}
                </Button>
            }
        >
            <NoticeBody message={notice.message} />
        </Dialog>
    );
}
