/* eslint-disable @eslint-react/dom-no-dangerously-set-innerhtml -- Synthetic, escaped production PHP card output from the local fixture. */
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, useLocation, Routes, Route, Outlet } from 'react-router';
import '../../src/shared/appearance/appearance.css';
import '../../src/index.css';
import '../../src/styles/network-shell-chrome.css';
import GroupPageSandbox from '../../src/features/groups/components/GroupPageSandbox';
import LikesSummary from '../../src/features/activity/components/LikesSummary';
import { MemberProfile } from '../../src/features/directory/components/member-tabs/MemberProfile';
import MemberView from '../../src/features/directory/pages/MemberView';
import AdminStats from '../../src/features/directory/pages/AdminStats';
import CourseList from '../../src/features/lms/pages/CourseCatalog';
import FeedView from '../../src/features/activity/pages/FeedView';
import MermaidRuntime from '../../src/shared/mermaid/MermaidRuntime';
import Button, { type IarfButtonVariant } from '../../src/shared/components/ui/Button';
import UserSearchModal from '../../src/shared/members/UserSearchModal';
import Avatar from '../../src/shared/components/Avatar';
import TextField from '../../src/shared/components/ui/TextField';
import Sidebar from '../../src/shared/components/Sidebar';
import ShellSidebar from '../../src/shared/components/ShellSidebar';
import { useSidebarCounts } from '../../src/shared/components/sidebar/useSidebarCounts';
import { useSidebarDrawer } from '../../src/shared/components/sidebar/useSidebarDrawer';
import { AppearanceProvider } from '../../src/shared/appearance/AppearanceContext';
import { RouteLoadingSessionProvider } from '../../src/shared/components/RouteLoadingSessionProvider';

