import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import '../../src/index.css';
import PersonalCalendar from '../../src/features/calendar/pages/PersonalCalendar';
import { mountFeedbackSystem } from '../../src/shared/feedback';

const queryClient = new QueryClient({
  defaultOptions: { queries: { retry: false } },
});

mountFeedbackSystem();

createRoot(document.getElementById('root')!).render(
  <div className="iarf-network min-h-screen bg-gray-50 py-8" data-iarf-app="network">
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <PersonalCalendar />
      </MemoryRouter>
    </QueryClientProvider>
  </div>,
);
