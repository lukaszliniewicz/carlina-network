import { __ } from '@/shared/i18n/wordpress';

export type ToastKind = 'info' | 'success' | 'warning' | 'error' | 'message';

export type ToastAction = {
    label: string;
    onClick: () => void | Promise<void>;
};

export type ToastOptions = {
    id?: string;
    kind?: ToastKind;
    title?: string;
    message: string;
    duration?: number | null;
    // 'bottom' (default) rises above the floating launcher; 'top' sits below
    // the site header. The persistent PWA update prompt uses 'top' so it
    // never covers the lowest rows or the launcher on a phone.
    placement?: 'top' | 'bottom';
    action?: ToastAction;
    secondaryAction?: ToastAction;
    onClick?: () => void;
    onDismiss?: () => void;
};

export type ToastRecord = ToastOptions & {
    id: string;
    kind: ToastKind;
    createdAt: number;
};

export const TOAST_SHOW_EVENT = 'iarf-toast-show';
export const TOAST_DISMISS_EVENT = 'iarf-toast-dismiss';

let sequence = 0;
let hostReady = false;
const pendingToasts = new Map<string, ToastRecord>();

const defaultTitles = (): Record<ToastKind, string> => ({
    info: __('Notice', 'iarf-network'),
    success: __('Success', 'iarf-network'),
    warning: __('Please note', 'iarf-network'),
    error: __('Something went wrong', 'iarf-network'),
    message: __('New message', 'iarf-network'),
});

const defaultDurations: Record<ToastKind, number> = {
    info: 5000,
    success: 5000,
    warning: 7000,
    error: 8000,
    message: 8000,
};

function show(options: ToastOptions): string {
    const kind = options.kind || 'info';
    const id = options.id || `toast-${Date.now()}-${(sequence += 1)}`;
    const record: ToastRecord = {
        ...options,
        id,
        kind,
        title: options.title || defaultTitles()[kind],
        duration: options.duration === undefined ? defaultDurations[kind] : options.duration,
        createdAt: Date.now(),
    };

    if (hostReady) {
        window.dispatchEvent(new CustomEvent<ToastRecord>(TOAST_SHOW_EVENT, { detail: record }));
    } else {
        pendingToasts.set(id, record);
    }
    return id;
}

export function connectToastHost(): ToastRecord[] {
    hostReady = true;
    const pending = [...pendingToasts.values()];
    pendingToasts.clear();
    return pending;
}

export function disconnectToastHost(): void {
    hostReady = false;
}

function withKind(kind: ToastKind) {
    return (message: string, options: Omit<ToastOptions, 'kind' | 'message'> = {}) =>
        show({ ...options, kind, message });
}

export const toast = {
    show,
    info: withKind('info'),
    success: withKind('success'),
    warning: withKind('warning'),
    error: withKind('error'),
    message: withKind('message'),
    dismiss(id?: string) {
        if (id) pendingToasts.delete(id);
        else pendingToasts.clear();
        window.dispatchEvent(
            new CustomEvent<string | undefined>(TOAST_DISMISS_EVENT, { detail: id }),
        );
    },
};

declare global {
    interface Window {
        IARF_TOAST?: typeof toast;
    }
}

if (typeof window !== 'undefined') {
    window.IARF_TOAST = toast;
}
