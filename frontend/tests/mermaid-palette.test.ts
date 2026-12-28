import assert from 'node:assert/strict';
import test from 'node:test';
import {
    LIGHT_PALETTE,
    paletteKey,
    readDiagramPalette,
    themeVariablesFor,
    type DiagramPalette,
} from '../src/shared/mermaid/mermaidPalette.ts';

// The theme variables the renderer used before diagrams followed the page's colours.
const previousLightTheme = {
    fontFamily: 'Lato, ui-sans-serif, system-ui, sans-serif',
    fontSize: '15px',
    background: '#ffffff',
    primaryColor: '#e8f2ff',
    primaryTextColor: '#343a40',
    primaryBorderColor: '#246fbd',
    secondaryColor: '#f8f9fa',
    secondaryTextColor: '#343a40',
    secondaryBorderColor: '#64748b',
    tertiaryColor: '#ffffff',
    tertiaryTextColor: '#343a40',
    tertiaryBorderColor: '#dee2e6',
    lineColor: '#64748b',
    textColor: '#343a40',
    mainBkg: '#e8f2ff',
    nodeBorder: '#246fbd',
    clusterBkg: '#f8f9fa',
    clusterBorder: '#dee2e6',
    edgeLabelBackground: '#ffffff',
    actorBkg: '#e8f2ff',
    actorBorder: '#246fbd',
    actorTextColor: '#343a40',
    signalColor: '#1a5494',
    signalTextColor: '#343a40',
    labelBoxBkgColor: '#ffffff',
    labelBoxBorderColor: '#dee2e6',
    labelTextColor: '#343a40',
    noteBkgColor: '#fff8df',
    noteBorderColor: '#d7b85b',
    noteTextColor: '#343a40',
    activationBkgColor: '#e8f2ff',
    activationBorderColor: '#246fbd',
    sequenceNumberColor: '#ffffff',
};

const darkPalette: DiagramPalette = {
    surface: '#1b2330',
    surfaceMuted: '#151b25',
    border: '#3a4558',
    text: '#e6ebf2',
    muted: '#9aa6b8',
    primary: '#8ab8f0',
    primaryDark: '#a9cbf5',
    primarySubtle: '#22344d',
    dark: true,
};

test('the light palette draws diagrams exactly as before', () => {
    assert.deepEqual(themeVariablesFor(LIGHT_PALETTE), {
        ...previousLightTheme,
        darkMode: false,
    });
});

test('a dark palette turns on Mermaid dark mode and its own notes', () => {
    const variables = themeVariablesFor(darkPalette);
    assert.equal(variables.darkMode, true);
    assert.equal(variables.background, '#1b2330');
    assert.equal(variables.mainBkg, '#22344d');
    assert.equal(variables.nodeBorder, '#8ab8f0');
    assert.equal(variables.signalColor, '#8ab8f0', 'signals use the primary colour on dark');
    assert.equal(variables.noteBkgColor, '#3b3420');
    assert.equal(variables.noteBorderColor, '#a8904a');
    assert.equal(variables.noteTextColor, '#e6ebf2');
    assert.notEqual(paletteKey(darkPalette), paletteKey(LIGHT_PALETTE));
    assert.equal(paletteKey({ ...darkPalette }), paletteKey(darkPalette));
});

type Probe = { style: { cssText: string; color: string }; setAttribute(): void; remove(): void };

/** A minimal element whose tokens are `tokens`; `canvas` decides whether colours can be read. */
const fakeElement = (tokens: Record<string, string>, canvas: 'none' | 'pixels') => {
    let filled = '';
    const context = {
        clearRect() {},
        fillRect() {},
        set fillStyle(value: string) {
            filled = value;
        },
        getImageData: () => {
            // The probe's computed colour is the token's value written as r,g,b,a.
            const [red, green, blue, alpha] = filled.split(',').map(Number);
            return { data: [red, green, blue, Math.round(alpha * 255)] };
        },
    };
    const documentNode = {
        defaultView: {
            getComputedStyle: (node: unknown) =>
                node === element
                    ? { getPropertyValue: (name: string) => tokens[name] ?? '' }
                    : { color: tokens[(node as Probe).style.color.slice(4, -1)] ?? '' },
        },
        createElement: (tag: string): unknown =>
            tag === 'canvas'
                ? { getContext: () => (canvas === 'pixels' ? context : null) }
                : {
                      style: {
                          cssText: '',
                          color: '',
                          setProperty(name: string, value: string) {
                              if (name === 'color') this.color = value;
                          },
                      },
                      setAttribute() {},
                      remove() {},
                  },
    };
    const element = { ownerDocument: documentNode, append() {} };
    return element as unknown as Element;
};

test('without a canvas or a window the palette stays light', () => {
    const element = fakeElement({ '--iarf-ui-surface': '27,35,48,1' }, 'none');
    assert.deepEqual(readDiagramPalette(element), LIGHT_PALETTE);
    assert.deepEqual(
        readDiagramPalette({ ownerDocument: { defaultView: null } } as unknown as Element),
        LIGHT_PALETTE,
    );
});

test('tokens become hex over the surface, and a dark surface marks the palette dark', () => {
    const palette = readDiagramPalette(
        fakeElement(
            {
                '--iarf-ui-surface': '27,35,48,1',
                '--iarf-ui-text': '230,235,242,1',
                // Half-transparent white over the dark surface.
                '--iarf-ui-primary-subtle': '255,255,255,0.5',
            },
            'pixels',
        ),
    );
    assert.equal(palette.surface, '#1b2330');
    assert.equal(palette.text, '#e6ebf2');
    assert.equal(palette.primarySubtle, '#8d9198');
    assert.equal(palette.border, LIGHT_PALETTE.border, 'a missing token keeps the light value');
    assert.equal(palette.dark, true);

    const light = readDiagramPalette(
        fakeElement({ '--iarf-ui-surface': '255,255,255,1' }, 'pixels'),
    );
    assert.equal(light.dark, false);
});
