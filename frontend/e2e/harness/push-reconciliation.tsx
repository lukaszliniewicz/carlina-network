import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Outlet, Route, Routes } from 'react-router';
import { PushDevicesSection } from '../../src/features/directory/components/member-tabs/PushDevicesSection';
import '../../src/features/directory/components/member-tabs/settings.css';
import { createNetworkQueryClient } from '../../src/shared/query/createNetworkQueryClient';
import { usePushSubscription } from '../../src/shared/hooks/usePushSubscription';
import BrowserCapabilityNoticeDialog from '../../src/shared/components/BrowserCapabilityNoticeDialog';
import '../../src/index.css';

const queryClient = createNetworkQueryClient();

function Device({ name }: { name: string }) {
    const { isSubscribed, subscribeToPush, loading } = usePushSubscription();
    return (
        <section aria-label={name}>
            <p role="status">{isSubscribed ? 'Enabled' : 'Disabled'}</p>
            <button disabled={loading} onClick={() => void subscribeToPush()}>
                Enable push
            </button>
        </section>
    );
}

function Harness() {
    const [actor, setActor] = useState(window.IARF_Settings?.user_id ?? 0);
    return (
        <div className="iarf-network" data-iarf-app="network">
            <p>Account {actor}</p>
            <button
                onClick={() => {
                    if (window.IARF_Settings) window.IARF_Settings.user_id = 8;
                    setActor(8);
                }}
            >
                Switch account
            </button>
            <button
                onClick={() => {
                    if (window.IARF_Settings) window.IARF_Settings.user_id = 7;
                    setActor(7);
                }}
            >
                Restore account
            </button>
            <Device name="Sidebar consumer" />
            {new URLSearchParams(location.search).has('settings') ? (
                <MemoryRouter>
                    <Routes>
                        <Route
                            element={
                                <Outlet
                                    context={{
                                        member: { id: actor, email: 'fixture@example.test' },
                                        isOwnProfile: true,
                                    }}
                                />
                            }
                        >
                            <Route
                                index
                                element={
                                    <div className="iarf-notify">
                                        <PushDevicesSection />
                                    </div>
                                }
                            />
                        </Route>
                    </Routes>
                </MemoryRouter>
            ) : (
                <Device name="Settings consumer" />
            )}
            <BrowserCapabilityNoticeDialog />
        </div>
    );
}

createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={queryClient}>
        <Harness />
    </QueryClientProvider>,
);
