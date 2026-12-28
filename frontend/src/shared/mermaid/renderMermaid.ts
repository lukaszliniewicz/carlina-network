import { resolveSafeNavigationUrl } from '../navigation/safeNavigation';
import { __, sprintf } from '@/shared/i18n/wordpress';
import {
    normalizeMermaidContent,
    validateMermaidSource,
    type MermaidContent,
} from './mermaidContent';
import {
    LIGHT_PALETTE,
    paletteKey,
    themeVariablesFor,
    type DiagramPalette,
} from './mermaidPalette';

let mermaidPromise: Promise<typeof import('mermaid').default> | null = null;
let renderSequence = 0;
// Mermaid keeps one theme at a time, so renders take turns: each sets its palette, then draws.
let renderQueue: Promise<unknown> = Promise.resolve();
let initializedPalette = '';

const IARF_MERMAID_CONFIG = {
    startOnLoad: false,
    securityLevel: 'strict' as const,
    suppressErrorRendering: true,
    theme: 'base' as const,
    layout: 'dagre',
    look: 'classic' as const,
    fontFamily: 'Lato, ui-sans-serif, system-ui, sans-serif',
    htmlLabels: false,
    maxTextSize: 50_000,
    maxEdges: 500,
    secure: [
        'secure',
        'securityLevel',
        'startOnLoad',
        'maxTextSize',
        'maxEdges',
        'suppressErrorRendering',
        'theme',
        'layout',
        'look',
        'themeVariables',
        'themeCSS',
        'fontFamily',
        'htmlLabels',
    ],
    flowchart: {
        htmlLabels: false,
        useMaxWidth: true,
    },
};

const loadMermaid = async () => {
    if (!mermaidPromise) {
        mermaidPromise = import('mermaid').then((module) => module.default);
    }
    return mermaidPromise;
};

const replaceAccessibility = (svg: SVGSVGElement, content: MermaidContent, id: string) => {
    if (!content.title && !content.description) return;

    svg.querySelectorAll(':scope > title, :scope > desc').forEach((node) => node.remove());
    const first = svg.firstChild;
    const labelledBy: string[] = [];

    if (content.description) {
        const description = svg.ownerDocument.createElementNS('http://www.w3.org/2000/svg', 'desc');
        description.id = `${id}-description`;
        description.textContent = content.description;
        svg.insertBefore(description, first);
        svg.setAttribute('aria-describedby', description.id);
    } else {
        svg.removeAttribute('aria-describedby');
    }

    if (content.title) {
        const title = svg.ownerDocument.createElementNS('http://www.w3.org/2000/svg', 'title');
        title.id = `${id}-title`;
        title.textContent = content.title;
        svg.insertBefore(title, svg.firstChild);
        labelledBy.push(title.id);
    }

    if (labelledBy.length) svg.setAttribute('aria-labelledby', labelledBy.join(' '));
    else svg.removeAttribute('aria-labelledby');
    svg.setAttribute('role', 'img');
};

const isSafeSvgReference = (value: string) => {
    const normalized = value.trim();
    return !normalized || normalized.startsWith('#');
};

