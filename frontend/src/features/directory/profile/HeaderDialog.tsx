import { useEffect, useId, useRef, type ReactNode } from 'react';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { Heading, IconButton } from '@/shared/components/ui';
import './headerDialog.css';

interface Props {
    title: string;
    closeLabel: string;
    onClose: () => void;
    children: ReactNode;
    actions: ReactNode;
    /** A failure of what the window does, said inside it: the window covers the messages of the page. */
    error?: string | null;
}

/** The window in which a member changes the photo or the cover above their name. */
export default function HeaderDialog({
    title,
    closeLabel,
    onClose,
    children,
    actions,
    error,
}: Props) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    useEffect(() => {
        const dialog = dialogRef.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);
    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                className="header-dialog iarf-modal-scope"
                aria-labelledby={titleId}
                onCancel={(event) => {
                    event.preventDefault();
                    onClose();
                }}
            >
                <header>
                    <Heading as="h2" size="subsection" id={titleId}>
                        {title}
                    </Heading>
                    <IconButton
                        icon="times"
                        variant="ghost"
                        aria-label={closeLabel}
                        onClick={onClose}
                    />
                </header>
                {children}
                {error && <p role="alert">{error}</p>}
                <footer>{actions}</footer>
            </dialog>
        </ScopedPortal>
    );
}
