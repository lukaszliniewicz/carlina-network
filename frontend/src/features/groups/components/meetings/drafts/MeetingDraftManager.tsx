import { lazy, Suspense, useState } from 'react';
import type { Group } from '@/types';
import type { GroupMeeting, MeetingType } from '@/api/meetings';
import { __ } from '@/shared/i18n/wordpress';

const DraftList = lazy(() =>
    import('./MeetingDraftList').then((m) => ({ default: m.MeetingDraftList })),
);
const Editor = lazy(() =>
    import('../MeetingFormModal').then((m) => ({ default: m.MeetingFormModal })),
);

/** Manager-only preparation surface. Operational meeting lists keep their own lifecycle. */
export function MeetingDraftManager({
    group,
    types,
    openNew,
    after,
    onCloseNew,
    onPublished,
}: {
    group: Group;
    types: MeetingType[];
    openNew: boolean;
    /** The meeting the new one follows, when it was asked for from a meeting. */
    after?: GroupMeeting;
    onCloseNew: () => void;
    onPublished: (meetingId: number) => void;
}) {
    const [draftId, setDraftId] = useState<number>();
    const [refresh, setRefresh] = useState(0);
    const close = () => {
        setDraftId(undefined);
        setRefresh((v) => v + 1);
        onCloseNew();
    };
    return (
        <>
            <Suspense
                fallback={
                    <p className="text-sm text-gray-500">{__('Loading drafts…', 'iarf-network')}</p>
                }
            >
                <DraftList groupId={group.id} refresh={refresh} onOpen={(id) => setDraftId(id)} />
            </Suspense>
            {(openNew || draftId) && (
                <Suspense
                    fallback={<p role="status">{__('Loading meeting editor…', 'iarf-network')}</p>}
                >
                    <Editor
                        key={`${group.id}:${openNew ? 'new' : draftId}`}
                        group={group}
                        types={types}
                        draftId={openNew ? undefined : draftId}
                        after={openNew ? after : undefined}
                        onClose={close}
                        onPublished={onPublished}
                    />
                </Suspense>
            )}
        </>
    );
}
