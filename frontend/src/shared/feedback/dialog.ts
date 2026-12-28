export type DialogTone = 'default' | 'danger';

type BaseDialogOptions = {
    title?: string;
    message: string;
    confirmLabel?: string;
    cancelLabel?: string;
    tone?: DialogTone;
};

export type ConfirmDialogOptions = BaseDialogOptions;

export type PromptDialogOptions = BaseDialogOptions & {
    initialValue?: string;
    inputLabel?: string;
    placeholder?: string;
    required?: boolean;
    multiline?: boolean;
};

export type DialogRequest = {
    id: string;
    kind: 'confirm' | 'prompt';
    options: ConfirmDialogOptions | PromptDialogOptions;
    resolve: (value: boolean | string | null) => void;
};

export const DIALOG_REQUEST_EVENT = 'iarf-dialog-request';

let sequence = 0;
let hostReady = false;
const pendingRequests: DialogRequest[] = [];

export function connectDialogHost(): DialogRequest[] {
    hostReady = true;
    return pendingRequests.splice(0);
}

export function disconnectDialogHost(): void {
    hostReady = false;
}

function request<T extends boolean | string | null>(
    kind: DialogRequest['kind'],
    options: ConfirmDialogOptions | PromptDialogOptions,
): Promise<T> {
    return new Promise<T>((resolve) => {
        const detail: DialogRequest = {
            id: `dialog-${Date.now()}-${(sequence += 1)}`,
            kind,
            options,
            resolve: resolve as DialogRequest['resolve'],
        };
        if (hostReady) {
            window.dispatchEvent(new CustomEvent<DialogRequest>(DIALOG_REQUEST_EVENT, { detail }));
        } else {
            pendingRequests.push(detail);
        }
    });
}

export function confirmDialog(messageOrOptions: string | ConfirmDialogOptions): Promise<boolean> {
    const options =
        typeof messageOrOptions === 'string' ? { message: messageOrOptions } : messageOrOptions;
    return request<boolean>('confirm', options);
}

export function promptDialog(
    messageOrOptions: string | PromptDialogOptions,
    initialValue = '',
): Promise<string | null> {
    const options =
        typeof messageOrOptions === 'string'
            ? { message: messageOrOptions, initialValue }
            : messageOrOptions;
    return request<string | null>('prompt', options);
}
