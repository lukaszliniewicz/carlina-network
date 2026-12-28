import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router';
import client from '../../src/api/client';
import CourseView from '../../src/features/lms/pages/CourseView';
import { RouteLoadingSessionProvider } from '../../src/shared/components/RouteLoadingSessionProvider';
import type { Course } from '../../src/types';
import '../../src/index.css';
import '../../src/shared/appearance/appearance.css';

const course: Course = {
    id: 101,
    slug: 'preview-series',
    title: 'Freedom of belief: a discussion series',
    description: '<p>A local preview of the anonymous visitor experience.</p>',
    type: 'series',
    status: 'published',
    instructor_id: 7,
    access_mode: 'enrollment',
    syllabus: [],
    course_materials: [],
    contributors: [],
    organisers: [],
    available_languages: [],
    source_language: 'en',
    resolved_language: 'en',
    content_revision: 1,
    capabilities: {
        can_view_content: false,
        can_manage_course: false,
        can_enroll: false,
        can_join_discussion: false,
        can_view_participants: false,
        can_manage_notifications: false,
    },
};
client.defaults.adapter = async (config) => {
    if (config.method !== 'get') throw new Error('Read-only LMS fixture');
    const data = config.url?.includes('/courses/by-slug/')
        ? course
        : config.url?.endsWith('/languages')
          ? []
          : config.url?.endsWith('/settings')
            ? {}
            : [];
    return { data, status: 200, statusText: 'OK', headers: {}, config };
};
const tab = new URLSearchParams(window.location.search).get('tab') || '';
createRoot(document.getElementById('root')!).render(
    <QueryClientProvider
        client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}
    >
        <MemoryRouter initialEntries={[`/network/courses/preview-series${tab ? `/${tab}` : ''}`]}>
            <RouteLoadingSessionProvider>
                <Routes>
                    <Route path="/network/courses/:id/:tab?" element={<CourseView />} />
                </Routes>
            </RouteLoadingSessionProvider>
        </MemoryRouter>
    </QueryClientProvider>,
);
