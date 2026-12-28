import { useCallback, useId, useRef } from 'react';
import type { ComponentProps } from 'react';
import Icon from '@/shared/components/Icon';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { confirmDialog } from '@/shared/feedback';
import { Heading } from '@/shared/components/ui';
import MediaTrackMatrix from './MediaTrackMatrix';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { __ } from '@/shared/i18n/wordpress';

type Props = ComponentProps<typeof MediaTrackMatrix> & {
    targetName: string;
    onClose: () => void;
};

/** The matrix and its upload UI are loaded only when this dialog is requested. */
export default function TranslationMediaManager({ targetName, onClose, ...matrixProps }: Props) {
    const titleId = useId();
    const busyRef = useRef(false);
    const { onBusyChange } = matrixProps;
    const reportBusy = useCallback(
        (busy: boolean) => {
            busyRef.current = busy;
            onBusyChange?.(busy);
        },
        [onBusyChange],
    );
    // Closing while media is still being sent asks first; "Leave anyway" cancels the send.
    const requestClose = useCallback(() => {
        if (!busyRef.current) {
            onClose();
            return;
        }
        void confirmDialog({
            title: __('Leave while the media is being saved?', 'iarf-network'),
            message: __(
                'The file or change is still being sent. Leaving now may stop it.',
                'iarf-network',
            ),
            confirmLabel: __('Leave anyway', 'iarf-network'),
            cancelLabel: __('Stay here', 'iarf-network'),
            tone: 'danger',
        }).then((leave) => {
            if (leave) onClose();
        });
    }, [onClose]);
    const dialog = useModalDialog(requestClose, { closeOnBackdrop: false });

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10080] flex items-center justify-center bg-slate-950/55 p-3 backdrop-blur-sm"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
                >
                    <div className="flex items-start gap-3 border-b border-gray-200 bg-gradient-to-r from-blue-50 via-white to-white p-5">
                        <span className="flex h-10 w-10 flex-none items-center justify-center rounded-xl bg-primary text-white">
                            <Icon name="film" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <Heading
                                as="h2"
                                size="section"
                                weight="bold"
                                id={titleId}
                                className="truncate text-lg text-gray-950"
                            >
                                {matrixProps.canManageMedia
                                    ? __('Media & translated materials', 'iarf-network')
                                    : __('Source subtitle revision', 'iarf-network')}
                            </Heading>
                            <p className="mt-0.5 truncate text-sm text-gray-600">
                                {matrixProps.entityTitle} · {targetName}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={requestClose}
                            className="rounded-lg p-2 text-gray-500 hover:bg-white hover:text-gray-700"
                            aria-label={__('Close media manager', 'iarf-network')}
                        >
                            <Icon name="xmark" />
                        </button>
                    </div>
                    <div className="min-h-0 flex-1 overflow-y-auto bg-slate-50 p-5">
                        <div className="mx-auto max-w-3xl">
                            <div className="mb-4 rounded-xl border border-blue-100 bg-blue-50 p-3 text-xs leading-5 text-blue-950">
                                <strong>
                                    {__('One timeline, every caption.', 'iarf-network')}
                                </strong>{' '}
                                {__(
                                    'When you publish the course revision, ready subtitles are synchronized to managed YouTube recordings with the same timing. A dubbed recut creates a separate timeline and needs its own subtitles.',
                                    'iarf-network',
                                )}
                            </div>
                            <MediaTrackMatrix {...matrixProps} onBusyChange={reportBusy} />
                        </div>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}
