import { useEffect, useId, useRef, useState } from 'react';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import CoverPositioner, { type CoverPositionerLabels } from '@/shared/media/CoverPositioner';
import { normalizeCoverPosition, type CoverPosition } from '@/shared/media/coverPosition';

export type CoverPositionSurface = 'page' | 'card' | 'session' | 'catalogue';

type Props = {
    imageUrl: string;
    initialPosition?: CoverPosition;
    surface: CoverPositionSurface;
    previewAspectRatio?: number;
    imageFit?: 'cover' | 'contain';
    saveLabel?: string;
    saveDescription: string;
    onSave: (position: CoverPosition) => Promise<void> | void;
    onPublish?: (position: CoverPosition) => Promise<void> | void;
    onClose: () => void;
};

const surfaceCopy = (): Record<
    CoverPositionSurface,
    {
        title: string;
        help: string;
        note: string;
        closeLabel: string;
        preview: string;
        labels: CoverPositionerLabels;
    }
> => ({
    catalogue: {
        title: __('Reposition catalogue cover', 'iarf-network'),
        help: __(
            'Grab and drag the image, or focus the preview and use arrow keys.',
            'iarf-network',
        ),
        note: __(
            'Used for the catalogue header. Individual item covers and thumbnails keep their own images and crops.',
            'iarf-network',
        ),
        closeLabel: __('Close catalogue cover positioning', 'iarf-network'),
        preview: __('Catalogue header preview', 'iarf-network'),
        labels: {
            preview: __('Draggable catalogue cover preview', 'iarf-network'),
            image: __('Catalogue cover crop preview', 'iarf-network'),
            sliders: __('Precise catalogue cover alignment', 'iarf-network'),
        },
    },
    session: {
        title: __('Reposition session cover', 'iarf-network'),
        help: __(
            'Grab and drag the image, or focus the preview and use arrow keys.',
            'iarf-network',
        ),
        note: __(
            'Used for this session and when its image appears in the automatic item cover.',
            'iarf-network',
        ),
        closeLabel: __('Close session cover positioning', 'iarf-network'),
        preview: __('Session cover preview', 'iarf-network'),
        labels: {
            preview: __('Draggable session cover preview', 'iarf-network'),
            image: __('Session cover crop preview', 'iarf-network'),
            sliders: __('Precise session cover alignment', 'iarf-network'),
        },
    },
    page: {
        title: __('Reposition page cover', 'iarf-network'),
        help: __(
            'Grab and drag the image. You can also focus the preview and use arrow keys. Only the course page cover changes.',
            'iarf-network',
        ),
        note: __(
            'Only the course page cover changes. The catalogue card keeps its own crop.',
            'iarf-network',
        ),
        closeLabel: __('Close page cover positioning', 'iarf-network'),
        preview: __('Course page preview', 'iarf-network'),
        labels: {
            preview: __('Draggable page cover preview', 'iarf-network'),
            image: __('Page cover crop preview', 'iarf-network'),
            sliders: __('Precise page cover alignment', 'iarf-network'),
        },
    },
    card: {
        title: __('Reposition catalogue thumbnail', 'iarf-network'),
        help: __(
            'Grab and drag the image. You can also focus the preview and use arrow keys. Only the catalogue card thumbnail changes.',
            'iarf-network',
        ),
        note: __(
            'Only the catalogue card thumbnail changes. The course page cover keeps its own crop.',
            'iarf-network',
        ),
        closeLabel: __('Close catalogue thumbnail positioning', 'iarf-network'),
        preview: __('Catalogue card preview (16:9)', 'iarf-network'),
        labels: {
            preview: __('Draggable catalogue thumbnail preview', 'iarf-network'),
            image: __('Catalogue thumbnail crop preview', 'iarf-network'),
            sliders: __('Precise catalogue thumbnail alignment', 'iarf-network'),
        },
    },
});