// WordPress supplies this singleton in production; this fixture uses English only.
Object.assign(window, {
    wp: {
        i18n: {
            __: (text: string) => text,
            _x: (text: string) => text,
            _n: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            _nx: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            sprintf: (format: string, ...args: unknown[]) => {
                let index = 0;
                return format.replace(/%(?:(\d+)\$)?[sd]/g, (_match, position?: string) =>
                    String(position ? args[Number(position) - 1] : args[index++]),
                );
            },
        },
    },
});
const owner = document.getElementById('root')!;
const params = new URLSearchParams(location.search);
const variants: IarfButtonVariant[] = [
    'default',
    'primary',
    'soft',
    'ghost',
    'header',
    'selected',
    'liked',
    'warning',
    'danger',
];
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
client.setQueryData(['member', 'luke'], {
    id: 7,
    name: 'Alex Example',
    slug: 'luke',
    xprofile_groups: [],
    avatar_urls: {},
    entity_links: {},
});
function Harness() {
    const [sandboxDocument, setSandboxDocument] = useState('');
    useEffect(() => {
        if (!params.has('content')) return;
        const controller = new AbortController();
        void fetch('/group-page-appearance.html', { signal: controller.signal })
            .then((r) => r.text())
            .then(setSandboxDocument)
            .catch((error) => {
                if (error.name !== 'AbortError') throw error;
            });
        return () => controller.abort();
    }, []);
    const drawer = useSidebarDrawer();
    const [cards, setCards] = useState<Record<string, string>>({});
    const route = useLocation();
    const isShell = params.has('shell');
    const counts = useSidebarCounts({ messages: isShell, notifications: isShell });
    useEffect(() => {
        if (!params.has('library')) return;
        const controller = new AbortController();
        void fetch('/activity-cards.json', { signal: controller.signal })
            .then((r) => r.json())
            .then(setCards)
            .catch((error) => {
                if (error.name !== 'AbortError') throw error;
            });
        return () => controller.abort();
    }, []);
    return (
        <>
            {params.has('members') && <UserSearchModal onClose={() => {}} />}
            {params.has('members') && (
                <Avatar
                    userId={1}
                    alt="Synthetic member"
                    className="rounded-full ring-2 ring-[var(--iarf-appearance-elevated)]"
                />
            )}
            {params.has('sidebar') && (isShell ? <ShellSidebar drawer={drawer} counts={counts} /> : <Sidebar drawer={drawer} />)}
            <main
                style={{
                    padding: 24,
                    marginLeft: params.has('sidebar') ? 84 : 0,
                    background: 'var(--iarf-appearance-canvas)',
                    color: 'var(--iarf-appearance-text)',
                    minHeight: '100vh',
                }}
            >
                <nav aria-label="Fixture">
                    <button onClick={() => window.IARFAppearanceV1?.setPreference('light')}>
                        Light fixture
                    </button>{' '}
                    <button onClick={() => window.IARFAppearanceV1?.setPreference('dark')}>
                        Dark fixture
                    </button>{' '}
                    <button onClick={() => drawer.setIsOpen(true)}>Open sidebar</button>
                </nav>
                <output data-testid="route">{route.pathname}</output>
                {params.has('analytics') && <AdminStats />}
                {params.has('fullprofile') && (
                    <Routes>
                        <Route path="/network/members/:slug" element={<MemberView />} />
                    </Routes>
                )}
                {params.has('profile') && (
                    <Routes>
                        <Route
                            element={
                                <Outlet
                                    context={{
                                        member: {
                                            id: 1,
                                            name: 'Alex Example',
                                            slug: 'alex',
                                            xprofile_groups: [],
                                        },
                                        isEditing: false,
                                        setIsEditing: () => {},
                                        canEditProfile: false,
                                        isOwnProfile: false,
                                        isSiteAdmin: false,
                                    }}
                                />
                            }
                        >
                            <Route path="*" element={<MemberProfile />} />
                        </Route>
                    </Routes>
                )}
                {params.has('lms') && <CourseList />}
                {params.has('browse') && <FeedView tag="appearance-fixture" />}
                {params.has('content') && (
                    <section style={{ maxWidth: 760 }}>
                        <div className="prose">
                            <div className="tableWrapper">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Location</th>
                                            <th>Time</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>London</td>
                                            <td>13:00</td>
                                        </tr>
                                        <tr>
                                            <td>Tokyo</td>
                                            <td>21:00</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <LikesSummary
                            activityId={1}
                            count={1}
                            preview={[
                                {
                                    id: 1,
                                    name: 'Test member',
                                    avatar: 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="20" height="20"%3E%3Crect width="20" height="20" fill="gray"/%3E%3C/svg%3E',
                                },
                            ]}
                        />
                        <figure className="iarf-mermaid" data-iarf-mermaid-state="pending">
                            <div className="iarf-mermaid-header">
                                <span className="iarf-mermaid-title">Review</span>
                            </div>
                            <div className="iarf-mermaid-stage">
                                <pre className="iarf-mermaid-source">
                                    <code className="language-mermaid">
                                        {'flowchart LR\nA[Draft] --> B[Review]'}
                                    </code>
                                </pre>
                            </div>
                        </figure>
                        <MermaidRuntime />
                        {sandboxDocument && (
                            <GroupPageSandbox
                                title="Custom page preview"
                                document={sandboxDocument}
                            />
                        )}
                    </section>
                )}
                <h1>Shared controls</h1>
                <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap' }}>
                    {variants.map((variant) => (
                        <Button
                            key={variant}
                            variant={variant}
                            label={variant}
                            data-testid={variant}
                        />
                    ))}
                </div>
                <Button label="Count" count={3} />
                <Button label="Disabled" disabled />
                <label>
                    Search
                    <TextField placeholder="Search resources" icon="search" />
                </label>
                <section className="free-library-activity-wrapper" style={{ maxWidth: 720 }}>
                    {Object.entries(cards).map(([name, html]) => (
                        <div
                            key={name}
                            data-testid={name}
                            dangerouslySetInnerHTML={{ __html: html }}
                        />
                    ))}
                </section>
            </main>
        </>
    );
}
createRoot(owner).render(
    <AppearanceProvider owner={owner}>
        <QueryClientProvider client={client}>
            <MemoryRouter
                initialEntries={[
                    params.has('fullprofile') ? '/network/members/luke' : '/network/activity',
                ]}
            >
                <RouteLoadingSessionProvider>
                    <Harness />
                </RouteLoadingSessionProvider>
            </MemoryRouter>
        </QueryClientProvider>
    </AppearanceProvider>,
);
