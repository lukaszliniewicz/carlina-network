import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { createMemoryRouter, Outlet, RouterProvider } from 'react-router';
import '../../src/index.css';
import MemberMeetings from '../../src/features/directory/components/member-tabs/MemberMeetings';
import type { MemberOutletContext } from '../../src/features/directory/components/member-tabs/memberModels';
import { mountFeedbackSystem } from '../../src/shared/feedback';

const queryClient = new QueryClient({
  defaultOptions: { queries: { retry: false } },
});

const outletContext: MemberOutletContext = {
  member: { id: 7, name: 'Meeting Owner', slug: 'luke' },
  isEditing: false,
  setIsEditing: () => undefined,
  canEditProfile: true,
  isOwnProfile: true,
  isSiteAdmin: false,
};

function HarnessLayout() {
  return (
    <main className="iarf-network min-h-screen bg-gray-50 py-8" data-iarf-app="network">
      <Outlet context={outletContext} />
    </main>
  );
}

const router = createMemoryRouter([
  {
    path: '/network/members/luke',
    element: <HarnessLayout />,
    children: [{ path: 'meetings', element: <MemberMeetings /> }],
  },
], { initialEntries: ['/network/members/luke/meetings'] });

mountFeedbackSystem();

createRoot(document.getElementById('root')!).render(
  <QueryClientProvider client={queryClient}>
    <RouterProvider router={router} />
  </QueryClientProvider>,
);
