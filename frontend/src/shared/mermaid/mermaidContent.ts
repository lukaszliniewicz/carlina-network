import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { displayLocale } from '@/shared/i18n/locale';

export const MERMAID_MAX_SOURCE_LENGTH = 50_000;
export const MERMAID_MAX_TITLE_LENGTH = 180;
export const MERMAID_MAX_CAPTION_LENGTH = 500;
export const MERMAID_MAX_DESCRIPTION_LENGTH = 1_200;

export interface MermaidContent {
    source: string;
    title: string;
    caption: string;
    description: string;
}

const clampText = (value: unknown, maxLength: number) =>
    String(value ?? '')
        .replace(/\r\n?/g, '\n')
        .trim()
        .slice(0, maxLength);

export const normalizeMermaidContent = (value: Partial<MermaidContent>): MermaidContent => ({
    source: clampText(value.source, MERMAID_MAX_SOURCE_LENGTH),
    title: clampText(value.title, MERMAID_MAX_TITLE_LENGTH),
    caption: clampText(value.caption, MERMAID_MAX_CAPTION_LENGTH),
    description: clampText(value.description, MERMAID_MAX_DESCRIPTION_LENGTH),
});

export const validateMermaidSource = (rawSource: unknown): string | null => {
    const source = String(rawSource ?? '')
        .replace(/\r\n?/g, '\n')
        .trim();

    if (!source) return __('Enter a Mermaid diagram definition.', 'iarf-network');
    if (source.length > MERMAID_MAX_SOURCE_LENGTH) {
        return sprintf(
            /* translators: %s: maximum number of characters. */
            _n(
                'Diagram source must be %s character or fewer.',
                'Diagram source must be %s characters or fewer.',
                MERMAID_MAX_SOURCE_LENGTH,
                'iarf-network',
            ),
            MERMAID_MAX_SOURCE_LENGTH.toLocaleString(displayLocale()),
        );
    }
    if (/%%\s*\{[\s\S]*?\}%%/m.test(source)) {
        return sprintf(
            /* translators: %s: short name of the organisation. */
            __(
                'Mermaid init directives are not supported; %s controls diagram presentation and security.',
                'iarf-network',
            ),
            networkShortName(),
        );
    }

    const frontmatter = source.match(/^\s*---\s*\n([\s\S]*?)\n---\s*(?:\n|$)/);
    if (frontmatter && /(^|\n)\s*config\s*:/i.test(frontmatter[1])) {
        return sprintf(
            /* translators: %s: short name of the organisation. */
            __(
                'Mermaid frontmatter configuration is not supported; use the %s editorial diagram style.',
                'iarf-network',
            ),
            networkShortName(),
        );
    }

    return null;
};

const escapeHtml = (value: unknown) =>
    String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

export const serializeMermaidFigure = (value: Partial<MermaidContent>): string => {
    const content = normalizeMermaidContent(value);
    const title = content.title
        ? `<strong class="iarf-mermaid-title">${escapeHtml(content.title)}</strong>`
        : '';
    const caption = content.caption
        ? `<figcaption class="iarf-mermaid-caption">${escapeHtml(content.caption)}</figcaption>`
        : '';
    const description = content.description
        ? `<span class="iarf-mermaid-description">${escapeHtml(content.description)}</span>`
        : '';

    return [
        '<figure class="iarf-mermaid">',
        `<div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span>${title}</div>`,
        `<div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">${escapeHtml(content.source)}</code></pre></div>`,
        caption,
        description,
        '</figure>',
    ].join('');
};

export const readMermaidFigure = (figure: Element): MermaidContent =>
    normalizeMermaidContent({
        source: figure.querySelector('.iarf-mermaid-source code')?.textContent || '',
        title: figure.querySelector('.iarf-mermaid-title')?.textContent || '',
        caption: figure.querySelector('.iarf-mermaid-caption')?.textContent || '',
        description: figure.querySelector('.iarf-mermaid-description')?.textContent || '',
    });

export const defaultMermaidSource = `flowchart LR
    A[Starting point] --> B{Decision}
    B -->|Yes| C[Next step]
    B -->|No| D[Alternative]`;
