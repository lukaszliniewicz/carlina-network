import { lazy, Suspense, useEffect, useMemo, useRef, useState, type RefObject } from 'react';
import type { LightboxMedia } from '@/shared/components/Lightbox';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { holdEmbeds } from '@/shared/security/heldEmbeds';
import { sanitizePageHtml } from '@/shared/security/sanitizePageHtml';
import { addQuoteHeadings } from '@/shared/components/quoteHeading';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { prepareTextHtml, type TextLinkResolvers } from './prepareTextHtml';
import { parseSeekSeconds } from './textIndex';

// Loaded when a figure is first opened, not with the text.
const Lightbox = lazy(() => loadChunkWithRecovery(() => import('@/shared/components/Lightbox')));

/** The text's figures as the lightbox shows them, in reading order. */
const figureMedia = (node: HTMLElement): Array<{ image: HTMLImageElement; media: LightboxMedia }> =>
    Array.from(node.querySelectorAll<HTMLImageElement>('figure.iarf-figure img[src]')).map(
        (image) => {
            const full = image.getAttribute('data-iarf-full-src') || image.src;
            const caption = image
                .closest('figure')
                ?.querySelector('figcaption')
                ?.textContent?.replace(/\s+/g, ' ')
                .trim();
            const width = Number(image.getAttribute('width')) || undefined;
            const height = Number(image.getAttribute('height')) || undefined;
            return {
                image,
                media: {
                    url: full,
                    original_url: full,
                    viewer_url: full,
                    media_kind:
                        image.getAttribute('data-iarf-media-kind') === 'diagram'
                            ? 'diagram'
                            : 'photo',
                    alt_text: image.getAttribute('alt') || '',
                    caption: caption || undefined,
                    width,
                    height,
                },
            };
        },
    );

/**
 * The one place a course text's body reaches the DOM. The stored HTML goes through the page
 * policy here, in the same step that renders it, so no other path can hand it an unsanitised
 * string. Mermaid diagrams, local times and code blocks are picked up by the app's shared
 * runtimes, as in posts.
 */
