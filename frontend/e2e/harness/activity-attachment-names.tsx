import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import ActivityEditModal from '../../src/features/activity/components/ActivityEditModal';
import ActivityContent from '../../src/features/activity/components/ActivityContent';
import { buildActivityEditPayload, type ActivityEditFormValues } from '../../src/features/activity/utils/activityEditPayload';
import { mediaItemToActivityAttachment } from '../../src/shared/utils/activityAttachments';
import type { Activity } from '../../src/types';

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

const initial = mediaItemToActivityAttachment({ id: 42, source_url: '/protected-file', mime_type: 'application/pdf', filename: 'meeting-agenda.pdf', title: { rendered: 'a879b652-42a1-47ca-8009-a1dab776929a' } });
const base: Activity = { id: 1, user_id: 1, type: 'activity_update', action: '', content: '', date: '2026-09-20', iarf_attachments: [initial] };
function Harness() {
    const [item, setItem] = useState(base);
    const [attachments, setAttachments] = useState([initial]);
    const [editing, setEditing] = useState(true);
    const editForm = useForm<ActivityEditFormValues>({ defaultValues: { content: '' } });
    return <main className="iarf-network mx-auto max-w-2xl p-4">
        {editing ? <ActivityEditModal item={item} editForm={editForm} onEdit={data => {
            const payload = buildActivityEditPayload({ data, isAuthor: true, isComment: false, initialBody: { content: '', videoUrls: [] }, editAttachments: attachments, includePoll: false });
            setItem({ ...item, content: payload.content ?? item.content, iarf_attachments: payload.attachments });
            setEditing(false);
        }} setIsEditing={setEditing} isAuthor canAdmin={false} editAttachments={attachments} setEditAttachments={setAttachments}
            removeAttachment={index => setAttachments(current => current.filter((_, i) => i !== index))} /> : <>
            <ActivityContent item={item} isLibraryItem={false} isRichType={false} processedContentBlocks={[]} openLightbox={() => {}} imageStyle="standard" ROOT="/" />
            <button onClick={() => { setAttachments(item.iarf_attachments || []); setEditing(true); }}>Edit again</button>
        </>}
    </main>;
}
createRoot(document.getElementById('root')!).render(<QueryClientProvider client={new QueryClient()}><BrowserRouter><Harness /></BrowserRouter></QueryClientProvider>);
