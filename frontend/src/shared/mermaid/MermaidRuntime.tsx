import React, { useCallback, useEffect, useRef, useState } from 'react';
import Lightbox, { type LightboxMedia } from '@/shared/components/Lightbox';
import { readMermaidFigure, type MermaidContent } from './mermaidContent';
import { fitMermaidSvgToContent, renderMermaidSvg } from './renderMermaid';
import { paletteKey, readDiagramPalette } from './mermaidPalette';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface RenderedDiagram {
    key: string;
    content: MermaidContent;
    svg: string;
}

const renderedDiagrams = new WeakMap<HTMLElement, RenderedDiagram>();
const renderPromises = new WeakMap<
    HTMLElement,
    { key: string; promise: Promise<RenderedDiagram> }
>();

const diagramKey = (content: MermaidContent) =>
    [content.source, content.title, content.caption, content.description].join('\u001f');

const removeRuntimeNodes = (figure: HTMLElement) => {
    figure
        .querySelectorAll(':scope .iarf-mermaid-rendered, :scope .iarf-mermaid-error')
        .forEach((node) => node.remove());
};

const renderFigure = async (figure: HTMLElement): Promise<RenderedDiagram> => {
    const content = readMermaidFigure(figure);
    const palette = readDiagramPalette(figure);
    const key = `${diagramKey(content)}\u001e${paletteKey(palette)}`;
    const existing = renderedDiagrams.get(figure);
    if (existing?.key === key) return existing;

    const pending = renderPromises.get(figure);
    if (pending) {
        return pending.key === key
            ? pending.promise
            : pending.promise.catch((): void => undefined).then(() => renderFigure(figure));
    }

    const promise = (async () => {
        const stage = figure.querySelector<HTMLElement>('.iarf-mermaid-stage');
        if (!stage) throw new Error('The saved diagram is missing its source container.');

        // A new palette for the same diagram keeps the old drawing until the new one is ready.
        const recolour =
            existing !== undefined && diagramKey(existing.content) === diagramKey(content);
        if (!recolour) {
            removeRuntimeNodes(figure);
            figure.dataset.iarfMermaidState = 'loading';
            figure.setAttribute('aria-busy', 'true');
        }

        try {
            const svg = await renderMermaidSvg(content, palette);
            removeRuntimeNodes(figure);
            const rendered = document.createElement('div');
            rendered.className = 'iarf-mermaid-rendered';
            rendered.innerHTML = svg;
            stage.append(rendered);
            const renderedSvg = rendered.querySelector<SVGSVGElement>('svg');
            // The viewer's canvas can be white or dark: the copy brings its own page colour.
            if (renderedSvg) renderedSvg.style.backgroundColor = palette.surface;
            const fittedSvg = renderedSvg ? fitMermaidSvgToContent(renderedSvg) : svg;

            // Keep a native keyboard control beside the SVG so its links retain their semantics.
            const openViewer = document.createElement('button');
            openViewer.type = 'button';
            openViewer.className = 'iarf-mermaid-open-viewer';
            openViewer.textContent = sprintf(
                /* translators: %s: title of the diagram. */
                __('Open diagram viewer: %s', 'iarf-network'),
                content.title || __('Diagram', 'iarf-network'),
            );
            rendered.prepend(openViewer);

            figure.dataset.iarfMermaidState = 'rendered';
            figure.removeAttribute('aria-busy');
            const result = { key, content, svg: fittedSvg };
            renderedDiagrams.set(figure, result);
            return result;
        } catch (error) {
            removeRuntimeNodes(figure);
            const message =
                error instanceof Error
                    ? error.message
                    : __('The diagram could not be rendered.', 'iarf-network');
            const errorNode = document.createElement('div');
            errorNode.className = 'iarf-mermaid-error';
            errorNode.setAttribute('role', 'alert');
            const heading = document.createElement('strong');
            heading.textContent = __('Diagram could not be rendered', 'iarf-network');
            const detail = document.createElement('span');
            detail.textContent = message;
            errorNode.append(heading, detail);
            stage.append(errorNode);
            figure.dataset.iarfMermaidState = 'error';
            figure.removeAttribute('aria-busy');
            throw error;
        } finally {
            renderPromises.delete(figure);
        }
    })();

    renderPromises.set(figure, { key, promise });
    return promise;
};

const diagramFigures = (root: ParentNode = document) =>
    Array.from(root.querySelectorAll<HTMLElement>('.iarf-network figure.iarf-mermaid')).filter(
        isRuntimeFigure,
    );

const isRuntimeFigure = (figure: Element) =>
    figure.matches('figure.iarf-mermaid') &&
    !figure.closest('.ProseMirror') &&
    !figure.closest('[data-iarf-mermaid-preview]');

