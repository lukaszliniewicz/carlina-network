import './shared/appearance/appearance.css';
import { AppearanceProvider } from './shared/appearance/AppearanceContext';
import { RootErrorBoundary, SilentErrorBoundary } from '@/shared/components/ErrorBoundaries';
import { createRoot } from 'react-dom/client';
import { Profiler, type ProfilerOnRenderCallback } from 'react';
import './index.css';
import './styles/network-shell-chrome.css';
import 'tippy.js/dist/tippy.css';
import App from './App';
import {
    normalizeRouteLoadingPathname,
    type RouteLoadingSeed,
    type RouteLoadingVariant,
} from '@/shared/components/routeLoadingContract';
import { mountFeedbackSystem } from '@/shared/feedback';
import MermaidRuntime from '@/shared/mermaid/MermaidRuntime';
import LocalTimeRuntime from '@/shared/time/LocalTimeRuntime';
import CodeBlockRuntime from '@/shared/components/CodeBlockRuntime';
import { installChunkRecovery } from '@/shared/utils/chunkRecovery';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import { installUnsavedWorkGuard } from '@/shared/unsaved/unsavedWork';

installChunkRecovery();
installUnsavedWorkGuard();

// Explicit local benchmark builds only. Normal production removes this branch.
declare const __IARF_REACT_PROFILING__: boolean;
type RenderSample = {
    id: string;
    phase: string;
    actualDuration: number;
    baseDuration: number;
    startTime: number;
    commitTime: number;
};
declare global {
    interface Window {
        __IARF_REACT_PROFILES__?: RenderSample[];
    }
}
const recordRender: ProfilerOnRenderCallback = (
    id,
    phase,
    actualDuration,
    baseDuration,
    startTime,
    commitTime,
) => {
    const samples = (window.__IARF_REACT_PROFILES__ ??= []);
    samples.push({ id, phase, actualDuration, baseDuration, startTime, commitTime });
    if (samples.length > 2000) samples.splice(0, samples.length - 2000);
};

const applyNetworkScope = (container: Element) => {
    container.classList.add('iarf-app', 'iarf-app--network', 'iarf-network');
    container.setAttribute('data-iarf-product', 'network');
    container.setAttribute('data-iarf-app', 'network');
    container.setAttribute('data-iarf-product-kind', 'react');
    // The app root is the owned v1 boundary. Without this static marker the
    // provider binding (and every descendant/portal bound to it) downgrades
    // to legacy-light at runtime, leaving route content light under OS dark.
    container.setAttribute('data-iarf-appearance', 'v1');

    if (document.body?.classList.contains('iarf-app-page')) {
        document.documentElement.classList.add('iarf-network-app-page-root');
    }
};

// A language-prefixed page routes under its prefix (see App.tsx), so the
// server skeleton's route id drops it too.
const ROUTER_BASENAME = ROUTE_PREFIX
    ? `/${ROUTE_PREFIX}`
    : String(window.IARF_Settings?.base_path || '/');

