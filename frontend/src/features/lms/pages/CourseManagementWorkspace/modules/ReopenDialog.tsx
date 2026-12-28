import { useId, useState } from 'react';
import Dialog from '@/shared/components/ui/Dialog';
import TextAreaField from '@/shared/components/ui/TextAreaField';
import TextField from '@/shared/components/ui/TextField';
import { __ } from '@/shared/i18n/wordpress';

export type ReopenValues = { reason: string; learnerNote: string; deadlineAt: string };

/**
 * Reopening takes an audit reason, a message the participant reads and an optional new deadline.
 * Without a deadline the reopened attempt has none.
 */
export default function ReopenDialog({
    onCancel,
    onConfirm,
}: {
    onCancel: () => void;
    onConfirm: (values: ReopenValues) => void;
}) {
    const baseId = useId();
    const [reason, setReason] = useState('');
    const [note, setNote] = useState('');
    const [deadline, setDeadline] = useState('');
    const [problem, setProblem] = useState('');
    const submit = () => {
        if (reason.trim().length < 3) {
            setProblem(__('Give an audit reason of at least three characters.', 'iarf-network'));
            return;
        }
        let deadlineAt = '';
        if (deadline) {
            const time = new Date(deadline).getTime();
            if (Number.isNaN(time) || time <= Date.now()) {
                setProblem(__('The new deadline must be a later date and time.', 'iarf-network'));
                return;
            }
            deadlineAt = new Date(time).toISOString();
        }
        onConfirm({ reason: reason.trim(), learnerNote: note.trim(), deadlineAt });
    };
    return (
        <Dialog
            title={__('Reopen this attempt?', 'iarf-network')}
            description={__(
                'The participant can work on the attempt again. A result it already has is withdrawn until it is finalised once more.',
                'iarf-network',
            )}
            onClose={onCancel}
            onSubmit={submit}
            submitLabel={__('Reopen attempt', 'iarf-network')}
        >
            <div className="space-y-4">
                {problem && (
                    <p
                        role="alert"
                        className="rounded-lg bg-red-50 px-3 py-2 text-sm font-bold text-red-700"
                    >
                        {problem}
                    </p>
                )}
                <div>
                    <label
                        htmlFor={`${baseId}-reason`}
                        className="mb-1 block text-xs font-bold text-gray-600"
                    >
                        {__('Audit reason', 'iarf-network')}
                    </label>
                    <TextField
                        id={`${baseId}-reason`}
                        data-autofocus
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                </div>
                <div>
                    <label
                        htmlFor={`${baseId}-note`}
                        className="mb-1 block text-xs font-bold text-gray-600"
                    >
                        {__('Message to the participant', 'iarf-network')}
                    </label>
                    <TextAreaField
                        id={`${baseId}-note`}
                        rows={4}
                        maxLength={4000}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                    />
                    <span className="mt-1 block text-xs text-gray-500">
                        {__(
                            'Optional. The participant reads it when the attempt reopens.',
                            'iarf-network',
                        )}
                    </span>
                </div>
                <div>
                    <label
                        htmlFor={`${baseId}-deadline`}
                        className="mb-1 block text-xs font-bold text-gray-600"
                    >
                        {__('New deadline', 'iarf-network')}
                    </label>
                    <TextField
                        id={`${baseId}-deadline`}
                        type="datetime-local"
                        value={deadline}
                        onChange={(event) => setDeadline(event.target.value)}
                    />
                    <span className="mt-1 block text-xs text-gray-500">
                        {__(
                            'Optional. Without one, the reopened attempt has no deadline.',
                            'iarf-network',
                        )}
                    </span>
                </div>
            </div>
        </Dialog>
    );
}
