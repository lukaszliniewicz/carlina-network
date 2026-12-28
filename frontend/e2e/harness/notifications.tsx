import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { createMemoryRouter, Outlet, RouterProvider, useLocation } from 'react-router';
import '../../src/index.css';
import '../../src/styles/network-shell-chrome.css';
import { MemberNotifications } from '../../src/features/directory/components/member-tabs/MemberNotifications';
import type { MemberOutletContext } from '../../src/features/directory/components/member-tabs/memberModels';
import NotificationsPanel from '../../src/shared/components/sidebar/NotificationsPanel';

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
const outletContext: MemberOutletContext = {
  member: { id: 7, name: 'Test Member', slug: 'luke' },
  isEditing: false, setIsEditing: () => undefined, canEditProfile: true,
  isOwnProfile: true, isSiteAdmin: false,
};

function Layout() {
  return (
    <main className="iarf-network notification-harness min-h-screen bg-gray-50 p-4 md:p-8" data-iarf-app="network">
      <div className="mx-auto grid max-w-[1200px] gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
        <section aria-label="Full notifications" className="min-w-0">
          <Outlet context={outletContext} />
        </section>
        <aside aria-label="Shell preview" className="min-w-0">
          <NotificationsPanel Link={({ to, ...link }) => <a {...link} href={to} />} go={() => undefined} onNavigate={() => undefined} />
        </aside>
      </div>
    </main>
  );
}

function Destination() {
  const location = useLocation();
  return <p>Opened {location.pathname}{location.search}</p>;
}

const router = createMemoryRouter([
  {
    path: '/network', element: <Layout />,
    children: [
      { path: 'members/luke/notifications', element: <MemberNotifications /> },
      { path: '*', element: <Destination /> },
    ],
  },
], { initialEntries: ['/network/members/luke/notifications'] });

createRoot(document.getElementById('root')!).render(
  <QueryClientProvider client={queryClient}><RouterProvider router={router} /></QueryClientProvider>,
);
