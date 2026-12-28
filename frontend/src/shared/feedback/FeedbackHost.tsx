import { useCallback, useEffect, useRef, useState } from 'react';
import Icon from '@/shared/components/Icon';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import {
    connectDialogHost,
    DIALOG_REQUEST_EVENT,
    disconnectDialogHost,
    type DialogRequest,
    type PromptDialogOptions,
} from './dialog';
import {
    connectToastHost,
    disconnectToastHost,
    TOAST_DISMISS_EVENT,
    TOAST_SHOW_EVENT,
    type ToastKind,
    type ToastRecord,
} from './toast';
import { __, sprintf } from '@/shared/i18n/wordpress';

const MAX_VISIBLE_TOASTS = 5;

/** A message read out by the live areas: a new value and a new key make a screen reader say it again. */
type Announcement = { id: number; text: string };

const toastPresentation: Record<ToastKind, { icon: string; border: string; badge: string }> = {
    info: { icon: 'info-circle', border: 'border-blue-500', badge: 'bg-blue-50 text-blue-700' },
    success: {
        icon: 'check',
        border: 'border-emerald-500',
        badge: 'bg-emerald-50 text-emerald-700',
    },
    warning: {
        icon: 'triangle-exclamation',
        border: 'border-amber-500',
        badge: 'bg-amber-50 text-amber-700',
    },
    error: {
        icon: 'circle-exclamation',
        border: 'border-red-500',
        badge: 'bg-red-50 text-red-700',
    },
    message: { icon: 'comment-dots', border: 'border-primary', badge: 'bg-blue-50 text-primary' },
};

