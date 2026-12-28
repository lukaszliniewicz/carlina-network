import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Routes, Route, Outlet } from 'react-router';
import { QueryClient, QueryClientProvider, useQuery, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import api from '../../src/api';
import PostUpdateModal from '../../src/shared/components/PostUpdateModal';
import { UndoProvider } from '../../src/shared/context/UndoContext';
import { useUndo } from '../../src/shared/context/undoContextState';
import FeedbackHost from '../../src/shared/feedback/FeedbackHost';
import ScopedPortal from '../../src/shared/components/ScopedPortal';
import { MemberActivity } from '../../src/features/directory/components/member-tabs/MemberActivity';
import FocusReplyModal from '../../src/shared/components/FocusReplyModal';
import ActivityReplyForm from '../../src/features/activity/components/ActivityReplyForm';
import ActivityEditModal from '../../src/features/activity/components/ActivityEditModal';
import { buildActivityEditPayload, type ActivityEditFormValues } from '../../src/features/activity/utils/activityEditPayload';
import { postActivityReply } from '../../src/features/activity/utils/activityCreateRequest';
import { extractActivityVideos } from '../../src/shared/utils/activityVideo';
import MermaidRuntime from '../../src/shared/mermaid/MermaidRuntime';
import RichTextEditor from '../../src/shared/components/RichTextEditor';
import ComposerPrompt from '../../src/features/activity/components/ComposerPrompt';
import ActivityItem from '../../src/features/activity/components/ActivityItem';
import TaskBoardActivityCard from '../../src/shared/components/TaskBoardActivityCard';
import type { Activity, ActivityAttachment } from '../../src/types';

// WordPress supplies this singleton in production; this fixture stays English.
Object.assign(window, {
    wp: {
        i18n: {
            __: (text: string) => text,
            _x: (text: string) => text,
            _n: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            _nx: (single: string, plural: string, count: number) =>
                count === 1 ? single : plural,
            sprintf: (format: string, ...args: unknown[]) => {
                let next = 0;
                return format.replace(/%(?:(\d+)\$)?([%sdf])/g, (_match, position, type) => {
                    if (type === '%') return '%';
                    const value = args[position ? Number(position) - 1 : next++];
                    if (type === 'd') return String(Math.trunc(Number(value)) || 0);
                    if (type === 'f') return String(Number(value) || 0);
                    return String(value ?? '');
                });
            },
        },
    },
});

const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
const oldContent = '<p>Original video message</p><div class="aspect-video"><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></div><p>Keep this paragraph too.</p>';
const reply: Activity = { id: 402, user_id: 2, user_name: 'Another member', type: 'activity_comment', action: '', date: '2026-09-13T10:00:00Z', content: { rendered: '<p>A reply for moderation</p>' }, item_id: 401, secondary_item_id: 401 };
const root: Activity = { id: 401, user_id: 2, user_name: 'Another member', type: 'activity_update', action: '', date: '2026-09-13T10:00:00Z', content: { rendered: '<p>A discussion</p>' }, comments: [reply] };
function Editing() {
    const initial = extractActivityVideos(oldContent);
    const form = useForm<ActivityEditFormValues>({ defaultValues: { ...initial, topic: 'Video topic', tags: 'media' } });
    const [attachments, setAttachments] = useState<ActivityAttachment[]>([]);
    const [open, setOpen] = useState(true);
    return open && <ActivityEditModal item={{ ...root, content: { rendered: oldContent } }} editForm={form} onEdit={data => api.post('iarf/v1/activity/401', buildActivityEditPayload({ data, isAuthor: true, isComment: false, initialBody: initial, editAttachments: attachments, includePoll: false }))} setIsEditing={setOpen} isAuthor canAdmin editAttachments={attachments} setEditAttachments={setAttachments} removeAttachment={index => setAttachments(current => current.filter((_, i) => i !== index))} />;
}
function Composer({ group = false }: { group?: boolean }) {
    const [open, setOpen] = useState(false);
    const [type, setType] = useState('text');
    const { restoredDraft } = useUndo();
    const cache = useQueryClient();
    const { data: posts = [] } = useQuery<Activity[]>({ queryKey: ['activity', 'fixture'], queryFn: () => api.get('buddypress/v1/activity').then(response => response.data) });
    return <>
        {['text', 'image', 'video', 'link', 'poll'].map(kind => <button key={kind} onClick={() => { setType(kind); setOpen(true); }} className="m-2 rounded border p-3">Compose {kind}</button>)}
        <ComposerPrompt prompt="What's new?" recommendations onOpen={kind => { setType(kind); setOpen(true); }} />
        {(open || restoredDraft) && <PostUpdateModal onRestore={() => setOpen(true)} isOpen={open} groupContext={group ? { id: 9, name: 'Private test group', canManageLibrary: false } : undefined} type={type} showTopic themes={[{ slug: 'general', label: 'General' }]} onClose={() => setOpen(false)} onPost={async payload => { const response = await api.post('iarf/v1/activity', { ...payload, ...(group ? { component: 'groups', item_id: 9 } : {}) }); await cache.invalidateQueries({ queryKey: ['activity', 'fixture'] }); return response; }} />}
        <section aria-label="Discussion feed">{posts.map(post => <ActivityItem key={post.id} item={post} invalidationKey={['activity', 'fixture']} />)}</section>
    </>;
}
function Fixture() {
    const scenario = new URLSearchParams(window.location.search).get('scenario');
    return <QueryClientProvider client={client}><UndoProvider><BrowserRouter><main className="iarf-network mx-auto max-w-2xl p-4">
        {scenario === 'member-composer' ? <Routes><Route element={<Outlet context={{ member: { id: 1 }, isOwnProfile: true }} />}><Route path="*" element={<MemberActivity />} /></Route></Routes> : scenario === 'focus-composer' ? <FocusReplyModal isOpen onClose={() => {}} rootItem={root} replyingToItem={null} isSending={false} onReplySubmit={(request) => postActivityReply(api, request)} /> : scenario === 'reply-composer' ? <ActivityReplyForm rootItem={root} /> : scenario === 'bounded-editor' ? <div className="h-40 overflow-hidden"><RichTextEditor fillAvailableHeight /></div> : scenario === 'edit' ? <div className="relative mx-auto max-w-xl" style={{ transform: 'translateZ(0)' }}><Editing /></div> : scenario === 'replies' ? <ActivityItem item={root} invalidationKey={['activity']} /> : scenario === 'tasks' ? <TaskBoardActivityCard groupId={9} /> : <Composer group={scenario === 'group'} />}
        <MermaidRuntime /><ScopedPortal><FeedbackHost /></ScopedPortal>
    </main></BrowserRouter></UndoProvider></QueryClientProvider>;
}
createRoot(document.getElementById('root')!).render(<Fixture />);
