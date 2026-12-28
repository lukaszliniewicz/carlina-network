import { useRef, useState, type KeyboardEvent, type PointerEvent, type ReactNode } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import { coverObjectPosition, normalizeCoverPosition, type CoverPosition } from './coverPosition';
import './coverPositioner.css';

export interface CoverPositionerLabels {
    preview: string;
    image: string;
    sliders: string;
}

interface Props {
    imageUrl: string;
    position: CoverPosition;
    onChange: (position: CoverPosition) => void;
    aspectRatio: number;
    imageFit?: 'cover' | 'contain';
    disabled?: boolean;
    describedBy?: string;
    labels: CoverPositionerLabels;
    onLoad: (image: HTMLImageElement) => void;
    onError: () => void;
    /** Shown between the picture and the sliders. */
    children?: ReactNode;
}

/** A picture in the frame it will be shown in, to be moved by dragging, arrow keys or sliders. */
export default function CoverPositioner({
    imageUrl,
    position,
    onChange,
    aspectRatio,
    imageFit = 'cover',
    disabled = false,
    describedBy,
    labels,
    onLoad,
    onError,
    children,
}: Props) {
    const imageRef = useRef<HTMLImageElement>(null);
    const dragRef = useRef<{
        pointerId: number;
        clientX: number;
        clientY: number;
        position: CoverPosition;
        overflowX: number;
        overflowY: number;
    } | null>(null);
    const [dragging, setDragging] = useState(false);
    const [imageAspectRatio, setImageAspectRatio] = useState<number | null>(null);
    const ready = !disabled && imageAspectRatio !== null;
    const spare = (imageAspectRatio ?? aspectRatio) - aspectRatio;
    const movable = {
        x: imageFit === 'contain' ? spare < -0.001 : spare > 0.001,
        y: imageFit === 'contain' ? spare > 0.001 : spare < -0.001,
    };

    const startDrag = (event: PointerEvent<HTMLDivElement>) => {
        const image = imageRef.current;
        if (!ready || !image || event.button !== 0 || !event.isPrimary) return;
        const bounds = event.currentTarget.getBoundingClientRect();
        const scale = (imageFit === 'contain' ? Math.min : Math.max)(
            bounds.width / image.naturalWidth,
            bounds.height / image.naturalHeight,
        );
        dragRef.current = {
            pointerId: event.pointerId,
            clientX: event.clientX,
            clientY: event.clientY,
            position,
            overflowX: image.naturalWidth * scale - bounds.width,
            overflowY: image.naturalHeight * scale - bounds.height,
        };
        event.currentTarget.setPointerCapture(event.pointerId);
        event.currentTarget.focus();
        setDragging(true);
        event.preventDefault();
    };

    const moveDrag = (event: PointerEvent<HTMLDivElement>) => {
        const drag = dragRef.current;
        if (!drag || drag.pointerId !== event.pointerId) return;
        const moved = (start: number, distance: number, overflow: number) =>
            Math.abs(overflow) > 0.5 ? start - (distance * 100) / overflow : start;
        onChange(
            normalizeCoverPosition({
                x: moved(drag.position.x, event.clientX - drag.clientX, drag.overflowX),
                y: moved(drag.position.y, event.clientY - drag.clientY, drag.overflowY),
            }),
        );
    };

    const endDrag = (event: PointerEvent<HTMLDivElement>) => {
        if (dragRef.current?.pointerId !== event.pointerId) return;
        if (event.type === 'pointercancel') onChange(dragRef.current.position);
        dragRef.current = null;
        setDragging(false);
        if (event.currentTarget.hasPointerCapture(event.pointerId))
            event.currentTarget.releasePointerCapture(event.pointerId);
    };

    const moveByKey = (event: KeyboardEvent<HTMLDivElement>) => {
        const direction = {
            ArrowLeft: { x: 1, y: 0 },
            ArrowRight: { x: -1, y: 0 },
            ArrowUp: { x: 0, y: 1 },
            ArrowDown: { x: 0, y: -1 },
        }[event.key];
        if (!ready || !direction) return;
        event.preventDefault();
        const step = (event.shiftKey ? 10 : 2) * (imageFit === 'contain' ? -1 : 1);
        onChange(
            normalizeCoverPosition({
                x: position.x + (movable.x ? direction.x * step : 0),
                y: position.y + (movable.y ? direction.y * step : 0),
            }),
        );
    };

    return (
        <>
            <div
                role="group"
                aria-label={labels.preview}
                aria-describedby={describedBy}
                aria-disabled={!ready}
                tabIndex={0}
                className={`relative w-full touch-none select-none overflow-hidden rounded-xl bg-gray-100 outline-none ring-primary focus-visible:ring-2 focus-visible:ring-offset-2 ${dragging ? 'cursor-grabbing' : 'cursor-grab'}`}
                style={{ aspectRatio }}
                onPointerDown={startDrag}
                onPointerMove={moveDrag}
                onPointerUp={endDrag}
                onPointerCancel={endDrag}
                onLostPointerCapture={() => {
                    dragRef.current = null;
                    setDragging(false);
                }}
                onKeyDown={moveByKey}
            >
                <img
                    ref={imageRef}
                    src={imageUrl}
                    alt={labels.image}
                    draggable={false}
                    onLoad={(event) => {
                        const image = event.currentTarget;
                        setImageAspectRatio(image.naturalWidth / image.naturalHeight);
                        onLoad(image);
                    }}
                    onError={onError}
                    className="pointer-events-none absolute inset-0 h-full w-full object-cover"
                    style={{ objectPosition: coverObjectPosition(position), objectFit: imageFit }}
                />
                {dragging && (
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-0 grid grid-cols-3 grid-rows-3"
                    >
                        {Array.from({ length: 9 }, (_, index) => (
                            <span key={index} className="border border-white/40" />
                        ))}
                    </div>
                )}
            </div>
            {children}
            <fieldset disabled={!ready} className="grid min-w-0 gap-4 border-0 p-0 sm:grid-cols-2">
                <legend className="sr-only">{labels.sliders}</legend>
                {(['x', 'y'] as const).map((axis) => {
                    const name =
                        axis === 'x'
                            ? __('Horizontal position', 'iarf-network')
                            : __('Vertical position', 'iarf-network');
                    return (
                        <label key={axis} className="block text-sm font-semibold text-gray-700">
                            <span className="flex justify-between gap-3">
                                <span>{name}</span>
                                <span className="font-normal tabular-nums text-gray-500">
                                    {movable[axis]
                                        ? `${Math.round(position[axis])}%`
                                        : __('Fits preview', 'iarf-network')}
                                </span>
                            </span>
                            <input
                                type="range"
                                aria-label={name}
                                disabled={!movable[axis]}
                                min="0"
                                max="100"
                                step="1"
                                value={position[axis]}
                                onChange={(event) =>
                                    onChange({ ...position, [axis]: Number(event.target.value) })
                                }
                                className="iarf-cover-position-slider mt-1"
                            />
                        </label>
                    );
                })}
            </fieldset>
        </>
    );
}
