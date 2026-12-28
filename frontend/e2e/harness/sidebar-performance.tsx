import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import '../../src/index.css';
import '../../src/styles/network-shell-chrome.css';
import Sidebar from '../../src/shared/components/Sidebar';
import ShellSidebar from '../../src/shared/components/ShellSidebar';
import { useSidebarCounts } from '../../src/shared/components/sidebar/useSidebarCounts';
import { useSidebarDrawer } from '../../src/shared/components/sidebar/useSidebarDrawer';
import MembersList from '../../src/features/directory/pages/MembersList';
import GroupsList from '../../src/features/groups/pages/GroupsList';
import { RouteLoadingSessionProvider } from '../../src/shared/components/RouteLoadingSessionProvider';
import { mountFeedbackSystem } from '../../src/shared/feedback';

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
const shell = new URLSearchParams(window.location.search).get('surface') === 'shell';
const view = new URLSearchParams(window.location.search).get('view');

function Harness() {
  const drawer = useSidebarDrawer();
  const isShell = shell;
  const counts = useSidebarCounts({ messages: isShell, notifications: isShell });
  return (
    <div className="iarf-network min-h-screen bg-gray-50" data-iarf-app="network">
      {isShell ? <ShellSidebar drawer={drawer} counts={counts} /> : <Sidebar drawer={drawer} />}
      <main className="ml-20 p-6">
        <button onClick={() => drawer.setIsOpen(true)}>Open sidebar</button>
        <h1>Sidebar loading</h1>
        {view === 'members' && <MembersList />}
        {view === 'groups' && <GroupsList />}
      </main>
    </div>
  );
}

mountFeedbackSystem();
createRoot(document.getElementById('root')!).render(
  <QueryClientProvider client={queryClient}>
    <MemoryRouter initialEntries={['/network/activity']}>
      <RouteLoadingSessionProvider><Harness /></RouteLoadingSessionProvider>
    </MemoryRouter>
  </QueryClientProvider>,
);