export default function MermaidRuntime(): React.ReactElement | null {
    const [viewer, setViewer] = useState<{
        images: LightboxMedia[];
        index: number;
    } | null>(null);
    const observerRef = useRef<IntersectionObserver | null>(null);
    const scheduledRef = useRef(new WeakSet<HTMLElement>());
    const objectUrlsRef = useRef<string[]>([]);

    const schedule = useCallback((figure: HTMLElement) => {
        if (scheduledRef.current.has(figure)) return;
        scheduledRef.current.add(figure);
        observerRef.current?.observe(figure);
    }, []);

    const scan = useCallback(
        (root: ParentNode = document) => {
            diagramFigures(root).forEach(schedule);
        },
        [schedule],
    );

    const closeViewer = useCallback(() => {
        objectUrlsRef.current.forEach((url) => URL.revokeObjectURL(url));
        objectUrlsRef.current = [];
        setViewer(null);
    }, []);

    useEffect(() => {
        observerRef.current = new IntersectionObserver(
            (entries) => {
                entries.forEach((entry) => {
                    if (!entry.isIntersecting) return;
                    const figure = entry.target as HTMLElement;
                    observerRef.current?.unobserve(figure);
                    renderFigure(figure).catch((): void => undefined);
                });
            },
            { rootMargin: '500px 0px' },
        );

        scan();
        const mutationObserver = new MutationObserver((mutations) => {
            mutations.forEach((mutation) => {
                mutation.addedNodes.forEach((node) => {
                    if (!(node instanceof Element)) return;
                    if (isRuntimeFigure(node)) schedule(node as HTMLElement);
                    scan(node);
                });
            });
        });
        mutationObserver.observe(document.body, { childList: true, subtree: true });

        // Light and dark are written as data-iarf-mode on the document or a product boundary.
        // Drawn diagrams are drawn again; one whose palette has not changed is left alone.
        // Boundaries copy their owner's colours in observers of their own, so the palette is
        // read on the next frame, once they all have.
        let modeFrame = 0;
        const modeObserver = new MutationObserver(() => {
            if (modeFrame) return;
            modeFrame = requestAnimationFrame(() => {
                modeFrame = 0;
                diagramFigures()
                    .filter((figure) => renderedDiagrams.has(figure) || renderPromises.has(figure))
                    .forEach((figure) => {
                        renderFigure(figure).catch((): void => undefined);
                    });
            });
        });
        modeObserver.observe(document.documentElement, {
            subtree: true,
            attributes: true,
            attributeFilter: ['data-iarf-mode'],
        });

        const handleClick = async (event: MouseEvent) => {
            const target = event.target instanceof Element ? event.target : null;
            const surface = target?.closest('.iarf-mermaid-rendered');
            if (!surface || target?.closest('a')) return;
            const selectedFigure = surface.closest<HTMLElement>('figure.iarf-mermaid');
            if (!selectedFigure || !isRuntimeFigure(selectedFigure)) return;
            event.preventDefault();
            event.stopPropagation();

            const mount = selectedFigure.closest<HTMLElement>('[data-iarf-app="network"]');
            const figures = diagramFigures(mount || document);
            const results = await Promise.all(
                figures.map(async (figure) => {
                    try {
                        return await renderFigure(figure);
                    } catch {
                        return null;
                    }
                }),
            );
            const available = figures
                .map((figure, index) => ({ figure, rendered: results[index] }))
                .filter((entry): entry is { figure: HTMLElement; rendered: RenderedDiagram } =>
                    Boolean(entry.rendered),
                );
            const selectedIndex = available.findIndex((entry) => entry.figure === selectedFigure);
            if (selectedIndex < 0) return;

            closeViewer();
            const images: LightboxMedia[] = available.map(({ rendered }) => {
                const url = URL.createObjectURL(
                    new Blob([rendered.svg], { type: 'image/svg+xml' }),
                );
                objectUrlsRef.current.push(url);
                return {
                    url,
                    viewer_url: url,
                    original_url: url,
                    download_url: url,
                    type: 'image/svg+xml',
                    media_kind: 'diagram',
                    diagramLinks: Array.from(
                        new DOMParser()
                            .parseFromString(rendered.svg, 'image/svg+xml')
                            .querySelectorAll('a[href]'),
                    ).map((anchor) => ({
                        href: anchor.getAttribute('href') || '',
                        label: anchor.textContent?.trim() || __('Diagram link', 'iarf-network'),
                    })),
                    name: rendered.content.title || __('Diagram', 'iarf-network'),
                    alt_text:
                        rendered.content.description ||
                        rendered.content.title ||
                        __('Diagram', 'iarf-network'),
                    caption: rendered.content.caption || rendered.content.title,
                };
            });
            setViewer({ images, index: selectedIndex });
        };
        document.addEventListener('click', handleClick);

        return () => {
            mutationObserver.disconnect();
            modeObserver.disconnect();
            cancelAnimationFrame(modeFrame);
            observerRef.current?.disconnect();
            observerRef.current = null;
            document.removeEventListener('click', handleClick);
            objectUrlsRef.current.forEach((url) => URL.revokeObjectURL(url));
            objectUrlsRef.current = [];
        };
    }, [closeViewer, scan, schedule]);

    return viewer ? (
        <Lightbox images={viewer.images} initialIndex={viewer.index} onClose={closeViewer} />
    ) : null;
}
