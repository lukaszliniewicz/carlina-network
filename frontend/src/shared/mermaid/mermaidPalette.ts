/** The page colours a diagram is drawn in, as #rrggbb, read from the tokens around it. */
export interface DiagramPalette {
    surface: string;
    surfaceMuted: string;
    border: string;
    text: string;
    muted: string;
    primary: string;
    primaryDark: string;
    primarySubtle: string;
    dark: boolean;
}

type PaletteColour = Exclude<keyof DiagramPalette, 'dark'>;
type Rgba = readonly [number, number, number, number];

export const LIGHT_PALETTE: Readonly<DiagramPalette> = Object.freeze({
    surface: '#ffffff',
    surfaceMuted: '#f8f9fa',
    border: '#dee2e6',
    text: '#343a40',
    muted: '#64748b',
    primary: '#246fbd',
    primaryDark: '#1a5494',
    primarySubtle: '#e8f2ff',
    dark: false,
});

const TOKENS: Readonly<Record<PaletteColour, string>> = {
    surface: '--iarf-ui-surface',
    surfaceMuted: '--iarf-ui-surface-muted',
    border: '--iarf-ui-border',
    text: '--iarf-ui-text',
    muted: '--iarf-ui-muted',
    primary: '--iarf-ui-primary',
    primaryDark: '--iarf-ui-primary-dark',
    primarySubtle: '--iarf-ui-primary-subtle',
};

const COLOURS = Object.keys(TOKENS) as PaletteColour[];

const pixels = new WeakMap<Document, CanvasRenderingContext2D>();

/** One reused 1×1 canvas per document: painting a colour and reading the pixel back turns any
 *  CSS colour the browser can compute (color-mix(), color(srgb …), oklch()) into plain sRGB. */
const pixelContext = (documentNode: Document) => {
    let context = pixels.get(documentNode) ?? null;
    if (!context) {
        try {
            const canvas = documentNode.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            context = canvas.getContext('2d', { willReadFrequently: true });
        } catch {
            context = null;
        }
        if (context) pixels.set(documentNode, context);
    }
    return context;
};

const toRgba = (documentNode: Document, colour: string): Rgba | null => {
    const context = colour ? pixelContext(documentNode) : null;
    if (!context) return null;
    try {
        context.clearRect(0, 0, 1, 1);
        context.fillStyle = colour;
        context.fillRect(0, 0, 1, 1);
        const [red, green, blue, alpha] = context.getImageData(0, 0, 1, 1).data;
        return [red, green, blue, alpha / 255];
    } catch {
        return null;
    }
};

const flatten = ([red, green, blue, alpha]: Rgba, base: Rgba): Rgba => {
    const mix = (value: number, under: number) => Math.round(value * alpha + under * (1 - alpha));
    return [mix(red, base[0]), mix(green, base[1]), mix(blue, base[2]), 1];
};

const toHex = ([red, green, blue]: Rgba) =>
    `#${[red, green, blue].map((value) => value.toString(16).padStart(2, '0')).join('')}`;

const fromHex = (hex: string): Rgba => [
    parseInt(hex.slice(1, 3), 16),
    parseInt(hex.slice(3, 5), 16),
    parseInt(hex.slice(5, 7), 16),
    1,
];

const relativeLuminance = (hex: string) => {
    const [red, green, blue] = fromHex(hex).map((value) => {
        const channel = value / 255;
        return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
};

/**
 * Reads the appearance tokens in force at `element` through a hidden probe's computed colour.
 * A token that is missing or cannot be read (no canvas, as in tests) keeps the light value.
 */
export const readDiagramPalette = (element: Element): DiagramPalette => {
    const documentNode = element.ownerDocument;
    const view = documentNode?.defaultView;
    if (!view) return { ...LIGHT_PALETTE };

    const declared = view.getComputedStyle(element);
    const probe = documentNode.createElement('span');
    probe.setAttribute('aria-hidden', 'true');
    probe.style.cssText =
        'position:absolute;width:0;height:0;overflow:hidden;visibility:hidden;pointer-events:none';
    element.append(probe);
    try {
        const read = (name: PaletteColour) => {
            if (!declared.getPropertyValue(TOKENS[name]).trim()) return null;
            // Important: dark-mode text rules elsewhere set span colours with !important.
            probe.style.setProperty('color', `var(${TOKENS[name]})`, 'important');
            return toRgba(documentNode, view.getComputedStyle(probe).color);
        };
        const surfaceColour = read('surface');
        const surface = surfaceColour
            ? flatten(surfaceColour, fromHex('#ffffff'))
            : fromHex(LIGHT_PALETTE.surface);
        const palette: DiagramPalette = { ...LIGHT_PALETTE, surface: toHex(surface) };
        for (const name of COLOURS) {
            if (name === 'surface') continue;
            const colour = read(name);
            if (colour) palette[name] = toHex(flatten(colour, surface));
        }
        palette.dark = relativeLuminance(palette.surface) < 0.4;
        return palette;
    } finally {
        probe.remove();
    }
};

export const paletteKey = (palette: DiagramPalette) =>
    [...COLOURS.map((name) => palette[name]), palette.dark ? 'dark' : 'light'].join(' ');

/** Mermaid's base-theme variables for one palette. */
export const themeVariablesFor = (palette: DiagramPalette) => ({
    fontFamily: 'Lato, ui-sans-serif, system-ui, sans-serif',
    fontSize: '15px',
    darkMode: palette.dark,
    background: palette.surface,
    primaryColor: palette.primarySubtle,
    primaryTextColor: palette.text,
    primaryBorderColor: palette.primary,
    secondaryColor: palette.surfaceMuted,
    secondaryTextColor: palette.text,
    secondaryBorderColor: palette.muted,
    tertiaryColor: palette.surface,
    tertiaryTextColor: palette.text,
    tertiaryBorderColor: palette.border,
    lineColor: palette.muted,
    textColor: palette.text,
    mainBkg: palette.primarySubtle,
    nodeBorder: palette.primary,
    clusterBkg: palette.surfaceMuted,
    clusterBorder: palette.border,
    edgeLabelBackground: palette.surface,
    actorBkg: palette.primarySubtle,
    actorBorder: palette.primary,
    actorTextColor: palette.text,
    signalColor: palette.dark ? palette.primary : palette.primaryDark,
    signalTextColor: palette.text,
    labelBoxBkgColor: palette.surface,
    labelBoxBorderColor: palette.border,
    labelTextColor: palette.text,
    noteBkgColor: palette.dark ? '#3b3420' : '#fff8df',
    noteBorderColor: palette.dark ? '#a8904a' : '#d7b85b',
    noteTextColor: palette.text,
    activationBkgColor: palette.primarySubtle,
    activationBorderColor: palette.primary,
    sequenceNumberColor: palette.surface,
});
