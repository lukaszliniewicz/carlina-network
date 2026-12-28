import { useEffect, useMemo, useRef, useState } from 'react';
import SafeHtml from '../components/SafeHtml';
import { fitMermaidSvgToContent } from './renderMermaid';
import { __ } from '@/shared/i18n/wordpress';
import { formatPercent } from '@/shared/i18n/locale';

const fit = { scale: 1, x: 0, y: 0 };

export default function MermaidPreview({ svg }: { svg: string }) {
    const [view, setView] = useState(fit);
    const viewportRef = useRef<HTMLDivElement>(null);
    const contentRef = useRef<HTMLElement>(null);
    const image = useMemo(
        () => (
            <SafeHtml as="div" ref={contentRef} className="h-full w-full" html={svg} policy="svg" />
        ),
        [svg],
    );
    const dragRef = useRef<{ id: number; x: number; y: number } | null>(null);

    const zoom = (factor: number, x = 0, y = 0) =>
        setView((current) => {
            const scale = Math.min(8, Math.max(0.25, current.scale * factor));
            const ratio = scale / current.scale;
            return { scale, x: x - (x - current.x) * ratio, y: y - (y - current.y) * ratio };
        });

    useEffect(() => {
        const rendered = contentRef.current?.querySelector<SVGSVGElement>('svg');
        if (rendered) {
            fitMermaidSvgToContent(rendered);
            rendered.style.width = '100%';
            rendered.style.height = '100%';
            rendered.style.maxWidth = 'none';
            rendered.style.maxHeight = 'none';
        }
    }, [svg]);

    useEffect(() => {
        const viewport = viewportRef.current;
        if (!viewport) return;
        const wheel = (event: WheelEvent) => {
            event.preventDefault();
            const bounds = viewport.getBoundingClientRect();
            zoom(
                Math.exp(-Math.max(-100, Math.min(100, event.deltaY)) * 0.01),
                event.clientX - bounds.left - bounds.width / 2,
                event.clientY - bounds.top - bounds.height / 2,
            );
        };
        viewport.addEventListener('wheel', wheel, { passive: false });
        return () => viewport.removeEventListener('wheel', wheel);
    }, []);

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-2">
            <div className="flex items-center gap-2 text-sm">
                <button
                    type="button"
                    aria-label={__('Zoom out preview', 'iarf-network')}
                    onClick={() => zoom(1 / 1.25)}
                    disabled={view.scale <= 0.25}
                    className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-50"
                >
                    −
                </button>
                <output
                    aria-label={__('Preview zoom', 'iarf-network')}
                    className="min-w-12 text-center tabular-nums"
                >
                    {formatPercent(view.scale * 100)}
                </output>
                <button
                    type="button"
                    aria-label={__('Zoom in preview', 'iarf-network')}
                    onClick={() => zoom(1.25)}
                    disabled={view.scale >= 8}
                    className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-50"
                >
                    +
                </button>
                <button
                    type="button"
                    onClick={() => setView(fit)}
                    className="rounded border border-slate-300 bg-white px-3 py-1"
                >
                    {__('Fit diagram', 'iarf-network')}
                </button>
            </div>
            <div
                ref={viewportRef}
                role="region"
                aria-label={__('Diagram preview', 'iarf-network')}
                aria-describedby="mermaid-preview-controls"
                tabIndex={0}
                className="relative h-96 min-h-72 shrink-0 touch-none overflow-hidden rounded-xl border border-slate-200 bg-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-500"
                style={{ cursor: 'grab' }}
                onKeyDown={(event) => {
                    if (event.target !== event.currentTarget) return;
                    if (event.key === '+' || event.key === '=') zoom(1.25);
                    else if (event.key === '-') zoom(1 / 1.25);
                    else if (event.key === 'Home' || event.key === '0') setView(fit);
                    else if (
                        ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)
                    ) {
                        setView((current) => ({
                            ...current,
                            x:
                                current.x +
                                (event.key === 'ArrowLeft'
                                    ? -30
                                    : event.key === 'ArrowRight'
                                      ? 30
                                      : 0),
                            y:
                                current.y +
                                (event.key === 'ArrowUp'
                                    ? -30
                                    : event.key === 'ArrowDown'
                                      ? 30
                                      : 0),
                        }));
                    } else return;
                    event.preventDefault();
                    event.stopPropagation();
                }}
                onPointerDown={(event) => {
                    if (event.button !== 0 || (event.target as Element).closest('a')) return;
                    dragRef.current = { id: event.pointerId, x: event.clientX, y: event.clientY };
                    event.currentTarget.setPointerCapture(event.pointerId);
                    event.preventDefault();
                    event.currentTarget.focus();
                }}
                onPointerMove={(event) => {
                    const drag = dragRef.current;
                    if (!drag || drag.id !== event.pointerId) return;
                    const dx = event.clientX - drag.x,
                        dy = event.clientY - drag.y;
                    dragRef.current = { id: drag.id, x: event.clientX, y: event.clientY };
                    setView((current) => ({ ...current, x: current.x + dx, y: current.y + dy }));
                }}
                onLostPointerCapture={() => {
                    dragRef.current = null;
                }}
                onPointerUp={(event) => {
                    if (event.currentTarget.hasPointerCapture(event.pointerId))
                        event.currentTarget.releasePointerCapture(event.pointerId);
                }}
                onPointerCancel={() => {
                    dragRef.current = null;
                }}
            >
                <div
                    className="absolute inset-4"
                    style={{
                        transform: `translate(${view.x}px, ${view.y}px) scale(${view.scale})`,
                        transformOrigin: 'center',
                    }}
                >
                    {image}
                </div>
            </div>
            <p id="mermaid-preview-controls" className="text-xs text-slate-500">
                {__(
                    'Scroll to zoom · drag to pan. Keyboard: +/− to zoom, arrows to pan, Home to fit.',
                    'iarf-network',
                )}
            </p>
        </div>
    );
}
