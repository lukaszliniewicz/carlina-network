import { useState } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import '../../src/shared/appearance/appearance.css';
import '../../src/index.css';
import '../../src/styles/network-shell-chrome.css';
import Sidebar from '../../src/shared/components/Sidebar';
import ShellSidebar from '../../src/shared/components/ShellSidebar';
import { useSidebarCounts } from '../../src/shared/components/sidebar/useSidebarCounts';
import { useSidebarDrawer } from '../../src/shared/components/sidebar/useSidebarDrawer';
import { RouteLoadingSessionProvider } from '../../src/shared/components/RouteLoadingSessionProvider';
import { mountFeedbackSystem } from '../../src/shared/feedback';
import TranslationsPage from '../../src/features/translations/TranslationsPage';
import ActivityTranslationNotice from '../../src/features/activity/components/ActivityTranslationNotice';

// TR-32b: the Translations page and the reader's form, in the app's frame, against the
// provider's REST shapes that each spec routes. ?surface=shell shows the shell's sidebar,
// ?view=post a translated post with its notice (&suggestible=0 where the feed does not mark it
// suggestible), ?entry=<search> the page's starting view.
const params = new URLSearchParams(window.location.search);
const surface = params.get('surface');
const view = params.get('view');
const entry = params.get('entry') ?? '';
const suggestible = params.get('suggestible') !== '0';
const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

/** Where the app's router is, for the specs to read. */
function Where() {
    const location = useLocation();
    return (
        <output data-testid="location" hidden>
            {`${location.pathname}${location.search}`}
        </output>
    );
}

function Post() {
    const [showOriginal, setShowOriginal] = useState(false);
    return (
        <article
            className="max-w-2xl rounded-xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-surface)] p-5"
            data-testid="post"
        >
            <p lang={showOriginal ? 'en' : 'pl'}>
                {showOriginal
                    ? 'We met in Warsaw to talk about freedom of belief.'
                    : 'Spotkaliśmy się w Warszawie, aby rozmawiać o wolności przekonań.'}
            </p>
            <ActivityTranslationNotice
                showOriginal={showOriginal}
                onToggle={() => setShowOriginal((value) => !value)}
                activityId={12}
                language="pl"
                suggestible={suggestible}
            />
        </article>
    );
}

function Harness() {
    const drawer = useSidebarDrawer();
    const isShell = surface === 'shell';
    const counts = useSidebarCounts({ messages: isShell, notifications: isShell });
    return (
        <div
            className="iarf-network min-h-screen"
            data-iarf-app="network"
            data-iarf-appearance="v1"
            data-iarf-product="network"
        >
            {surface !== 'none' && (isShell ? <ShellSidebar drawer={drawer} counts={counts} /> : <Sidebar drawer={drawer} />)}
            <div className="content-area">
                <div
                    className="iarf-app-content relative w-full"
                    data-iarf-appearance="v1"
                    data-iarf-product="network"
                >
                    <div className="iarf-app-frame w-full max-w-[1400px] mx-auto px-2.5 sm:px-6 lg:px-8 py-3 sm:py-8">
                        <Routes>
                            <Route path="/network/translations" element={<TranslationsPage />} />
                            <Route path="/network/activity" element={<Post />} />
                        </Routes>
                    </div>
                </div>
            </div>
            <Where />
        </div>
    );
}

mountFeedbackSystem();
createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={queryClient}>
        <MemoryRouter
            initialEntries={[
                view === 'post' ? '/network/activity' : `/network/translations${entry}`,
            ]}
        >
            <RouteLoadingSessionProvider>
                <Harness />
            </RouteLoadingSessionProvider>
        </MemoryRouter>
    </QueryClientProvider>,
);
