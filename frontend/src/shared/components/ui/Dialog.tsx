import { useId, type FormEvent, type ReactNode } from 'react';
import { __ } from '../../i18n/wordpress';
import Icon from '../Icon';
import ScopedPortal from '../ScopedPortal';
import Button from './Button';
import { joinClasses } from './classNames';
import useModalDialog from './useModalDialog';

type DialogProps = {
    title: ReactNode;
    description?: ReactNode;
    onClose: () => void;
    /** With a submit handler the dialog is a form, and Enter in a field submits it. */
    onSubmit?: () => void;
    submitLabel?: string;
    submitDisabled?: boolean;
    size?: 'sm' | 'md' | 'lg' | 'xl';
    /** What the close button is called where "Close" says too little. */
    closeLabel?: string;
    /** Off where a stray click would cost the reader something they typed. */
    closeOnBackdrop?: boolean;
    children: ReactNode;
    /** Replaces the Cancel and submit buttons. A dialog without a submit handler has none of its own. */
    footer?: ReactNode;
    bodyClassName?: string;
};

const WIDTH = { sm: 'sm:max-w-sm', md: 'sm:max-w-lg', lg: 'sm:max-w-3xl', xl: 'sm:max-w-6xl' };

/**
 * The Network's dialog: a title, a body that scrolls and a footer that stays in reach. On a phone it
 * rises from the bottom edge, where the thumb is; from a small tablet up it stands in the middle.
 */
export default function Dialog({
    title,
    description,
    onClose,
    onSubmit,
    submitLabel,
    submitDisabled = false,
    size = 'md',
    closeLabel,
    closeOnBackdrop = !onSubmit,
    children,
    footer,
    bodyClassName = 'px-5 py-5',
}: DialogProps) {
    const titleId = useId();
    const descriptionId = useId();
    const dialog = useModalDialog(onClose, { closeOnBackdrop });
    const Body = onSubmit ? 'form' : 'div';

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="iarf-dialog-backdrop fixed inset-0 z-[10070] flex items-end justify-center bg-slate-950/60 sm:items-center sm:p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    aria-describedby={description ? descriptionId : undefined}
                    className={joinClasses(
                        'flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl border border-slate-200 bg-white shadow-2xl sm:max-h-[calc(100dvh-2rem)] sm:rounded-2xl',
                        WIDTH[size],
                    )}
                >
                    <header className="flex shrink-0 items-start justify-between gap-4 border-b border-slate-200 px-5 py-4">
                        <div className="min-w-0">
                            <h2 id={titleId} className="m-0 text-lg font-semibold text-slate-900">
                                {title}
                            </h2>
                            {description && (
                                <p id={descriptionId} className="mb-0 mt-1 text-sm text-slate-600">
                                    {description}
                                </p>
                            )}
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            aria-label={closeLabel ?? __('Close', 'iarf-network')}
                            className="-mr-2 -mt-1 flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100"
                        >
                            <Icon name="xmark" />
                        </button>
                    </header>
                    <Body
                        className="flex min-h-0 flex-1 flex-col"
                        {...(onSubmit && {
                            onSubmit: (event: FormEvent) => {
                                event.preventDefault();
                                // React passes events on through a portal: without this, a dialog
                                // opened from a post's form would submit the post as well.
                                event.stopPropagation();
                                if (!submitDisabled) onSubmit();
                            },
                        })}
                    >
                        <div
                            className={joinClasses('min-h-0 flex-1 overflow-y-auto', bodyClassName)}
                        >
                            {children}
                        </div>
                        {(footer || (onSubmit && footer !== null)) && (
                            <footer className="flex shrink-0 flex-wrap items-center justify-end gap-3 border-t border-slate-200 bg-slate-50 px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                                {footer ?? (
                                    <>
                                        <Button variant="outline" onClick={onClose}>
                                            {__('Cancel', 'iarf-network')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            variant="primary"
                                            disabled={submitDisabled}
                                        >
                                            {submitLabel ?? __('Save', 'iarf-network')}
                                        </Button>
                                    </>
                                )}
                            </footer>
                        )}
                    </Body>
                </div>
            </div>
        </ScopedPortal>
    );
}
