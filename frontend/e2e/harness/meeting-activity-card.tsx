import React from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import ActivityCardFactory from '../../src/shared/components/ActivityCardFactory';
import type { Activity } from '../../src/types';

// The page supplies the wp.i18n stub before this module runs.
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

// A meeting post with one document of each source. The card builds its document
// list during render, so a crash here empties the whole feed in production.
const meetingPost = {
    id: 90,
    user_id: 7,
    type: 'new_group_meeting',
    component: 'groups',
    item_id: 12,
    date: '2026-11-20T10:00:00Z',
    content: '',
    meeting: {
        id: 5,
        title: 'Council meeting',
        group_slug: 'council',
        start_at: '2026-12-01T15:00:00Z',
        artifacts: [
            {
                id: 3,
                kind: 'agenda',
                title: '',
                file_name: '',
                provider: 'google',
                url: 'https://docs.example.org/agenda',
            },
            {
                id: 4,
                kind: 'minutes',
                title: 'Draft minutes',
                provider: 'local',
                download_url: '/files/minutes.pdf',
            },
        ],
    },
} as unknown as Activity;

createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={client}>
        <main className="iarf-network">
            <section aria-label="Feed">
                <ActivityCardFactory activity={meetingPost} />
            </section>
        </main>
    </QueryClientProvider>,
);
