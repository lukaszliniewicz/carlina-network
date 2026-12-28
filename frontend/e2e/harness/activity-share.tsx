import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import '../../src/index.css';
import ShareModal from '../../src/features/activity/components/ShareModal';
import ActivityCardFactory from '../../src/shared/components/ActivityCardFactory';
import { getCourseActivity } from '../../src/api/lms';

const client = new QueryClient({
    defaultOptions: { queries: { retry: false, staleTime: Infinity }, mutations: { retry: false } },
});

function SharingHarness() {
    const [open, setOpen] = useState(true);
    const { data = [] } = useQuery({
        queryKey: ['course-activity', 12, 'course-12'],
        queryFn: () => getCourseActivity(12),
    });
    return (
        <main className="iarf-network min-h-screen p-6">
            <h1>Course discussion</h1>
            <button type="button" onClick={() => setOpen(true)}>Open share dialog</button>
            <section aria-label="Course feed">
                {data.map(activity => <ActivityCardFactory key={activity.id} activity={activity} />)}
            </section>
            {open && <ShareModal originalId={17} onClose={() => setOpen(false)} />}
        </main>
    );
}

createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={client}>
        <SharingHarness />
    </QueryClientProvider>,
);