export default function CoverPositionDialog({
    imageUrl,
    initialPosition,
    surface,
    previewAspectRatio,
    imageFit = 'cover',
    saveLabel = __('Save Draft', 'iarf-network'),
    saveDescription,
    onSave,
    onPublish,
    onClose,
}: Props) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const savingRef = useRef(false);
    const [position, setPosition] = useState(() => normalizeCoverPosition(initialPosition));
    const [loaded, setLoaded] = useState(false);
    const [imageFailed, setImageFailed] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const titleId = useId();
    const helpId = useId();
    const copy = surfaceCopy()[surface];
    const aspectRatio = previewAspectRatio ?? (surface === 'card' ? 16 / 9 : 3);
    useDocumentScrollLock();

    useEffect(() => {
        const dialog = dialogRef.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);

    const save = async (publish = false) => {
        if (savingRef.current || !loaded || imageFailed) return;
        savingRef.current = true;
        setSaving(true);
        setError('');
        try {
            await (publish && onPublish ? onPublish : onSave)(normalizeCoverPosition(position));
            onClose();
        } catch (failure: unknown) {
            setError(
                getApiErrorMessage(
                    failure,
                    surface === 'card'
                        ? __(
                              'The catalogue thumbnail position could not be saved. Your adjustment is still here; please try again.',
                              'iarf-network',
                          )
                        : __(
                              'The cover position could not be saved. Your adjustment is still here; please try again.',
                              'iarf-network',
                          ),
                ),
            );
        } finally {
            savingRef.current = false;
            setSaving(false);
        }
    };

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                aria-describedby={helpId}
                onCancel={(event) => {
                    event.preventDefault();
                    if (!savingRef.current) onClose();
                }}
                onKeyDown={(event) => {
                    if (event.key !== 'Tab') return;
                    const controls = Array.from(
                        event.currentTarget.querySelectorAll<HTMLElement>(
                            'button:not(:disabled), input:not(:disabled), [tabindex="0"]',
                        ),
                    );
                    const first = controls[0];
                    const last = controls[controls.length - 1];
                    if (event.shiftKey && document.activeElement === first) {
                        event.preventDefault();
                        last?.focus();
                    } else if (!event.shiftKey && document.activeElement === last) {
                        event.preventDefault();
                        first?.focus();
                    }
                }}
                className="fixed inset-0 m-auto max-h-[calc(100dvh-32px)] w-[calc(100vw-24px)] max-w-3xl overflow-y-auto rounded-2xl border border-gray-200 bg-white p-0 text-gray-900 shadow-2xl backdrop:bg-slate-950/60"
            >
                <header className="flex items-start justify-between gap-4 border-b border-gray-100 px-5 py-4 sm:px-6">
                    <div>
                        <h2 id={titleId} className="m-0 text-lg font-bold">
                            {copy.title}
                        </h2>
                        <p id={helpId} className="mb-0 mt-1 text-sm text-gray-600">
                            {copy.help}
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label={copy.closeLabel}
                        disabled={saving}
                        onClick={onClose}
                        className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-50"
                    >
                        <Icon name="times" />
                    </button>
                </header>
                <div className="space-y-4 p-5 sm:p-6">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="m-0 rounded-lg bg-gray-100 px-3 py-2 text-xs font-bold text-gray-600">
                            {copy.preview}
                        </p>
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => setPosition({ x: 50, y: 50 })}
                            className="rounded-lg px-3 py-2 text-xs font-bold text-primary hover:bg-blue-50"
                        >
                            {__('Reset to centre', 'iarf-network')}
                        </button>
                    </div>
                    <CoverPositioner
                        imageUrl={imageUrl}
                        position={position}
                        onChange={setPosition}
                        aspectRatio={aspectRatio}
                        imageFit={imageFit}
                        disabled={saving}
                        describedBy={helpId}
                        labels={copy.labels}
                        onLoad={() => setLoaded(true)}
                        onError={() => {
                            setImageFailed(true);
                            setLoaded(false);
                        }}
                    >
                        <p className="text-xs text-gray-500">{copy.note}</p>
                    </CoverPositioner>
                    {imageFailed && (
                        <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">
                            {__(
                                'The image could not be loaded. Close this editor and select a working image.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {error && (
                        <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">
                            {error}
                        </p>
                    )}
                </div>
                <footer className="flex flex-wrap items-center justify-end gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4 sm:px-6">
                    <p className="m-0 min-w-0 flex-1 basis-full text-xs text-gray-600 sm:basis-48">
                        {saveDescription}
                    </p>
                    <button
                        type="button"
                        disabled={saving}
                        onClick={onClose}
                        className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold disabled:opacity-50"
                    >
                        {__('Cancel', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        disabled={saving || !loaded || imageFailed}
                        onClick={() => void save()}
                        className={
                            onPublish
                                ? 'rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold disabled:opacity-50'
                                : 'rounded-lg bg-primary px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50'
                        }
                    >
                        {saving ? __('Saving…', 'iarf-network') : saveLabel}
                    </button>
                    {onPublish && (
                        <button
                            type="button"
                            disabled={saving || !loaded || imageFailed}
                            onClick={() => void save(true)}
                            className="rounded-lg bg-primary px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                        >
                            {__('Publish', 'iarf-network')}
                        </button>
                    )}
                </footer>
            </dialog>
        </ScopedPortal>
    );
}
