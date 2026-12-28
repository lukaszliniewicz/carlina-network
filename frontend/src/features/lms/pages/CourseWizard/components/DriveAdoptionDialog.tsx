import React, { useState } from 'react';
import ScopedPortal from '../../../../../shared/components/ScopedPortal';
import Icon from '../../../../../shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { isPlausibleGoogleDriveFileId } from '../driveAdoptionPolicy';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface DriveAdoptionDialogProps {
    targetLabel: string;
    isOpen: boolean;
    isPending: boolean;
    onClose: () => void;
    onSubmit: (gdriveId: string) => void;
}

export default function DriveAdoptionDialog({
    targetLabel,
    isOpen,
    isPending,
    onClose,
    onSubmit,
}: DriveAdoptionDialogProps) {
    const [gdriveId, setGdriveId] = useState('');
    const [acknowledged, setAcknowledged] = useState(false);
    const normalizedId = gdriveId.trim();
    const validId = isPlausibleGoogleDriveFileId(normalizedId);

    const dialog = useModalDialog(
        () => {
            if (!isPending) onClose();
        },
        { closeOnBackdrop: false },
    );

    if (!isOpen) return null;

    const submit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        event.stopPropagation();
        if (!validId || !acknowledged || isPending) return;
        onSubmit(normalizedId);
    };

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10060] flex items-center justify-center bg-black/50 p-4"
            >
                <form
                    {...dialog.frame}
                    onSubmit={submit}
                    className="w-full max-w-lg rounded-xl bg-white p-6 shadow-2xl"
                    aria-labelledby="drive-adoption-title"
                    aria-describedby="drive-adoption-description"
                >
                    <div className="flex items-start justify-between gap-4">
                        <div>
                            <Heading
                                as="h2"
                                size="card"
                                weight="bold"
                                id="drive-adoption-title"
                                className="text-gray-900"
                            >
                                {__('Choose from Google Drive', 'iarf-network')}
                            </Heading>
                            <p
                                id="drive-adoption-description"
                                className="mt-1 text-sm text-gray-600"
                            >
                                {sprintf(
                                    __('Import a Google Drive file into %s.', 'iarf-network'),
                                    targetLabel,
                                )}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={isPending}
                            className="rounded p-1 text-gray-500 hover:bg-gray-100 hover:text-gray-700 disabled:cursor-not-allowed disabled:opacity-50"
                            aria-label={__('Close Google Drive chooser', 'iarf-network')}
                        >
                            <Icon name="times" />
                        </button>
                    </div>

                    <label
                        className="mt-5 block text-sm font-bold text-gray-700"
                        htmlFor="drive-adoption-file-id"
                    >
                        {__('Google Drive file ID', 'iarf-network')}
                    </label>
                    <input
                        data-autofocus
                        id="drive-adoption-file-id"
                        value={gdriveId}
                        onChange={(event) => setGdriveId(event.target.value)}
                        maxLength={255}
                        autoComplete="off"
                        spellCheck={false}
                        placeholder={__('Paste the opaque file ID', 'iarf-network')}
                        className="mt-1 w-full rounded-lg border border-gray-300 p-3 font-mono text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                        aria-invalid={Boolean(normalizedId) && !validId}
                        disabled={isPending}
                    />
                    {Boolean(normalizedId) && !validId && (
                        <p className="mt-1 text-xs text-red-600">
                            {__('Enter a valid opaque Google Drive file ID.', 'iarf-network')}
                        </p>
                    )}

                    <label className="mt-5 flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
                        <input
                            type="checkbox"
                            checked={acknowledged}
                            onChange={(event) => setAcknowledged(event.target.checked)}
                            disabled={isPending}
                            className="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary focus:ring-primary"
                        />
                        <span>
                            {__(
                                'I understand that this imports the file into Library course storage and transfers ownership to its canonical record. The original provider object may be retired only after safe canonical processing.',
                                'iarf-network',
                            )}
                        </span>
                    </label>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={isPending}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="submit"
                            disabled={!validId || !acknowledged || isPending}
                            className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {isPending && <Icon name="spinner" className="animate-spin" />}
                            {isPending
                                ? __('Importing…', 'iarf-network')
                                : __('Import file', 'iarf-network')}
                        </button>
                    </div>
                </form>
            </div>
        </ScopedPortal>
    );
}
