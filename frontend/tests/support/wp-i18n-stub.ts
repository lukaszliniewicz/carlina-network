import { registerHooks } from 'node:module';

// The source modules import the WordPress i18n bridge through the '@/' alias, which plain Node does not
// resolve. The hook maps the alias to src, and the bridge reads window.wp.i18n, which this file supplies
// with source strings, so the real message code runs.
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier.startsWith('@/')) {
            return {
                url: new URL(`../../src/${specifier.slice(2)}.ts`, import.meta.url).href,
                shortCircuit: true,
            };
        }
        return nextResolve(specifier, context);
    },
});

const sourceString = (text: string) => text;
(globalThis as { window?: unknown }).window = {
    wp: {
        i18n: {
            __: sourceString,
            _x: sourceString,
            _n: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            _nx: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            sprintf: (format: string, ...values: unknown[]) =>
                values.reduce<string>(
                    (text, value) => text.replace(/%[sd]/, String(value)),
                    format,
                ),
        },
    },
};
