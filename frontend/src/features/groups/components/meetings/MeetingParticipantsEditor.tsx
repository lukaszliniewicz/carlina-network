import { useState } from 'react';
import type { MeetingNotificationAudience } from '@/api/meetingDrafts';
import { __ } from '@/shared/i18n/wordpress';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { MeetingParticipantsField } from './MeetingParticipantsField';
export function MeetingParticipantsEditor({
    initialIds,
    initialAudience,
    busy,
    onSave,
    onCancel,
}: {
    initialIds: number[];
    initialAudience: MeetingNotificationAudience;
    busy: boolean;
    onSave: (value: { ids: number[]; audience: MeetingNotificationAudience }) => void;
    onCancel: () => void;
}) {
    const [ids, setIds] = useState(initialIds);
    const [audience, setAudience] = useState(initialAudience);
    const dirty =
        audience !== initialAudience || JSON.stringify(ids) !== JSON.stringify(initialIds);
    useUnsavedWork(dirty);
    return (
        <div className="space-y-4">
            <MeetingParticipantsField
                ids={ids}
                audience={audience}
                disabled={busy}
                onChange={(mode, next) => {
                    setAudience(mode);
                    setIds(next);
                }}
            />
            <div className="flex justify-end gap-3">
                <button
                    type="button"
                    disabled={busy}
                    onClick={onCancel}
                    className="px-4 py-2 rounded-lg border border-meeting-outline text-sm font-bold text-meeting-body"
                >
                    {__('Cancel', 'iarf-network')}
                </button>
                <button
                    type="button"
                    disabled={busy || (audience === 'selected' && !ids.length)}
                    onClick={() => onSave({ ids, audience })}
                    className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-bold disabled:opacity-50"
                >
                    {busy ? __('Saving…', 'iarf-network') : __('Save participants', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
