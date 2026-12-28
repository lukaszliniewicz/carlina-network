import { lazy, Suspense, useEffect, useMemo, useState } from 'react';
import type { Area } from 'react-easy-crop';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import HeaderDialog from './HeaderDialog';

const Cropper = lazy(() => loadChunkWithRecovery(() => import('react-easy-crop')));

/** Three times the largest size it is shown at, and always well under the upload limit. */
const LARGEST_SIDE = 600;

async function cropPhoto(url: string, area: Area): Promise<File> {
    const image = new Image();
    image.src = url;
    await image.decode();
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = Math.min(LARGEST_SIDE, area.width);
    canvas
        .getContext('2d')
        ?.drawImage(
            image,
            area.x,
            area.y,
            area.width,
            area.height,
            0,
            0,
            canvas.width,
            canvas.height,
        );
    const blob = await new Promise<Blob | null>((resolve) =>
        canvas.toBlob(resolve, 'image/jpeg', 0.92),
    );
    if (!blob) throw new Error(__('Failed to prepare selected image.', 'iarf-network'));
    return new File([blob], 'avatar.jpg', { type: 'image/jpeg' });
}

interface Props {
    photo: File;
    saving: boolean;
    /** A failed upload, said inside the cropper. */
    error?: string | null;
    onSave: (crop: () => Promise<File>) => void;
    onClose: () => void;
}

export default function PhotoCropper({ photo, saving, error, onSave, onClose }: Props) {
    const url = useMemo(() => URL.createObjectURL(photo), [photo]);
    useEffect(() => () => URL.revokeObjectURL(url), [url]);
    const [crop, setCrop] = useState({ x: 0, y: 0 });
    const [zoom, setZoom] = useState(1);
    const [area, setArea] = useState<Area | null>(null);
    return (
        <HeaderDialog
            title={__('Crop Profile Picture', 'iarf-network')}
            closeLabel={__('Close photo cropper', 'iarf-network')}
            onClose={onClose}
            error={error}
            actions={
                <>
                    <Button label={__('Cancel', 'iarf-network')} onClick={onClose} />
                    <Button
                        variant="primary"
                        label={
                            saving
                                ? __('Saving...', 'iarf-network')
                                : __('Save Photo', 'iarf-network')
                        }
                        disabled={saving || !area}
                        onClick={() => area && onSave(() => cropPhoto(url, area))}
                    />
                </>
            }
        >
            <div className="photo-cropper">
                <Suspense
                    fallback={<p role="status">{__('Loading photo cropper…', 'iarf-network')}</p>}
                >
                    <Cropper
                        image={url}
                        crop={crop}
                        zoom={zoom}
                        aspect={1}
                        cropShape="round"
                        showGrid={false}
                        onCropChange={setCrop}
                        onCropComplete={(_, pixels) => setArea(pixels)}
                        onZoomChange={setZoom}
                    />
                </Suspense>
            </div>
            <label className="photo-zoom">
                {__('Zoom', 'iarf-network')}
                <input
                    type="range"
                    value={zoom}
                    min={1}
                    max={3}
                    step={0.1}
                    onChange={(event) => setZoom(Number(event.target.value))}
                />
            </label>
        </HeaderDialog>
    );
}
