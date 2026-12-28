import React, { useCallback, useEffect, useRef, useState } from 'react';
import ScopedPortal from './ScopedPortal';
import Icon from './Icon';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { resolveSafeNavigationUrl } from '../navigation/safeNavigation';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { formatPercent } from '@/shared/i18n/locale';

export interface LightboxMedia {
    url: string;
    original_url?: string;
    viewer_url?: string;
    download_url?: string;
    card_url?: string;
    thumbnail?: string | null;
    type?: string;
    media_kind?: 'photo' | 'diagram' | 'file';
    name?: string;
    alt_text?: string;
    caption?: string;
    width?: number;
    height?: number;
    diagramLinks?: Array<{ href: string; label: string }>;
}

interface LightboxProps {
    images: LightboxMedia[];
    initialIndex?: number;
    onClose: () => void;
}

type Point = { x: number; y: number };
type CanvasMode = 'grid' | 'white' | 'dark';

const canvasModeLabels = () => ({
    grid: _x('grid', 'diagram canvas background', 'iarf-network'),
    white: _x('white', 'diagram canvas background', 'iarf-network'),
    dark: _x('dark', 'diagram canvas background', 'iarf-network'),
});

const isDiagramMedia = (image?: LightboxMedia) =>
    Boolean(
        image?.media_kind === 'diagram' ||
        image?.type === 'image/svg+xml' ||
        /\.svg(?:$|[?#])/i.test(image?.viewer_url || image?.original_url || image?.url || ''),
    );

const isVideoMedia = (media?: LightboxMedia) =>
    Boolean(
        media?.type?.startsWith('video/') ||
        /\.(?:webm|mp4|m4v|mov|ogv|ogg)(?:$|[?#])/i.test(
            media?.viewer_url || media?.original_url || media?.url || '',
        ),
    );

export default function Lightbox({ images, initialIndex = 0, onClose }: LightboxProps) {
    const [currentIndex, setCurrentIndex] = useState(initialIndex);
    const [transform, setTransform] = useState<{ scale: number; position: Point }>({
        scale: 1,
        position: { x: 0, y: 0 },
    });
    const { scale, position } = transform;
    const [isDragging, setIsDragging] = useState(false);
    const [isPinching, setIsPinching] = useState(false);
    const [showThumbnails, setShowThumbnails] = useState(true);
    const [canvasMode, setCanvasMode] = useState<CanvasMode>(() =>
        isDiagramMedia(images[initialIndex]) ? 'white' : 'dark',
    );
    const [loadedOriginals, setLoadedOriginals] = useState<Record<number, string>>({});
    const [failedMediaUrl, setFailedMediaUrl] = useState<string | null>(null);

    const containerRef = useRef<HTMLDivElement>(null);
    const dialog = useModalDialog(onClose);
    const imgRef = useRef<HTMLImageElement>(null);
    const loadingOriginalsRef = useRef<Set<number>>(new Set());
    const dragRef = useRef<{ pointerId: number; start: Point; origin: Point } | null>(null);
    const pinchRef = useRef<{
        distance: number;
        scale: number;
        position: Point;
        midpoint: Point;
    } | null>(null);
    const touchPointersRef = useRef(new Map<number, Point>());
    const suppressCanvasClickRef = useRef(false);
    const lastTapRef = useRef(0);
    const swipeRef = useRef<Point | null>(null);

    const currentImage = images?.[currentIndex];
    const isDiagram = isDiagramMedia(currentImage);
    const isVideo = isVideoMedia(currentImage);
    const maxScale = isDiagram ? 16 : 6;
    const currentImageUrl = isDiagram
        ? currentImage?.viewer_url || currentImage?.original_url || currentImage?.url
        : isVideo
          ? currentImage?.viewer_url || currentImage?.original_url || currentImage?.url
          : loadedOriginals[currentIndex] || currentImage?.url;
    const mediaError = Boolean(currentImageUrl && failedMediaUrl === currentImageUrl);

    const clampPosition = useCallback(
        (candidate: Point, targetScale = scale): Point => {
            const container = containerRef.current;
            const image = imgRef.current;
            if (!container || !image || targetScale <= 1) return { x: 0, y: 0 };

            const styles = window.getComputedStyle(container);
            const viewportWidth = Math.max(
                1,
                container.clientWidth -
                    parseFloat(styles.paddingLeft) -
                    parseFloat(styles.paddingRight),
            );
            const viewportHeight = Math.max(
                1,
                container.clientHeight -
                    parseFloat(styles.paddingTop) -
                    parseFloat(styles.paddingBottom),
            );
            const limitX = Math.max(0, (image.offsetWidth * targetScale - viewportWidth) / 2);
            const limitY = Math.max(0, (image.offsetHeight * targetScale - viewportHeight) / 2);

            return {
                x: Math.min(limitX, Math.max(-limitX, candidate.x)),
                y: Math.min(limitY, Math.max(-limitY, candidate.y)),
            };
        },
        [scale],
    );

    const requestOriginal = useCallback(
        (index: number) => {
            const image = images[index];
            const originalUrl = image?.viewer_url || image?.original_url;
            if (
                isDiagramMedia(image) ||
                isVideoMedia(image) ||
                !originalUrl ||
                originalUrl === image.url ||
                loadedOriginals[index] ||
                loadingOriginalsRef.current.has(index)
            )
                return;

            loadingOriginalsRef.current.add(index);
            const original = new Image();
            original.onload = () => {
                loadingOriginalsRef.current.delete(index);
                setLoadedOriginals((current) => ({ ...current, [index]: originalUrl }));
            };
            original.onerror = () => loadingOriginalsRef.current.delete(index);
            original.src = originalUrl;
        },
        [images, loadedOriginals],
    );

    const zoomTo = useCallback(
        (targetScale: number, anchor?: Point) => {
            const nextScale = Math.min(maxScale, Math.max(1, targetScale));
            if (nextScale > 1) requestOriginal(currentIndex);

            setTransform((current) => {
                if (nextScale === 1) {
                    return { scale: 1, position: { x: 0, y: 0 } };
                }

                const container = containerRef.current;
                if (!container || !anchor) {
                    return {
                        scale: nextScale,
                        position: clampPosition(current.position, nextScale),
                    };
                }

                const rect = container.getBoundingClientRect();
                const relativeX = anchor.x - (rect.left + rect.width / 2);
                const relativeY = anchor.y - (rect.top + rect.height / 2);
                return {
                    scale: nextScale,
                    position: clampPosition(
                        {
                            x:
                                relativeX -
                                (relativeX - current.position.x) * (nextScale / current.scale),
                            y:
                                relativeY -
                                (relativeY - current.position.y) * (nextScale / current.scale),
                        },
                        nextScale,
                    ),
                };
            });
        },
        [clampPosition, currentIndex, maxScale, requestOriginal],
    );

    const fitImage = useCallback(() => zoomTo(1), [zoomTo]);

    const showActualPixels = useCallback(() => {
        const image = imgRef.current;
        if (!image?.naturalWidth || !image.offsetWidth) return;
        const intrinsicWidth = currentImage?.width || image.naturalWidth;
        const intrinsicHeight = currentImage?.height || image.naturalHeight;
        const pixelScale = Math.max(
            intrinsicWidth / image.offsetWidth,
            intrinsicHeight / Math.max(1, image.offsetHeight),
        );
        zoomTo(pixelScale);
    }, [currentImage, zoomTo]);

    const selectImage = useCallback(
        (index: number) => {
            setCurrentIndex(index);
            setTransform({ scale: 1, position: { x: 0, y: 0 } });
            setFailedMediaUrl(null);
            setCanvasMode(isDiagramMedia(images[index]) ? 'white' : 'dark');
        },
        [images],
    );

    const handleNext = useCallback(() => {
        if (images.length > 1) selectImage((currentIndex + 1) % images.length);
    }, [currentIndex, images.length, selectImage]);

    const handlePrevious = useCallback(() => {
        if (images.length > 1) {
            selectImage((currentIndex - 1 + images.length) % images.length);
        }
    }, [currentIndex, images.length, selectImage]);

    useEffect(() => {
        if (images.length <= 1) return;
        const nextMedia = images[(currentIndex + 1) % images.length];
        const previousMedia = images[(currentIndex - 1 + images.length) % images.length];
        if (!isVideoMedia(nextMedia)) {
            const next = new Image();
            next.src = nextMedia.card_url || nextMedia.url;
        }
        if (!isVideoMedia(previousMedia)) {
            const previous = new Image();
            previous.src = previousMedia.card_url || previousMedia.url;
        }
    }, [currentIndex, images]);

    useEffect(() => {
        const handleResize = () =>
            setTransform((current) => ({
                ...current,
                position: clampPosition(current.position, current.scale),
            }));
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, [clampPosition]);

    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            if (isVideo && event.target instanceof HTMLVideoElement) return;
            if (!isVideo && (event.key === '+' || event.key === '=')) {
                event.preventDefault();
                zoomTo(scale * 1.25);
            } else if (!isVideo && (event.key === '-' || event.key === '_')) {
                event.preventDefault();
                zoomTo(scale / 1.25);
            } else if (!isVideo && (event.key === '0' || event.key.toLowerCase() === 'f')) {
                event.preventDefault();
                fitImage();
            } else if (!isVideo && event.key === '1') {
                event.preventDefault();
                showActualPixels();
            } else if (
                !isVideo &&
                scale > 1 &&
                ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)
            ) {
                event.preventDefault();
                const step = event.shiftKey ? 160 : 60;
                setTransform((current) => ({
                    ...current,
                    position: clampPosition(
                        {
                            x:
                                current.position.x +
                                (event.key === 'ArrowLeft'
                                    ? step
                                    : event.key === 'ArrowRight'
                                      ? -step
                                      : 0),
                            y:
                                current.position.y +
                                (event.key === 'ArrowUp'
                                    ? step
                                    : event.key === 'ArrowDown'
                                      ? -step
                                      : 0),
                        },
                        current.scale,
                    ),
                }));
            } else if (event.key === 'ArrowRight') handleNext();
            else if (event.key === 'ArrowLeft') handlePrevious();
        };

        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [
        clampPosition,
        fitImage,
        handleNext,
        handlePrevious,
        isVideo,
        onClose,
        scale,
        showActualPixels,
        zoomTo,
    ]);

    useEffect(() => {
        const container = containerRef.current;
        if (!container || isVideo) return;
        const handleWheel = (event: WheelEvent) => {
            event.preventDefault();
            const multiplier = Math.exp(-event.deltaY * 0.0015);
            zoomTo(scale * multiplier, { x: event.clientX, y: event.clientY });
        };
        container.addEventListener('wheel', handleWheel, { passive: false });
        return () => container.removeEventListener('wheel', handleWheel);
    }, [isVideo, scale, zoomTo]);

    const handlePointerDown = (event: React.PointerEvent) => {
        if (isVideo || mediaError || event.button !== 0) return;
        if ((event.target as Element).closest('button, a, video')) return;
        if (event.isPrimary) suppressCanvasClickRef.current = false;
        if (event.pointerType === 'touch') {
            touchPointersRef.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
        }
        if (scale <= 1) return;
        event.preventDefault();
        event.currentTarget.setPointerCapture(event.pointerId);
        dragRef.current = {
            pointerId: event.pointerId,
            start: { x: event.clientX, y: event.clientY },
            origin: position,
        };
        setIsDragging(true);
    };

    const handlePointerMove = (event: React.PointerEvent) => {
        if (touchPointersRef.current.has(event.pointerId)) {
            touchPointersRef.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
        }
        if (pinchRef.current) return;
        const drag = dragRef.current;
        if (!drag || drag.pointerId !== event.pointerId) return;
        if (Math.hypot(event.clientX - drag.start.x, event.clientY - drag.start.y) > 4)
            suppressCanvasClickRef.current = true;
        setTransform((current) => ({
            ...current,
            position: clampPosition(
                {
                    x: drag.origin.x + event.clientX - drag.start.x,
                    y: drag.origin.y + event.clientY - drag.start.y,
                },
                current.scale,
            ),
        }));
    };

    const handlePointerEnd = (event: React.PointerEvent) => {
        touchPointersRef.current.delete(event.pointerId);
        if (dragRef.current?.pointerId !== event.pointerId) return;
        dragRef.current = null;
        setIsDragging(false);
    };

    const handleTouchStart = (event: React.TouchEvent) => {
        if (isVideo) return;
        if (event.touches.length === 2) {
            swipeRef.current = null;
            lastTapRef.current = 0;
            suppressCanvasClickRef.current = true;
            dragRef.current = null;
            setIsDragging(false);
            touchPointersRef.current.forEach((_point, pointerId) =>
                event.currentTarget.setPointerCapture(pointerId),
            );
            const first = event.touches[0];
            const second = event.touches[1];
            pinchRef.current = {
                distance: Math.hypot(
                    first.clientX - second.clientX,
                    first.clientY - second.clientY,
                ),
                scale,
                position,
                midpoint: {
                    x: (first.clientX + second.clientX) / 2,
                    y: (first.clientY + second.clientY) / 2,
                },
            };
            setIsPinching(true);
            return;
        }

        if (event.touches.length === 1) {
            const now = Date.now();
            if (now - lastTapRef.current < 300) {
                event.preventDefault();
                swipeRef.current = null;
                if (scale > 1) {
                    fitImage();
                } else {
                    zoomTo(isDiagram ? 3 : 2.5, {
                        x: event.touches[0].clientX,
                        y: event.touches[0].clientY,
                    });
                }
                lastTapRef.current = 0;
            } else {
                lastTapRef.current = now;
                swipeRef.current = { x: event.touches[0].clientX, y: event.touches[0].clientY };
            }
        }
    };

    const handleTouchMove = (event: React.TouchEvent) => {
        if (isVideo) return;
        const pinch = pinchRef.current;
        if (!pinch || event.touches.length !== 2) return;
        event.preventDefault();

        const first = event.touches[0];
        const second = event.touches[1];
        const distance = Math.hypot(first.clientX - second.clientX, first.clientY - second.clientY);
        const nextScale = Math.min(
            maxScale,
            Math.max(1, (pinch.scale * distance) / Math.max(1, pinch.distance)),
        );
        if (nextScale > 1) requestOriginal(currentIndex);
        const midpoint = {
            x: (first.clientX + second.clientX) / 2,
            y: (first.clientY + second.clientY) / 2,
        };
        const container = containerRef.current;
        if (!container) return;

        const rect = container.getBoundingClientRect();
        const center = { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 };
        const startRelative = { x: pinch.midpoint.x - center.x, y: pinch.midpoint.y - center.y };
        const currentRelative = { x: midpoint.x - center.x, y: midpoint.y - center.y };
        setTransform({
            scale: nextScale,
            position: clampPosition(
                {
                    x:
                        currentRelative.x -
                        (startRelative.x - pinch.position.x) * (nextScale / pinch.scale),
                    y:
                        currentRelative.y -
                        (startRelative.y - pinch.position.y) * (nextScale / pinch.scale),
                },
                nextScale,
            ),
        });
    };

    const handleTouchEnd = (event: React.TouchEvent) => {
        if (isVideo) return;
        const swipeStart = swipeRef.current;
        const touch = event.changedTouches[0];
        if (scale === 1 && swipeStart && touch) {
            const deltaX = touch.clientX - swipeStart.x;
            const deltaY = touch.clientY - swipeStart.y;
            if (Math.abs(deltaX) > 60 && Math.abs(deltaY) < 100) {
                if (deltaX > 0) {
                    handlePrevious();
                } else {
                    handleNext();
                }
            }
        }
        swipeRef.current = null;
        pinchRef.current = null;
        setIsPinching(false);
        // A finger still on the canvas starts a new drag from the current view,
        // rather than using the origin from before the pinch.
        const remaining = touchPointersRef.current.entries().next().value;
        if (event.touches.length === 1 && remaining && scale > 1) {
            dragRef.current = { pointerId: remaining[0], start: remaining[1], origin: position };
            setIsDragging(true);
        }
        setTransform((current) => ({
            ...current,
            position: clampPosition(current.position, current.scale),
        }));
    };

    const cycleCanvas = () => {
        setCanvasMode((current) =>
            current === 'grid' ? 'white' : current === 'white' ? 'dark' : 'grid',
        );
    };

    if (!images?.length || !currentImage) return null;

    const canvasClass =
        canvasMode === 'white'
            ? 'bg-white'
            : canvasMode === 'dark'
              ? 'bg-neutral-950'
              : 'bg-slate-100 bg-[linear-gradient(45deg,#e2e8f0_25%,transparent_25%),linear-gradient(-45deg,#e2e8f0_25%,transparent_25%),linear-gradient(45deg,transparent_75%,#e2e8f0_75%),linear-gradient(-45deg,transparent_75%,#e2e8f0_75%)] bg-[length:28px_28px] bg-[position:0_0,0_14px,14px_-14px,-14px_0]';
    const caption = currentImage.caption || currentImage.name;
    const isGenericCaption =
        !caption ||
        ['image', 'shared image', 'diagram', 'video', 'shared video'].includes(
            caption.toLowerCase().trim(),
        );
    const viewerLabel = isVideo
        ? __('Video player', 'iarf-network')
        : isDiagram
          ? __('Diagram viewer', 'iarf-network')
          : __('Image viewer', 'iarf-network');
    const mediaLabel =
        currentImage.alt_text ||
        currentImage.name ||
        (isVideo
            ? __('Video', 'iarf-network')
            : isDiagram
              ? __('Interactive diagram', 'iarf-network')
              : __('Image', 'iarf-network'));
    const canvasLabel = canvasModeLabels()[canvasMode];

    return (
        <ScopedPortal>
            <div
                {...dialog.frame}
                className="fixed inset-0 z-[100000] flex flex-col bg-neutral-950/95 backdrop-blur-md"
                aria-label={viewerLabel}
            >
                <header className="relative z-50 flex min-h-16 shrink-0 items-center justify-between gap-3 border-b border-white/10 bg-neutral-950/95 px-3 text-white sm:px-5">
                    <div className="min-w-0">
                        <div className="flex items-center gap-2 text-sm font-semibold">
                            {isDiagram && (
                                <span className="rounded-full bg-blue-500/20 px-2 py-0.5 text-[11px] uppercase tracking-wider text-blue-200">
                                    {__('Diagram', 'iarf-network')}
                                </span>
                            )}
                            {isVideo && (
                                <span className="rounded-full bg-violet-500/20 px-2 py-0.5 text-[11px] uppercase tracking-wider text-violet-200">
                                    {__('Video', 'iarf-network')}
                                </span>
                            )}
                            <span>
                                {currentIndex + 1} / {images.length}
                            </span>
                        </div>
                        <div className="mt-0.5 hidden max-w-[30vw] truncate text-xs text-neutral-400 sm:block">
                            {mediaLabel}
                        </div>
                    </div>

                    <div className="flex items-center gap-0.5 sm:gap-1">
                        {!isVideo && (
                            <>
                                <button
                                    type="button"
                                    onClick={() => zoomTo(scale / 1.25)}
                                    disabled={scale <= 1}
                                    className="rounded p-2 hover:bg-white/10 disabled:opacity-30"
                                    title={__('Zoom out (-)', 'iarf-network')}
                                >
                                    <Icon name="magnifying-glass-minus" />
                                </button>
                                <button
                                    type="button"
                                    onClick={fitImage}
                                    className="rounded px-2 py-2 text-xs font-bold hover:bg-white/10"
                                    title={__('Fit to window (0 or F)', 'iarf-network')}
                                >
                                    {__('Fit', 'iarf-network')}
                                </button>
                                <button
                                    type="button"
                                    onClick={showActualPixels}
                                    className="hidden rounded px-2 py-2 text-xs font-bold hover:bg-white/10 sm:block"
                                    title={__('Show at actual pixels (1)', 'iarf-network')}
                                >
                                    1:1
                                </button>
                                <button
                                    type="button"
                                    onClick={() => zoomTo(scale * 1.25)}
                                    disabled={scale >= maxScale}
                                    className="rounded p-2 hover:bg-white/10 disabled:opacity-30"
                                    title={__('Zoom in (+)', 'iarf-network')}
                                >
                                    <Icon name="magnifying-glass-plus" />
                                </button>
                                <span className="hidden w-14 text-center text-xs tabular-nums text-neutral-300 sm:inline">
                                    {formatPercent(scale * 100)}
                                </span>
                            </>
                        )}

                        {isDiagram && (
                            <button
                                type="button"
                                onClick={cycleCanvas}
                                className="rounded p-2 hover:bg-white/10"
                                title={sprintf(
                                    /* translators: %s: the diagram canvas background. */
                                    __('Canvas: %s. Click to change', 'iarf-network'),
                                    canvasLabel,
                                )}
                                aria-label={sprintf(
                                    /* translators: %s: the diagram canvas background. */
                                    __('Change diagram canvas; currently %s', 'iarf-network'),
                                    canvasLabel,
                                )}
                            >
                                <Icon name="circle-half-stroke" />
                            </button>
                        )}
                        {images.length > 1 && (
                            <button
                                type="button"
                                onClick={() => setShowThumbnails((current) => !current)}
                                className={`rounded p-2 hover:bg-white/10 ${showThumbnails ? 'text-blue-300' : ''}`}
                                title={__('Toggle thumbnails', 'iarf-network')}
                            >
                                <Icon name="images" />
                            </button>
                        )}
                        <a
                            href={
                                currentImage.download_url ||
                                currentImage.original_url ||
                                currentImage.url
                            }
                            download
                            target="_blank"
                            rel="noopener noreferrer"
                            className="rounded p-2 !text-white hover:bg-white/10"
                            title={
                                isVideo
                                    ? __('Download video', 'iarf-network')
                                    : isDiagram
                                      ? __('Download SVG', 'iarf-network')
                                      : __('Download image', 'iarf-network')
                            }
                        >
                            <Icon name="download" />
                        </a>
                        <button
                            data-autofocus
                            type="button"
                            onClick={onClose}
                            className="rounded p-2 hover:bg-red-500/20 hover:text-red-300"
                            title={__('Close (Esc)', 'iarf-network')}
                            aria-label={__('Close viewer', 'iarf-network')}
                        >
                            <Icon name="xmark" className="text-xl" />
                        </button>
                    </div>
                </header>
                {isDiagram && Boolean(currentImage.diagramLinks?.length) && (
                    <nav
                        aria-label={__('Diagram links', 'iarf-network')}
                        className="flex max-h-32 shrink-0 flex-wrap gap-2 overflow-y-auto border-b border-white/10 bg-neutral-950 px-4 py-2 text-sm text-white"
                    >
                        <span className="py-1 text-neutral-400">
                            {__('Diagram links:', 'iarf-network')}
                        </span>
                        {Array.from(
                            new Map(
                                currentImage.diagramLinks?.map((link) => [link.href, link]),
                            ).values(),
                        ).map((link) => {
                            const url = resolveSafeNavigationUrl(link.href, window.location.href);
                            return url ? (
                                <a
                                    key={link.href}
                                    href={url.href}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="max-w-full break-words rounded px-2 py-1 text-blue-200 underline hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-300"
                                    aria-label={sprintf(
                                        /* translators: %s: the diagram link label. */
                                        __('%s (opens in a new tab)', 'iarf-network'),
                                        link.label,
                                    )}
                                >
                                    {link.label} ↗
                                </a>
                            ) : null;
                        })}
                    </nav>
                )}

                <div className="relative flex min-h-0 flex-1 overflow-hidden">
                    <div
                        ref={containerRef}
                        className={`relative flex min-w-0 flex-1 items-center justify-center overflow-hidden p-4 sm:p-8 ${canvasClass}`}
                        style={{
                            touchAction: isVideo ? 'auto' : 'none',
                            cursor:
                                !isVideo && scale > 1
                                    ? isDragging
                                        ? 'grabbing'
                                        : 'grab'
                                    : undefined,
                        }}
                        onClick={() => {
                            if (suppressCanvasClickRef.current) {
                                suppressCanvasClickRef.current = false;
                                return;
                            }
                            if (scale === 1) onClose();
                        }}
                        onPointerDown={handlePointerDown}
                        onPointerMove={handlePointerMove}
                        onPointerUp={handlePointerEnd}
                        onPointerCancel={handlePointerEnd}
                        onLostPointerCapture={handlePointerEnd}
                        onTouchStart={handleTouchStart}
                        onTouchMove={handleTouchMove}
                        onTouchEnd={handleTouchEnd}
                        onTouchCancel={handleTouchEnd}
                    >
                        {mediaError ? (
                            <div
                                className="flex max-w-md flex-col items-center gap-3 rounded-2xl border border-white/15 bg-white/5 px-6 py-8 text-center text-white"
                                onClick={(event) => event.stopPropagation()}
                            >
                                <Icon
                                    name="triangle-exclamation"
                                    className="text-2xl text-amber-300"
                                />
                                <div className="font-semibold">
                                    {__('This media could not be loaded.', 'iarf-network')}
                                </div>
                                <div className="text-sm text-neutral-400">
                                    {__(
                                        'The link may have expired. Close and reopen it to refresh access.',
                                        'iarf-network',
                                    )}
                                </div>
                            </div>
                        ) : isVideo ? (
                            <video
                                src={currentImageUrl}
                                controls
                                playsInline
                                preload="metadata"
                                className="max-h-full max-w-full rounded-lg bg-black shadow-2xl"
                                aria-label={mediaLabel}
                                onClick={(event) => event.stopPropagation()}
                                onError={() => setFailedMediaUrl(currentImageUrl || null)}
                            />
                        ) : (
                            <img
                                ref={imgRef}
                                src={currentImageUrl}
                                alt={mediaLabel}
                                draggable={false}
                                className={`max-h-full max-w-full select-none object-contain ${isDiagram ? 'drop-shadow-lg' : 'shadow-2xl'}`}
                                style={{
                                    transform: `translate3d(${position.x}px, ${position.y}px, 0) scale(${scale})`,
                                    transformOrigin: 'center',
                                    transition:
                                        isDragging || isPinching
                                            ? 'none'
                                            : 'transform 160ms ease-out',
                                    cursor:
                                        scale > 1 ? (isDragging ? 'grabbing' : 'grab') : 'zoom-in',
                                }}
                                onLoad={() =>
                                    setTransform((current) => ({
                                        ...current,
                                        position: clampPosition(current.position, current.scale),
                                    }))
                                }
                                onError={() => setFailedMediaUrl(currentImageUrl || null)}
                                onClick={(event) => event.stopPropagation()}
                                onDoubleClick={(event) => {
                                    event.stopPropagation();
                                    if (scale > 1) {
                                        fitImage();
                                    } else {
                                        zoomTo(isDiagram ? 3 : 2.5, {
                                            x: event.clientX,
                                            y: event.clientY,
                                        });
                                    }
                                }}
                            />
                        )}

                        {images.length > 1 && scale === 1 && (
                            <>
                                <button
                                    type="button"
                                    onClick={(event) => {
                                        event.stopPropagation();
                                        handlePrevious();
                                    }}
                                    className="absolute left-3 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full border border-white/15 bg-neutral-950/70 text-white shadow-xl backdrop-blur hover:bg-neutral-800"
                                    aria-label={__('Previous media', 'iarf-network')}
                                >
                                    <Icon name="chevron-left" />
                                </button>
                                <button
                                    type="button"
                                    onClick={(event) => {
                                        event.stopPropagation();
                                        handleNext();
                                    }}
                                    className="absolute right-3 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full border border-white/15 bg-neutral-950/70 text-white shadow-xl backdrop-blur hover:bg-neutral-800"
                                    aria-label={__('Next media', 'iarf-network')}
                                >
                                    <Icon name="chevron-right" />
                                </button>
                            </>
                        )}

                        {isDiagram && scale === 1 && (
                            <div className="pointer-events-none absolute bottom-3 left-1/2 -translate-x-1/2 rounded-full bg-neutral-950/75 px-3 py-1.5 text-xs text-white shadow-lg backdrop-blur">
                                {__(
                                    'Scroll or pinch to zoom · drag to pan · double-click to focus',
                                    'iarf-network',
                                )}
                            </div>
                        )}

                        {!isGenericCaption && (
                            <div className="pointer-events-none absolute inset-x-0 bottom-0 bg-gradient-to-t from-neutral-950/85 to-transparent px-6 pb-5 pt-12 text-center text-sm font-medium text-white">
                                {caption}
                            </div>
                        )}
                    </div>

                    {images.length > 1 && showThumbnails && (
                        <aside
                            className="hidden w-24 shrink-0 flex-col gap-3 overflow-y-auto border-l border-white/10 bg-neutral-950 p-3 sm:flex"
                            aria-label={__('Media thumbnails', 'iarf-network')}
                        >
                            {images.map((image, index) => (
                                <button
                                    type="button"
                                    key={image.viewer_url || image.original_url || image.url}
                                    onClick={() => selectImage(index)}
                                    className={`relative h-16 w-16 shrink-0 overflow-hidden rounded-lg border-2 bg-white ${index === currentIndex ? 'border-blue-400 ring-2 ring-blue-400/30' : 'border-neutral-700 opacity-65 hover:opacity-100'}`}
                                    aria-label={sprintf(
                                        /* translators: %d: the position of the media item. */
                                        __('Open item %d', 'iarf-network'),
                                        index + 1,
                                    )}
                                >
                                    {isVideoMedia(image) ? (
                                        <span className="flex h-full w-full items-center justify-center bg-neutral-900 text-white">
                                            <Icon name="play" />
                                        </span>
                                    ) : (
                                        <img
                                            src={image.thumbnail || image.card_url || image.url}
                                            alt=""
                                            className={`h-full w-full pointer-events-none ${isDiagramMedia(image) ? 'object-contain p-1' : 'object-cover'}`}
                                        />
                                    )}
                                </button>
                            ))}
                        </aside>
                    )}
                </div>
            </div>
        </ScopedPortal>
    );
}
