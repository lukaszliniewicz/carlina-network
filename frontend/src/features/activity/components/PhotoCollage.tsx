import type { MouseEvent } from 'react';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { ActivityAttachment } from '@/types';

interface PhotoCollageProps {
    images: ActivityAttachment[];
    onOpenLightbox: (index: number) => void;
}

const cellClass =
    'relative block w-full p-0 border-none group cursor-pointer overflow-hidden bg-gray-200 focus-visible:outline-3 focus-visible:-outline-offset-3 focus-visible:outline-primary';

const openLabel = (index: number, count: number) =>
    count === 1
        ? __('Open the photo', 'iarf-network')
        : sprintf(
              /* translators: 1: the position of a photo in the post, 2: the number of photos in the post. */
              __('Open photo %1$d of %2$d', 'iarf-network'),
              index + 1,
              count,
          );

export default function PhotoCollage({ images, onOpenLightbox }: PhotoCollageProps) {
    if (!images || images.length === 0) return null;

    const count = images.length;
    const open = (event: MouseEvent, index: number) => {
        event.stopPropagation();
        onOpenLightbox(index);
    };
    const remaining = count > 4 ? count - 4 : 0; // Calculation for 2x2 grid approach
    const getGridUrl = (img: ActivityAttachment): string =>
        img.card_url || img.thumbnail || img.url;
    const getSingleUrl = (img: ActivityAttachment): string =>
        img.url || img.card_url || img.thumbnail || '';

    // Helper: The "Cell" wrapper.
    // It is RELATIVE so the inner image can be ABSOLUTE.
    // It has NO padding and NO rounding (rounding is handled by the parent).
    const renderImage = (img: ActivityAttachment, index: number, extraClasses = '') => (
        <button
            type="button"
            key={img.id || img.attachment_id || img.viewer_url || img.original_url || img.url}
            aria-label={openLabel(index, count)}
            className={`${cellClass} h-full ${extraClasses}`}
            onClick={(event) => open(event, index)}
        >
            <img
                src={getGridUrl(img)}
                alt={img.name || ''}
                // CRITICAL: absolute inset-0 w-full h-full object-cover
                // This forces the image to ignore its aspect ratio and fill the square perfectly.
                className="absolute inset-0 w-full h-full object-cover transition-transform duration-500 group-hover:scale-110"
                loading="lazy"
            />

            {/* Hover Caption */}
            {img.name && img.name !== 'Image' && (
                <span className="block absolute bottom-0 left-0 right-0 p-2 bg-gradient-to-t from-black/70 to-transparent opacity-0 group-hover:opacity-100 transition-opacity z-10">
                    <span className="block text-white text-xs text-start truncate font-medium">
                        {img.name}
                    </span>
                </span>
            )}

            {/* Click overlay feedback */}
            <span className="absolute inset-0 bg-black/0 group-hover:bg-black/10 transition-colors pointer-events-none" />
        </button>
    );

    const renderMoreOverlay = (num: number) => (
        <span className="absolute inset-0 z-20 bg-black/60 flex items-center justify-center backdrop-blur-[2px] pointer-events-none">
            <span className="text-white text-3xl font-bold tracking-tighter">+{num}</span>
        </span>
    );

    // --- CONTAINER STYLES ---
    // The rounded-xl and overflow-hidden go HERE, not on the images.
    const containerClass =
        'w-full overflow-hidden rounded-xl border border-gray-100 mt-2 select-none';

    // 1 Image (Full Width)
    if (count === 1) {
        return (
            <div className={containerClass}>
                <button
                    type="button"
                    aria-label={openLabel(0, count)}
                    className={`${cellClass} max-h-[500px]`}
                    onClick={(event) => open(event, 0)}
                >
                    <img
                        loading="lazy"
                        decoding="async"
                        src={getSingleUrl(images[0])}
                        alt={images[0].name || ''}
                        className="block w-full h-auto max-h-[600px] object-cover"
                    />
                </button>
            </div>
        );
    }

    // 2 Images (Split Vertical)
    if (count === 2) {
        return (
            <div className={`${containerClass} grid grid-cols-2 gap-0.5 h-[300px]`}>
                {renderImage(images[0], 0)}
                {renderImage(images[1], 1)}
            </div>
        );
    }

    // 3 Images (1 Big Left, 2 Small Right)
    if (count === 3) {
        return (
            <div className={`${containerClass} grid grid-cols-2 gap-0.5 h-[360px]`}>
                {/* Left col spans full height */}
                <div className="h-full">{renderImage(images[0], 0)}</div>
                {/* Right col is flex col */}
                <div className="flex flex-col gap-0.5 h-full">
                    <div className="flex-1 relative">{renderImage(images[1], 1)}</div>
                    <div className="flex-1 relative">{renderImage(images[2], 2)}</div>
                </div>
            </div>
        );
    }

    // 4 Images (2x2 Grid)
    if (count === 4) {
        return (
            <div className={`${containerClass} grid grid-cols-2 grid-rows-2 gap-0.5 h-[380px]`}>
                {images.map((img, i) => renderImage(img, i))}
            </div>
        );
    }

    // 5+ Images (2x2 Grid with +X overlay on the last one)
    // This is often cleaner than the 2-top-3-bottom layout for mobile/feed consistency
    return (
        <div className={`${containerClass} grid grid-cols-2 grid-rows-2 gap-0.5 h-[380px]`}>
            {renderImage(images[0], 0)}
            {renderImage(images[1], 1)}
            {renderImage(images[2], 2)}

            {/* The 4th slot holds the 4th image AND the overlay */}
            <button
                type="button"
                aria-label={openLabel(3, count)}
                className={`${cellClass} h-full`}
                onClick={(event) => open(event, 3)}
            >
                <img
                    loading="lazy"
                    decoding="async"
                    src={getGridUrl(images[3])}
                    alt=""
                    className="absolute inset-0 w-full h-full object-cover"
                />
                {renderMoreOverlay(remaining + 1)}
                {/* Note: If we have 5 images total. We show 1,2,3. The 4th block is the "+2" (img 4 & 5) */}
            </button>
        </div>
    );
}
