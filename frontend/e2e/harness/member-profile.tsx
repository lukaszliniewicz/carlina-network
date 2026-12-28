import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { createMemoryRouter, Outlet, RouterProvider, useNavigate } from 'react-router';
import '../../src/index.css';
import '../../src/shared/appearance/appearance.css';
import { MemberProfile } from '../../src/features/directory/components/member-tabs/MemberProfile';
import MemberView from '../../src/features/directory/pages/MemberView';
import { RouteLoadingSessionProvider } from '../../src/shared/components/RouteLoadingSessionProvider';

const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
});

function HarnessShell() {
    const navigate = useNavigate();

    return (
        <main
            className="iarf-network iarf-member-frame min-h-screen bg-gray-50"
            data-iarf-app="network"
            data-iarf-appearance="v1"
            data-iarf-product="network"
        >
            <div className="p-2">
                <button
                    type="button"
                    onClick={() => navigate('/network/members/private-visitor')}
                    className="text-sm text-primary underline"
                >
                    Show private visitor profile
                </button>{' '}
                <button
                    type="button"
                    onClick={() => navigate('/network/members/maria')}
                    className="text-sm text-primary underline"
                >
                    Show a friend&apos;s profile
                </button>
            </div>
            <Outlet />
        </main>
    );
}

const router = createMemoryRouter(
    [
        {
            path: '/network',
            element: <HarnessShell />,
            children: [
                {
                    path: 'members/:slug',
                    element: <MemberView />,
                    children: [{ index: true, element: <MemberProfile /> }],
                },
            ],
        },
    ],
    { initialEntries: ['/network/members/luke'] },
);

createRoot(document.getElementById('root')!).render(
    <RouteLoadingSessionProvider>
        <QueryClientProvider client={queryClient}>
            <RouterProvider router={router} />
        </QueryClientProvider>
    </RouteLoadingSessionProvider>,
);
