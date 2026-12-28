/** @type {import('tailwindcss').Config} */
import typography from '@tailwindcss/typography';

export default {
    content: [
        './index.html',
        './shell.html',
        './src/**/*.{js,ts,jsx,tsx}',
        '../wp-content/plugins/iarf-network/iarf-network.php',
    ],
    theme: {
        extend: {
            colors: {
                primary: 'var(--iarf-color-primary, var(--wp--preset--color--primary))',
                'primary-subtle':
                    'var(--iarf-color-primary-subtle, var(--wp--preset--color--primary-subtle))',
                'primary-light':
                    'var(--iarf-color-primary-light, var(--wp--preset--color--primary-light))',
                'primary-dark':
                    'var(--iarf-color-primary-dark, var(--wp--preset--color--primary-dark))',
                'background-alt':
                    'var(--iarf-color-surface-muted, var(--wp--preset--color--background-alt))',
                border: 'var(--iarf-color-border, var(--wp--preset--color--border))',
                foreground: 'var(--iarf-color-text, var(--wp--preset--color--foreground))',
                muted: 'var(--iarf-color-muted, var(--wp--preset--color--text-muted))',
            },
            fontFamily: {
                primary:
                    'var(--iarf-font-body, var(--wp--preset--font-family--primary, "Lato", ui-sans-serif, system-ui, sans-serif))',
                heading:
                    'var(--iarf-font-heading, var(--wp--preset--font-family--heading, var(--wp--preset--font-family--primary, "Lato", ui-sans-serif, system-ui, sans-serif)))',
            },
            fontWeight: {
                medium: 'var(--font-weight-medium)',
                bold: 'var(--font-weight-bold)',
                heading: 'var(--font-weight-heading)',
            },
            borderRadius: {
                base: 'var(--border-radius-base)',
            },
        },
    },
    plugins: [typography()],
    important: '.iarf-network',
};
