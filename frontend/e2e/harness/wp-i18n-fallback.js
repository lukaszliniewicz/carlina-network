// English fallback for the WordPress i18n singleton. Production pages get window.wp from
// WordPress; the harness injects this script into every page (see e2e/vite.config.ts), and a
// page that assigns its own window.wp later replaces it.
window.wp ??= {
    i18n: {
        __: (text) => text,
        _x: (text) => text,
        _n: (single, plural, count) => (count === 1 ? single : plural),
        _nx: (single, plural, count) => (count === 1 ? single : plural),
        sprintf: (format, ...args) => {
            let next = 0;
            return format.replace(/%(?:(\d+)\$)?[sd]/g, (_match, position) =>
                String(position ? args[Number(position) - 1] : args[next++]),
            );
        },
    },
};
