import { createElement } from 'react';
import type { ComponentProps } from 'react';
import { createRoot } from 'react-dom/client';
import FeedbackHost from './FeedbackHost';
import { AppearanceProvider } from '@/shared/appearance/AppearanceContext';
import type { LocaleContext } from '@/shared/appearance/boundary';
import { SilentErrorBoundary } from '@/shared/components/ErrorBoundaries';

type SettingsWithLocale = { localeContext?: LocaleContext };

export function mountFeedbackSystem() {
    if (typeof document === 'undefined') return;
    const id = 'iarf-feedback-root';
    let container = document.getElementById(id);
    if (container?.dataset.mounted === 'true') return;
    if (!container) {
        container = document.createElement('div');
        container.id = id;
        document.body.appendChild(container);
    }
    container.classList.add('iarf-app', 'iarf-app--network', 'iarf-network');
    container.setAttribute('data-iarf-app', 'network');
    container.setAttribute('data-iarf-product', 'network');
    // Toasts/dialogs are owned Network chrome: an explicit v1 boundary bound
    // to itself keeps them on the shared palette under neutral themes, while
    // Theme hosts propagate mode from the document. Focus trap/restore stays
    // in FeedbackHost; binding never remounts open toasts or dialogs.
    container.setAttribute('data-iarf-appearance', 'v1');
    container.dataset.mounted = 'true';
    const owner = container;
    const localeContext = (window as unknown as { IARF_Settings?: SettingsWithLocale })
        .IARF_Settings?.localeContext;
    createRoot(container).render(
        createElement(
            SilentErrorBoundary,
            null,
            createElement(
                AppearanceProvider,
                { owner, localeContext } as ComponentProps<typeof AppearanceProvider>,
                createElement(FeedbackHost),
            ),
        ),
    );
}