export default function CourseTextBody({
    body,
    lang,
    permalink,
    resolvers,
    onSeekHere,
    onSeekOpen,
    bodyRef,
    headingOffset = 0,
    onImagesExpired,
}: {
    body: string;
    lang?: string;
    /** The text's own document address (with any language prefix), for "copy a link". */
    permalink: string;
    /** Memoise: a new object renders the body again. */
    resolvers: TextLinkResolvers;
    onSeekHere?: (seconds: number, link: HTMLAnchorElement) => void;
    onSeekOpen?: (href: string, link: HTMLAnchorElement) => void;
    bodyRef?: RefObject<HTMLDivElement | null>;
    /** Read in place under a section heading: the body's headings go one level down. */
    headingOffset?: number;
    /**
     * A figure's signed address no longer loads (it outlived its signature on a long read): ask
     * for the text again, which signs them anew. Called at most once per body.
     */
    onImagesExpired?: () => void;
}) {
    const ownRef = useRef<HTMLDivElement>(null);
    const ref = bodyRef ?? ownRef;
    const [viewer, setViewer] = useState<{ images: LightboxMedia[]; index: number } | null>(null);
    const html = useMemo(
        () =>
            holdEmbeds(
                prepareTextHtml(addQuoteHeadings(sanitizePageHtml(body)), resolvers, headingOffset),
            ),
        [body, resolvers, headingOffset],
    );

    // A table wider than the column scrolls sideways in its own box: only then is it a named
    // region the keyboard can reach, numbered when more than one does. Measured after layout and
    // again when a table or its box changes size; a table that fits is just a table.
    useEffect(() => {
        const node = ref.current;
        if (!node) return;
        const wrappers = Array.from(node.querySelectorAll<HTMLElement>('div.tableWrapper'));
        if (wrappers.length === 0) return;
        const label = () => {
            const overflowing = wrappers.filter(
                (wrapper) => wrapper.scrollWidth > wrapper.clientWidth + 1,
            );
            wrappers.forEach((wrapper) => {
                const index = overflowing.indexOf(wrapper);
                if (index < 0) {
                    wrapper.removeAttribute('role');
                    wrapper.removeAttribute('tabindex');
                    wrapper.removeAttribute('aria-label');
                    return;
                }
                wrapper.setAttribute('role', 'region');
                wrapper.setAttribute('tabindex', '0');
                wrapper.setAttribute(
                    'aria-label',
                    overflowing.length > 1
                        ? sprintf(
                              /* translators: %d: the number of the table in the text, from 1. */
                              __(
                                  'Table %d; scroll horizontally to see more columns',
                                  'iarf-network',
                              ),
                              index + 1,
                          )
                        : __('Table; scroll horizontally to see more columns', 'iarf-network'),
                );
            });
        };
        let frame = 0;
        const schedule = () => {
            if (!frame)
                frame = window.requestAnimationFrame(() => {
                    frame = 0;
                    label();
                });
        };
        label();
        const observer =
            typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(schedule);
        for (const wrapper of wrappers) {
            observer?.observe(wrapper);
            const table = wrapper.querySelector('table');
            if (table) observer?.observe(table);
        }
        return () => {
            observer?.disconnect();
            window.cancelAnimationFrame(frame);
        };
    }, [html, ref]);

    useEffect(() => {
        const node = ref.current;
        if (!node) return;
        const click = (event: MouseEvent) => {
            const target = event.target instanceof Element ? event.target : null;
            const copy = target?.closest<HTMLButtonElement>('button[data-copy-heading]');
            if (copy && node.contains(copy)) {
                event.preventDefault();
                const url = new URL(permalink, window.location.origin);
                url.hash = copy.dataset.copyHeading || '';
                void navigator.clipboard
                    ?.writeText(url.toString())
                    .then(() => toast.success(__('Link copied', 'iarf-network')))
                    .catch(() => toast.error(__('Could not copy the link', 'iarf-network')));
                return;
            }
            const figure = target?.closest<HTMLElement>('figure.iarf-figure');
            if (
                figure &&
                node.contains(figure) &&
                (target?.closest('[data-iarf-figure-open]') || target?.tagName === 'IMG')
            ) {
                const image = figure.querySelector<HTMLImageElement>('img[src]');
                const figures = figureMedia(node);
                const index = figures.findIndex((entry) => entry.image === image);
                if (index < 0) return;
                event.preventDefault();
                setViewer({ images: figures.map((entry) => entry.media), index });
                return;
            }
            const seek = target?.closest<HTMLAnchorElement>('a[data-iarf-seek-plan]');
            if (!seek || !node.contains(seek)) return;
            if (
                event.button !== 0 ||
                event.metaKey ||
                event.ctrlKey ||
                event.shiftKey ||
                event.altKey
            )
                return;
            if (seek.dataset.iarfSeekPlan === 'here') {
                const seconds = parseSeekSeconds(seek.dataset.iarfSeek);
                if (seconds === null || !onSeekHere) return;
                event.preventDefault();
                onSeekHere(seconds, seek);
            } else if (seek.dataset.iarfSeekPlan === 'open' && onSeekOpen) {
                // The app path, not the href: under a language prefix the href carries it.
                const path = seek.dataset.iarfSeekTo;
                if (!path) return;
                event.preventDefault();
                onSeekOpen(path, seek);
            }
        };
        node.addEventListener('click', click);
        return () => node.removeEventListener('click', click);
    }, [onSeekHere, onSeekOpen, permalink, ref]);

    // An image error does not bubble; listened for on the way down instead.
    const expiredRef = useRef(false);
    useEffect(() => {
        expiredRef.current = false;
    }, [html]);
    useEffect(() => {
        const node = ref.current;
        if (!node || !onImagesExpired) return;
        const failed = (event: Event) => {
            const image = event.target instanceof HTMLImageElement ? event.target : null;
            if (!image?.closest('figure.iarf-figure') || expiredRef.current) return;
            expiredRef.current = true;
            onImagesExpired();
        };
        node.addEventListener('error', failed, true);
        return () => node.removeEventListener('error', failed, true);
    }, [html, onImagesExpired, ref]);

    return (
        <>
            <div
                ref={ref}
                className="course-text-body prose"
                lang={lang}
                // eslint-disable-next-line @eslint-react/dom-no-dangerously-set-innerhtml -- The course text sink: `body` passes the page policy (sanitizePageHtml) in the memo above.
                dangerouslySetInnerHTML={{ __html: html }}
            />
            {viewer && (
                <Suspense fallback={null}>
                    <Lightbox
                        images={viewer.images}
                        initialIndex={viewer.index}
                        onClose={() => setViewer(null)}
                    />
                </Suspense>
            )}
        </>
    );
}