const mount = () => {
    mountFeedbackSystem();

    let mermaidRuntimeContainer = document.getElementById('iarf-mermaid-runtime');
    if (!mermaidRuntimeContainer) {
        mermaidRuntimeContainer = document.createElement('div');
        mermaidRuntimeContainer.id = 'iarf-mermaid-runtime';
        mermaidRuntimeContainer.className = 'iarf-network';
        mermaidRuntimeContainer.setAttribute('data-iarf-appearance', 'v1');
        mermaidRuntimeContainer.setAttribute('data-iarf-product', 'network');
        mermaidRuntimeContainer.style.display = 'contents';
        document.body.appendChild(mermaidRuntimeContainer);
        const runtimeOwner = mermaidRuntimeContainer;
        createRoot(mermaidRuntimeContainer).render(
            <SilentErrorBoundary>
                <AppearanceProvider
                    owner={runtimeOwner}
                    localeContext={window.IARF_Settings?.localeContext}
                >
                    <MermaidRuntime />
                    <LocalTimeRuntime />
                    <CodeBlockRuntime />
                </AppearanceProvider>
            </SilentErrorBoundary>,
        );
    }

    // 1. Mount Main App (if container exists)
    const appContainer =
        document.getElementById('iarf-network-app-root') ||
        document.querySelector<HTMLElement>('[data-iarf-mount="app"][data-iarf-app="network"]') ||
        // One release of backwards compatibility for a plugin package that
        // predates the named mount contract.
        document.getElementById('iarf-app');
    if (appContainer && !appContainer.hasAttribute('data-mounted')) {
        const serverSurface = appContainer.querySelector<HTMLElement>(
            '.iarf-app-loading, .iarf-ssr-preview',
        );
        const serverVariant = serverSurface?.classList.contains('iarf-ssr-preview')
            ? 'course'
            : serverSurface?.dataset.iarfLoadingVariant;
        const serverPulseTime = serverSurface
            ?.querySelector<HTMLElement>('.iarf-app-loading__block')
            ?.getAnimations?.()[0]?.currentTime;
        const serverLoadingStartedAt =
            typeof serverPulseTime === 'number' && Number.isFinite(serverPulseTime)
                ? Date.now() - serverPulseTime
                : undefined;

        const initialLoadingSeed: RouteLoadingSeed | undefined =
            serverVariant &&
            ['generic', 'profile', 'course', 'catalog', 'messages'].includes(serverVariant)
                ? {
                      routeId: normalizeRouteLoadingPathname(
                          window.location.pathname,
                          ROUTER_BASENAME,
                      ),
                      startedAt: serverLoadingStartedAt,
                      variant: serverVariant as RouteLoadingVariant,
                  }
                : undefined;

        applyNetworkScope(appContainer);
        appContainer.setAttribute('data-mounted', 'true');
        console.log('IARF App: Mounting App Mode');
        const root = createRoot(appContainer);
        // This intentionally is not hydration: PHP's SEO preview and skeleton
        // are only visual handoff markup. React leaves the server surface in
        // place until its first commit, whose immediate opaque fallback
        // replaces it atomically without forcing synchronous work.
        const app = <App initialLoadingSeed={initialLoadingSeed} />;
        root.render(
            <RootErrorBoundary>
                <AppearanceProvider
                    owner={appContainer}
                    localeContext={window.IARF_Settings?.localeContext}
                >
                    {__IARF_REACT_PROFILING__ ? (
                        <Profiler id="network-app" onRender={recordRender}>
                            {app}
                        </Profiler>
                    ) : (
                        app
                    )}
                </AppearanceProvider>
            </RootErrorBoundary>,
        );
    }

    // 2. Mount Feed Widgets (if any)
    const feedContainers = document.querySelectorAll<HTMLElement>('.iarf-feed-container');
    feedContainers.forEach((container) => {
        if (!container.hasAttribute('data-mounted')) {
            applyNetworkScope(container);
            container.setAttribute('data-mounted', 'true');
            const tag = container.getAttribute('data-tag');

            console.log('IARF App: Mounting Feed Widget', { tag });

            // Ensure visibility overrides
            container.style.display = 'block';
            container.style.width = '100%';
            container.style.minHeight = '200px';

            createRoot(container).render(
                <RootErrorBoundary>
                    <AppearanceProvider
                        owner={container}
                        localeContext={window.IARF_Settings?.localeContext}
                    >
                        <App initialMode="feed" initialTag={tag || undefined} />
                    </AppearanceProvider>
                </RootErrorBoundary>,
            );
        }
    });

    // 3. Mount Group Embeds (if any)
    const groupContainers = document.querySelectorAll<HTMLElement>('.iarf-group-embed');
    groupContainers.forEach((container) => {
        if (!container.hasAttribute('data-mounted')) {
            applyNetworkScope(container);
            container.setAttribute('data-mounted', 'true');
            const slug = container.getAttribute('data-slug');

            console.log('IARF App: Mounting Group Embed', { slug });

            createRoot(container).render(
                <RootErrorBoundary>
                    <AppearanceProvider
                        owner={container}
                        localeContext={window.IARF_Settings?.localeContext}
                    >
                        <App initialMode="group_embed" initialSlug={slug || undefined} />
                    </AppearanceProvider>
                </RootErrorBoundary>,
            );
        }
    });

    // 4. Mount Theme Embeds (if any)
    const themeContainers = document.querySelectorAll<HTMLElement>('.iarf-theme-embed');
    themeContainers.forEach((container) => {
        if (!container.hasAttribute('data-mounted')) {
            applyNetworkScope(container);
            container.setAttribute('data-mounted', 'true');
            const slug = container.getAttribute('data-slug');

            console.log('IARF App: Mounting Theme Embed', { slug });

            container.style.display = 'block';
            container.style.width = '100%';

            createRoot(container).render(
                <RootErrorBoundary>
                    <AppearanceProvider
                        owner={container}
                        localeContext={window.IARF_Settings?.localeContext}
                    >
                        <App initialMode="theme_embed" initialTheme={slug || undefined} />
                    </AppearanceProvider>
                </RootErrorBoundary>,
            );
        }
    });
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
