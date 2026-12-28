import { useState } from 'react';
import SchedulingPollOptionsEditor from '@/features/polls/components/SchedulingPollOptionsEditor';
import { editorValues, savedOptions } from './meetingDraftPollValues';

export function MeetingDraftPollOptions({
    options,
    timezone,
    onChange,
    onTimezoneChange,
}: {
    options: string[];
    timezone: string;
    onChange: (options: string[]) => void;
    onTimezoneChange: (timezone: string) => void;
}) {
    const [draft, setDraft] = useState(() => editorValues(options));
    return (
        <SchedulingPollOptionsEditor
            draft={draft}
            timezone={timezone}
            onTimezoneChange={onTimezoneChange}
            showTimezone={false}
            requireTimes
            onChange={(next) => {
                setDraft(next);
                onChange(savedOptions(next));
            }}
        />
    );
}
