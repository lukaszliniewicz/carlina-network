import { useId, useLayoutEffect, useRef } from 'react';
import ScopedPortal from './ScopedPortal';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { __ } from '@/shared/i18n/wordpress';

/** Keep focus and scrolling inside the editor while its code is loading. */
export default function PendingEditorDialog({
    title,
    onClose,
}: {
    title: string;
    onClose: () => void;
}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    useDocumentScrollLock();
    useLayoutEffect(() => {
        const dialog = dialogRef.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                onCancel={(event) => {
                    event.preventDefault();
                    onClose();
                }}
                className="fixed inset-0 m-auto w-[calc(100vw-24px)] max-w-lg rounded-2xl border border-gray-200 bg-white p-5 text-gray-900 shadow-2xl backdrop:bg-slate-950/60"
            >
                <h2 id={titleId} className="m-0 text-lg font-bold">
                    {title}
                </h2>
                <p role="status" className="text-sm text-gray-600">
                    {__('Loading editor…', 'iarf-network')}
                </p>
                <button
                    type="button"
                    onClick={onClose}
                    className="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-bold"
                >
                    {__('Cancel', 'iarf-network')}
                </button>
            </dialog>
        </ScopedPortal>
    );
}
