import { useId, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { sendReport, type ReportReason } from '@/api/reports';
import { Dialog, TextAreaField } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { REASONS, reasonLabel } from './reasons';
import type { ReportTarget } from './useReport';

const SHORTEST_NOTE = 3;

const TITLES: Record<ReportTarget['type'], () => string> = {
    post: () => __('Report this post', 'iarf-network'),
    reply: () => __('Report this reply', 'iarf-network'),
    message: () => __('Report this message', 'iarf-network'),
    member: () => __('Report this member', 'iarf-network'),
};

/** Who will read it, so that nobody has to guess before they write. */
const readers = ({ type, inGroup }: ReportTarget): string => {
    if (type === 'message')
        return __(
            'The administrators of this site receive a copy of this one message. The rest of the conversation stays private.',
            'iarf-network',
        );
    if (inGroup)
        return __(
            'The people who run this group and the administrators of this site can read your report. Only the administrators see that it came from you.',
            'iarf-network',
        );
    return __(
        'The administrators of this site can read your report and see that it came from you.',
        'iarf-network',
    );
};

export default function ReportDialog({
    target,
    onClose,
}: {
    target: ReportTarget;
    onClose: () => void;
}) {
    const baseId = useId();
    const [reason, setReason] = useState<ReportReason | ''>('');
    const [note, setNote] = useState('');
    const send = useMutation({
        mutationFn: (chosen: ReportReason) =>
            sendReport({
                kind: target.type === 'post' || target.type === 'reply' ? 'activity' : target.type,
                id: target.id,
                reason: chosen,
                note: note.trim(),
            }),
        onSuccess: () => {
            onClose();
            toast.success(__('Thank you. Your report has been sent.', 'iarf-network'));
        },
    });
    const noteNeeded = reason === 'other';
    const ready = reason !== '' && (!noteNeeded || note.trim().length >= SHORTEST_NOTE);

    return (
        <Dialog
            title={TITLES[target.type]()}
            description={readers(target)}
            onClose={() => {
                if (!send.isPending) onClose();
            }}
            onSubmit={() => {
                if (reason) send.mutate(reason);
            }}
            submitLabel={
                send.isPending ? __('Sending…', 'iarf-network') : __('Send report', 'iarf-network')
            }
            submitDisabled={!ready || send.isPending}
        >
            <div className="space-y-5">
                {send.isError && (
                    <p role="alert" className="m-0 text-sm font-semibold text-red-700">
                        {getApiErrorMessage(
                            send.error,
                            __('Your report could not be sent. Please try again.', 'iarf-network'),
                        )}
                    </p>
                )}
                <fieldset className="m-0 border-0 p-0">
                    <legend className="mb-2 text-sm font-medium text-gray-900">
                        {__('What is wrong?', 'iarf-network')}
                    </legend>
                    {REASONS.map((value, index) => (
                        <label
                            key={value}
                            className="flex min-h-11 items-center gap-3 text-base text-gray-900"
                        >
                            <input
                                type="radio"
                                name={`${baseId}-reason`}
                                value={value}
                                checked={reason === value}
                                data-autofocus={index === 0 ? true : undefined}
                                onChange={() => setReason(value)}
                                className="m-0 h-4 w-4 shrink-0 accent-primary"
                            />
                            <span>{reasonLabel(value)}</span>
                        </label>
                    ))}
                </fieldset>
                {reason === 'danger' && (
                    <p
                        role="status"
                        className="m-0 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950"
                    >
                        {__(
                            'If somebody is in danger right now, please call the emergency services first. Reports are not read around the clock.',
                            'iarf-network',
                        )}
                    </p>
                )}
                <div>
                    <label
                        htmlFor={`${baseId}-note`}
                        className="mb-1 block text-sm font-medium text-gray-900"
                    >
                        {noteNeeded
                            ? __('Please say what is wrong', 'iarf-network')
                            : __('Anything we should know (optional)', 'iarf-network')}
                    </label>
                    <TextAreaField
                        id={`${baseId}-note`}
                        rows={3}
                        maxLength={1000}
                        required={noteNeeded}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                    />
                </div>
            </div>
        </Dialog>
    );
}