function ToastCard({ item, dismiss }: { item: ToastRecord; dismiss: (id: string) => void }) {
    const presentation = toastPresentation[item.kind];
    const timerRef = useRef<number | null>(null);
    const startedAtRef = useRef(0);
    const remainingRef = useRef(item.duration || 0);

    const pauseTimer = useCallback(() => {
        if (timerRef.current === null) return;
        window.clearTimeout(timerRef.current);
        timerRef.current = null;
        remainingRef.current = Math.max(
            0,
            remainingRef.current - (Date.now() - startedAtRef.current),
        );
    }, []);

    const startTimer = useCallback(() => {
        if (item.duration === null || remainingRef.current <= 0 || timerRef.current !== null)
            return;
        startedAtRef.current = Date.now();
        timerRef.current = window.setTimeout(() => dismiss(item.id), remainingRef.current);
    }, [dismiss, item.duration, item.id]);

    useEffect(() => {
        remainingRef.current = item.duration || 0;
        startTimer();
        return pauseTimer;
    }, [item.createdAt, item.duration, pauseTimer, startTimer]);

    const runAction = async (action: NonNullable<ToastRecord['action']>) => {
        await action.onClick();
        dismiss(item.id);
    };

    return (
        <section
            className={`pointer-events-auto w-full overflow-hidden rounded-xl border border-gray-200 border-l-4 ${presentation.border} bg-white shadow-2xl animate-fade-in`}
            onMouseEnter={pauseTimer}
            onMouseLeave={startTimer}
            onFocusCapture={pauseTimer}
            onBlurCapture={startTimer}
        >
            <div
                className={
                    item.onClick
                        ? 'flex cursor-pointer items-start gap-3 p-4 hover:bg-gray-50'
                        : 'flex items-start gap-3 p-4'
                }
                onClick={item.onClick}
            >
                <div
                    className={`flex h-10 w-10 flex-none items-center justify-center rounded-full ${presentation.badge}`}
                >
                    <Icon name={presentation.icon} />
                </div>
                <div className="min-w-0 flex-1">
                    <div className="flex items-start justify-between gap-3">
                        <h2 className="m-0 text-sm font-bold leading-5 text-gray-900">
                            {item.title}
                        </h2>
                        <button
                            type="button"
                            aria-label={sprintf(
                                /* translators: %s: title of the notification. */
                                __('Dismiss %s', 'iarf-network'),
                                item.title,
                            )}
                            className="-mr-1 -mt-1 inline-flex h-8 w-8 flex-none items-center justify-center rounded-full border-0 bg-transparent p-0 text-gray-500 shadow-none hover:bg-gray-100 hover:text-gray-700"
                            onClick={(event) => {
                                event.stopPropagation();
                                dismiss(item.id);
                            }}
                        >
                            <Icon name="times" className="text-sm" />
                        </button>
                    </div>
                    <p className="m-0 mt-0.5 whitespace-pre-line text-sm leading-5 text-gray-600">
                        {item.message}
                    </p>
                    {(item.action || item.secondaryAction) && (
                        <div className="mt-3 flex flex-wrap items-center gap-3">
                            {item.action && (
                                <button
                                    type="button"
                                    className="rounded-md border-0 bg-primary px-3 py-2 text-xs font-bold text-white shadow-none hover:bg-primary-dark"
                                    onClick={(event) => {
                                        event.stopPropagation();
                                        void runAction(item.action!);
                                    }}
                                >
                                    {item.action.label}
                                </button>
                            )}
                            {item.secondaryAction && (
                                <button
                                    type="button"
                                    className="border-0 bg-transparent p-0 text-xs font-semibold text-gray-600 shadow-none hover:text-gray-900"
                                    onClick={(event) => {
                                        event.stopPropagation();
                                        void runAction(item.secondaryAction!);
                                    }}
                                >
                                    {item.secondaryAction.label}
                                </button>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}

function ToastViewport() {
    const [items, setItems] = useState<ToastRecord[]>([]);
    const [politeNotice, setPoliteNotice] = useState<Announcement | null>(null);
    const [urgentNotice, setUrgentNotice] = useState<Announcement | null>(null);
    const noticeCountRef = useRef(0);
    const announce = useCallback((item: ToastRecord) => {
        noticeCountRef.current += 1;
        const notice = { id: noticeCountRef.current, text: `${item.title}. ${item.message}` };
        if (item.kind === 'error') setUrgentNotice(notice);
        else setPoliteNotice(notice);
    }, []);

    const dismiss = useCallback((id: string) => {
        setItems((current) => {
            const item = current.find((candidate) => candidate.id === id);
            item?.onDismiss?.();
            return current.filter((candidate) => candidate.id !== id);
        });
    }, []);

    useEffect(() => {
        const handleShow = (event: Event) => {
            const item = (event as CustomEvent<ToastRecord>).detail;
            announce(item);
            setItems((current) => {
                const withoutPrevious = current.filter((candidate) => candidate.id !== item.id);
                return [...withoutPrevious, item].slice(-MAX_VISIBLE_TOASTS);
            });
        };
        const handleDismiss = (event: Event) => {
            const id = (event as CustomEvent<string | undefined>).detail;
            if (id) {
                dismiss(id);
            } else {
                setItems((current) => {
                    current.forEach((item) => item.onDismiss?.());
                    return [];
                });
            }
        };
        window.addEventListener(TOAST_SHOW_EVENT, handleShow);
        window.addEventListener(TOAST_DISMISS_EVENT, handleDismiss);
        const bufferedItems = connectToastHost();
        queueMicrotask(() => {
            if (bufferedItems.length > 0) {
                bufferedItems.forEach(announce);
                setItems((current) => [...current, ...bufferedItems].slice(-MAX_VISIBLE_TOASTS));
            }
        });
        return () => {
            disconnectToastHost();
            window.removeEventListener(TOAST_SHOW_EVENT, handleShow);
            window.removeEventListener(TOAST_DISMISS_EVENT, handleDismiss);
        };
    }, [announce, dismiss]);

    const topItems = items.filter((item) => item.placement === 'top');
    const bottomItems = items.filter((item) => item.placement !== 'top');
    const viewportClassName =
        'pointer-events-none fixed inset-x-3 z-[10100] flex flex-col items-end gap-3 sm:left-auto sm:right-4 sm:w-[min(24rem,calc(100vw-2rem))]';

    return (
        <>
            {/* Always present, so that a message added to them is read out. */}
            <div aria-live="polite" className="sr-only">
                {politeNotice && <p key={politeNotice.id}>{politeNotice.text}</p>}
            </div>
            <div aria-live="assertive" className="sr-only">
                {urgentNotice && <p key={urgentNotice.id}>{urgentNotice.text}</p>}
            </div>
            {/* Top placement (the persistent PWA update prompt) sits below the
                site header, so it covers no bottom-row controls or the
                launcher. The offset itself lives in network-shell-chrome.css
                (with a Tailwind fallback here for hosts without that sheet). */}
            {topItems.length > 0 && (
                <div
                    aria-label={__('Notifications', 'iarf-network')}
                    className={`${viewportClassName} iarf-toast-viewport--top top-[calc(env(safe-area-inset-top,0px)_+_72px_+_0.5rem)] sm:top-[calc(env(safe-area-inset-top,0px)_+_92px_+_0.5rem)]`}
                >
                    {topItems.map((item) => (
                        <ToastCard key={item.id} item={item} dismiss={dismiss} />
                    ))}
                </div>
            )}
            {/* Ordinary toasts rise from the bottom corner, just above the
                floating launcher: at the top they covered the site's
                navigation on a laptop and a form's first field on a phone
                (lessons plan 8.1 and 8.4). The gap above the launcher is the
                reserve the launcher publishes on <html> (N-05), so the stack
                follows it when it hides, unmounts or expands. */}
            {bottomItems.length > 0 && (
                <div
                    aria-label={__('Notifications', 'iarf-network')}
                    className={viewportClassName}
                    style={{ bottom: 'calc(var(--iarf-launcher-reserve-block-end, 0px) + 0.5rem)' }}
                >
                    {bottomItems.map((item) => (
                        <ToastCard key={item.id} item={item} dismiss={dismiss} />
                    ))}
                </div>
            )}
        </>
    );
}

function DialogHost() {
    const [queue, setQueue] = useState<DialogRequest[]>([]);
    const [promptDraft, setPromptDraft] = useState<{ requestId: string; value: string } | null>(
        null,
    );
    const request = queue[0] || null;
    const finish = useCallback(
        (result: boolean | string | null) => {
            if (!request) return;
            request.resolve(result);
            setQueue((current) => current.slice(1));
        },
        [request],
    );

    useEffect(() => {
        const handleRequest = (event: Event) => {
            setQueue((current) => [...current, (event as CustomEvent<DialogRequest>).detail]);
        };
        window.addEventListener(DIALOG_REQUEST_EVENT, handleRequest);
        const bufferedRequests = connectDialogHost();
        queueMicrotask(() => {
            if (bufferedRequests.length > 0) {
                setQueue((current) => [...current, ...bufferedRequests]);
            }
        });
        return () => {
            disconnectDialogHost();
            window.removeEventListener(DIALOG_REQUEST_EVENT, handleRequest);
        };
    }, []);

    // Text typed into a prompt is not thrown away by a click beside the window.
    const hasTyped =
        promptDraft !== null &&
        promptDraft.requestId === request?.id &&
        promptDraft.value !== ((request?.options as PromptDialogOptions).initialValue || '');
    const dialog = useModalDialog(() => finish(request?.kind === 'confirm' ? false : null), {
        role: request?.options.tone === 'danger' ? 'alertdialog' : 'dialog',
        closeOnBackdrop: !hasTyped,
    });

    if (!request) return null;

    const isPrompt = request.kind === 'prompt';
    const options = request.options as PromptDialogOptions;
    const initialValue = isPrompt ? options.initialValue || '' : '';
    const value = promptDraft?.requestId === request.id ? promptDraft.value : initialValue;
    const setValue = (nextValue: string) => {
        setPromptDraft({ requestId: request.id, value: nextValue });
    };
    const title =
        options.title ||
        (isPrompt ? __('Enter a value', 'iarf-network') : __('Please confirm', 'iarf-network'));
    const confirmLabel =
        options.confirmLabel ||
        (isPrompt ? __('Save', 'iarf-network') : __('Confirm', 'iarf-network'));
    const isInvalid = isPrompt && options.required && value.trim().length === 0;

    return (
        <div
            {...dialog.backdrop}
            className="fixed inset-0 z-[10200] flex items-center justify-center bg-slate-950/45 p-4"
        >
            <div
                key={request.id}
                {...dialog.frame}
                aria-labelledby={`${request.id}-title`}
                aria-describedby={`${request.id}-description`}
                className="w-full max-w-md overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl"
            >
                <div className="border-b border-gray-100 px-5 py-4">
                    <h2 id={`${request.id}-title`} className="m-0 text-lg font-bold text-gray-900">
                        {title}
                    </h2>
                </div>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!isInvalid) finish(isPrompt ? value.trim() : true);
                    }}
                >
                    <div className="space-y-4 px-5 py-5">
                        <p
                            id={`${request.id}-description`}
                            className="m-0 whitespace-pre-line text-sm leading-6 text-gray-600"
                        >
                            {options.message}
                        </p>
                        {isPrompt && (
                            <label className="block text-sm font-semibold text-gray-800">
                                {options.inputLabel || __('Value', 'iarf-network')}
                                {options.multiline ? (
                                    <textarea
                                        data-autofocus="select"
                                        value={value}
                                        required={options.required}
                                        placeholder={options.placeholder}
                                        onChange={(event) => setValue(event.target.value)}
                                        className="mt-2 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm font-normal text-gray-900 outline-none focus:border-primary focus:ring-2 focus:ring-blue-100 min-h-[160px] resize-y custom-scrollbar"
                                    />
                                ) : (
                                    <input
                                        data-autofocus="select"
                                        value={value}
                                        required={options.required}
                                        placeholder={options.placeholder}
                                        onChange={(event) => setValue(event.target.value)}
                                        className="mt-2 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm font-normal text-gray-900 outline-none focus:border-primary focus:ring-2 focus:ring-blue-100"
                                    />
                                )}
                            </label>
                        )}
                    </div>
                    <div className="flex justify-end gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4">
                        <button
                            data-autofocus={isPrompt ? undefined : ''}
                            type="button"
                            onClick={() => finish(isPrompt ? null : false)}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 shadow-none hover:bg-gray-100"
                        >
                            {options.cancelLabel || __('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="submit"
                            disabled={isInvalid}
                            className={
                                options.tone === 'danger'
                                    ? 'rounded-lg border-0 bg-red-600 px-4 py-2 text-sm font-bold text-white shadow-none hover:bg-red-700 disabled:opacity-50'
                                    : 'rounded-lg border-0 bg-primary px-4 py-2 text-sm font-bold text-white shadow-none hover:bg-primary-dark disabled:opacity-50'
                            }
                        >
                            {confirmLabel}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

export default function FeedbackHost() {
    return (
        <>
            <ToastViewport />
            <DialogHost />
        </>
    );
}
