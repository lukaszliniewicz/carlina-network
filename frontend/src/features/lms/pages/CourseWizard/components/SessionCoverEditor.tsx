import { useId, useState } from 'react';
import type { MediaLibraryItem } from '@/api';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import CoverPositionDialog from '../../../components/CoverPositionDialog';
import { coverObjectPosition, normalizeCoverPosition } from '@/shared/media/coverPosition';
import type { CourseSessionFormValue } from '../courseWizardTypes';
import { __ } from '@/shared/i18n/wordpress';

type CoverValue = Pick<
    CourseSessionFormValue,
    'image_attachment_id' | 'image_url' | 'image_position' | 'image_fit' | 'header_layout'
>;

export default function SessionCoverEditor({
    value,
    onChange,
    imageFit = 'cover',
    headerLayout = 'immersive',
    previewAspectRatio = 3,
}: {
    value: CoverValue;
    onChange: (cover: Required<CoverValue>) => void;
    imageFit?: 'cover' | 'contain';
    headerLayout?: 'immersive' | 'split';
    previewAspectRatio?: number;
}) {
    const [picking, setPicking] = useState(false);
    const [positioning, setPositioning] = useState(false);
    const fitId = useId();
    const layoutId = useId();
    // The session's own layout, else the course's (868).
    const layout = value.header_layout || headerLayout;
    const effectiveFit = layout === 'split' ? value.image_fit || imageFit : 'cover';
    const change = (changes: Partial<CoverValue>) =>
        onChange({
            image_attachment_id: Number(value.image_attachment_id || 0),
            image_url: value.image_url || '',
            image_position: normalizeCoverPosition(value.image_position),
            image_fit: value.image_fit ?? null,
            header_layout: value.header_layout ?? null,
            ...changes,
        });
    const select = (image: MediaLibraryItem) => {
        const id = Number(image.id || 0);
        const url = image.selectedUrl || image.source_url || image.url || image.thumbnail_url || '';
        if (id < 1 || !url) {
            toast.error(
                __('Choose an image from the media library, or upload one here.', 'iarf-network'),
            );
            return;
        }
        change({ image_attachment_id: id, image_url: url, image_position: { x: 50, y: 50 } });
        setPicking(false);
    };
    return (
        <section className="course-session-cover-editor rounded-xl border border-gray-200 bg-white p-4">
            <h4 className="font-heading text-sm font-bold">
                {__('Session cover', 'iarf-network')}{' '}
                <span className="font-normal text-gray-500">
                    {__('· optional', 'iarf-network')}
                </span>
            </h4>
            <p className="mt-1 mb-3 text-xs text-gray-500">
                {__(
                    'Used in the page header when this session is open, with the same image, fit and position for every time. Without an item cover, the current or next session also supplies the About page and default catalogue image.',
                    'iarf-network',
                )}
            </p>
            <div className="flex flex-wrap items-center gap-3">
                {value.image_url && (
                    <img
                        src={value.image_url}
                        alt={__('Selected session cover', 'iarf-network')}
                        className="h-20 w-32 rounded-lg"
                        style={{
                            objectPosition: coverObjectPosition(value.image_position),
                            objectFit: effectiveFit,
                        }}
                    />
                )}
                <button
                    type="button"
                    className="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold text-primary"
                    onClick={() => setPicking(true)}
                >
                    <Icon name="image" />{' '}
                    {value.image_url
                        ? __('Change image', 'iarf-network')
                        : __('Add image', 'iarf-network')}
                </button>
                {value.image_url && (
                    <>
                        <button
                            type="button"
                            className="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold text-primary"
                            onClick={() => setPositioning(true)}
                        >
                            {__('Reposition', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            className="rounded-lg px-3 py-2 text-xs text-gray-500"
                            onClick={() =>
                                change({
                                    image_attachment_id: 0,
                                    image_url: '',
                                    image_position: { x: 50, y: 50 },
                                })
                            }
                        >
                            {__('Remove image', 'iarf-network')}
                        </button>
                    </>
                )}
            </div>
            <label htmlFor={layoutId} className="mt-3 block text-xs font-bold">
                {__('Header style', 'iarf-network')}
                <select
                    id={layoutId}
                    value={value.header_layout || 'default'}
                    onChange={(event) =>
                        change({
                            header_layout:
                                event.target.value === 'default'
                                    ? null
                                    : (event.target.value as 'immersive' | 'split'),
                        })
                    }
                    className="mt-1 block w-full rounded-lg border border-gray-300 p-2 font-normal"
                >
                    <option value="default">
                        {headerLayout === 'split'
                            ? __('Course default (split)', 'iarf-network')
                            : __('Course default (immersive)', 'iarf-network')}
                    </option>
                    <option value="immersive">{__('Immersive', 'iarf-network')}</option>
                    <option value="split">{__('Split', 'iarf-network')}</option>
                </select>
            </label>
            <p className="mt-2 mb-0 text-xs text-gray-500">
                {__(
                    'For artwork that needs room, such as a speaker’s poster. Every time follows the session.',
                    'iarf-network',
                )}
            </p>
            <label htmlFor={fitId} className="mt-3 block text-xs font-bold">
                {__('Session image fit', 'iarf-network')}
                <select
                    id={fitId}
                    value={value.image_fit || 'default'}
                    onChange={(event) =>
                        change({
                            image_fit:
                                event.target.value === 'default'
                                    ? null
                                    : (event.target.value as 'contain' | 'cover'),
                        })
                    }
                    className="mt-1 block w-full rounded-lg border border-gray-300 p-2 font-normal"
                >
                    <option value="default">{__('Use item default', 'iarf-network')}</option>
                    <option value="contain">{__('Fit whole image', 'iarf-network')}</option>
                    <option value="cover">{__('Fill area (crop)', 'iarf-network')}</option>
                </select>
            </label>
            <p className="mt-2 mb-0 text-xs text-gray-500">
                {__(
                    'Applies to split headers. Immersive headers and small thumbnails always fill their area.',
                    'iarf-network',
                )}
            </p>
            {picking && (
                <MediaLibraryModal
                    mediaType="image"
                    returnObject
                    title={__('Choose session cover', 'iarf-network')}
                    selectLabel={__('Use selected image', 'iarf-network')}
                    onSelect={select}
                    onClose={() => setPicking(false)}
                />
            )}
            {positioning && value.image_url && (
                <CoverPositionDialog
                    surface="session"
                    imageUrl={value.image_url}
                    initialPosition={normalizeCoverPosition(value.image_position)}
                    previewAspectRatio={previewAspectRatio}
                    imageFit={effectiveFit}
                    saveLabel={__('Use this position', 'iarf-network')}
                    saveDescription={__(
                        'Saved with the syllabus draft and shared by every time.',
                        'iarf-network',
                    )}
                    onSave={(position) =>
                        change({
                            image_position: position,
                        })
                    }
                    onClose={() => setPositioning(false)}
                />
            )}
        </section>
    );
}
