/**
 * Mermaid 12 registers its ELK and cose-bilkent layouts behind a build-time switch that its tiny
 * build leaves off. The app sets the layout to dagre (renderMermaid.ts), and a diagram cannot
 * change that: init directives and frontmatter configuration are refused. Mermaid's own default
 * layout is ELK, so a render that skips the app's settings falls back to dagre once these loaders
 * are gone. An empty stand-in for elkjs would throw there instead.
 */
export const MERMAID_REGISTRY_CHUNK = /[\\/]mermaid[\\/]dist[\\/]chunks[\\/]mermaid\.core[\\/]/;

const REMOVED_BLOCKS = [
    { name: 'ELK algorithm list', pattern: /var ELK_ALGORITHMS = \[[\s\S]*?\];\n/ },
    { name: 'ELK loader list', pattern: /var elkLayoutLoaders = [\s\S]*?"elkLayoutLoaders"\);\n/ },
    {
        name: 'switch that adds the cose-bilkent and ELK loaders',
        pattern: /\.\.\.true \? \[[\s\S]*?\] : \[\]/,
    },
];

/**
 * Remove the ELK and cose-bilkent loaders from the layout registry in Mermaid's registry chunk.
 * Returns null for any other module. Throws when the registry is not in the shape this was
 * written for, so that a Mermaid upgrade cannot bring the loaders back unnoticed.
 */
export function trimMermaidLayouts(code) {
    if (!code.includes('var elkLayoutLoaders')) return null;
    let trimmed = code;
    for (const { name, pattern } of REMOVED_BLOCKS) {
        const found = trimmed.match(new RegExp(pattern.source, 'g'))?.length ?? 0;
        if (found !== 1) {
            throw new Error(`Mermaid layout registry: expected one ${name}, found ${found}`);
        }
        trimmed = trimmed.replace(pattern, '');
    }
    return trimmed;
}