const sanitizeRenderedSvg = (rawSvg: string, content: MermaidContent, id: string) => {
    // Mermaid emits xlink:href without declaring its namespace for linked nodes.
    const namespacedSvg = rawSvg.replace(/<svg\b[^>]*>/, (openingTag) =>
        /\bxmlns:xlink\s*=/.test(openingTag)
            ? openingTag
            : openingTag.replace('<svg', '<svg xmlns:xlink="http://www.w3.org/1999/xlink"'),
    );
    const documentNode = new DOMParser().parseFromString(namespacedSvg, 'image/svg+xml');
    if (documentNode.querySelector('parsererror'))
        throw new Error(__('Mermaid returned invalid SVG.', 'iarf-network'));

    const svg = documentNode.documentElement;
    if (svg.localName.toLowerCase() !== 'svg')
        throw new Error(__('Mermaid did not return an SVG document.', 'iarf-network'));

    svg.querySelectorAll('script, foreignObject, iframe, object, embed').forEach((node) =>
        node.remove(),
    );
    svg.querySelectorAll('*').forEach((element) => {
        Array.from(element.attributes).forEach((attribute) => {
            const name = attribute.name.toLowerCase();
            if (name.startsWith('on')) {
                element.removeAttribute(attribute.name);
                return;
            }
            if (name === 'href' || name === 'xlink:href') {
                const navigation =
                    element.localName === 'a'
                        ? resolveSafeNavigationUrl(attribute.value, window.location.href)
                        : null;
                if (navigation) {
                    element.setAttribute('href', navigation.href);
                    if (name === 'xlink:href') element.removeAttribute(attribute.name);
                } else if (!isSafeSvgReference(attribute.value)) {
                    element.removeAttribute(attribute.name);
                }
                return;
            }
            if (name === 'style' && /url\((?!\s*['"]?#)/i.test(attribute.value)) {
                element.removeAttribute(attribute.name);
            }
        });
    });
    svg.querySelectorAll('style').forEach((style) => {
        if (/@import|url\((?!\s*['"]?#)/i.test(style.textContent || '')) style.remove();
    });

    svg.querySelectorAll('a[href]').forEach((anchor) => {
        anchor.setAttribute('target', '_blank');
        anchor.setAttribute('rel', 'noopener noreferrer');
        anchor.setAttribute('tabindex', '0');
        anchor.setAttribute(
            'aria-label',
            sprintf(
                __('%s (opens in a new tab)', 'iarf-network'),
                anchor.textContent?.trim() || __('Diagram link', 'iarf-network'),
            ),
        );
    });

    svg.removeAttribute('height');
    svg.removeAttribute('width');
    svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');
    svg.setAttribute('focusable', 'false');
    replaceAccessibility(svg as unknown as SVGSVGElement, content, id);
    if (svg.querySelector('a[href]')) svg.setAttribute('role', 'group');

    return new XMLSerializer().serializeToString(svg);
};

export const renderMermaidSvg = async (
    input: Partial<MermaidContent>,
    palette: DiagramPalette = LIGHT_PALETTE,
) => {
    const content = normalizeMermaidContent(input);
    const validationError = validateMermaidSource(content.source);
    if (validationError) throw new Error(validationError);

    const job = renderQueue.then(async () => {
        const mermaid = await loadMermaid();
        const key = paletteKey(palette);
        if (key !== initializedPalette) {
            mermaid.initialize({
                ...IARF_MERMAID_CONFIG,
                themeVariables: themeVariablesFor(palette),
            });
            initializedPalette = key;
        }
        const id = `iarf-mermaid-${Date.now().toString(36)}-${(++renderSequence).toString(36)}`;
        const result = await mermaid.render(id, content.source);
        return sanitizeRenderedSvg(result.svg, content, id);
    });
    renderQueue = job.catch((): void => undefined);
    return job;
};

export const fitMermaidSvgToContent = (svg: SVGSVGElement, padding = 16) => {
    const graph = svg.querySelector<SVGGraphicsElement>('g.root');
    if (!graph || typeof graph.getBBox !== 'function') {
        return new XMLSerializer().serializeToString(svg);
    }

    try {
        const bounds = graph.getBBox();
        if (
            !Number.isFinite(bounds.x) ||
            !Number.isFinite(bounds.y) ||
            !Number.isFinite(bounds.width) ||
            !Number.isFinite(bounds.height) ||
            bounds.width <= 0 ||
            bounds.height <= 0
        ) {
            return new XMLSerializer().serializeToString(svg);
        }

        const width = bounds.width + padding * 2;
        const height = bounds.height + padding * 2;
        svg.setAttribute(
            'viewBox',
            [bounds.x - padding, bounds.y - padding, width, height].join(' '),
        );
        svg.style.maxWidth = `${Math.ceil(width)}px`;
        // A diagram is never drawn below three quarters of its natural size, at any width:
        // a wider one scrolls sideways in its box instead of shrinking further.
        const wrapper = svg.parentElement?.closest<HTMLElement>('.iarf-mermaid-rendered');
        if (wrapper) wrapper.style.minWidth = `${Math.ceil(width * 0.75)}px`;
    } catch {
        // Mermaid's original viewBox remains a safe fallback in browsers without
        // live SVG geometry support.
    }

    return new XMLSerializer().serializeToString(svg);
};

export const mermaidRuntimeIsLoaded = () => mermaidPromise !== null;
