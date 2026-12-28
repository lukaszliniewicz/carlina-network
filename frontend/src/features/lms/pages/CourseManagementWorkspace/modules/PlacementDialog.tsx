import { useId, useState } from 'react';
import type { AssessmentPlacement } from '@/api';
import type { Course } from '@/types';
import Dialog from '@/shared/components/ui/Dialog';
import SelectField from '@/shared/components/ui/SelectField';
import TextField from '@/shared/components/ui/TextField';
import { __ } from '@/shared/i18n/wordpress';
import { fromLocalField, toLocalField } from './placementDates';

export type PlacementValues = Pick<
    AssessmentPlacement,
    'scope_type' | 'scope_id' | 'required' | 'completion_contribution'
> & { available_at: string | null; due_at: string | null };

const syllabusOptions = (course: Course) =>
    (course.syllabus || []).flatMap((item) => [
        { id: item.id, title: item.title, child: false },
        ...(item.occurrences || []).map((occurrence) => ({
            id: occurrence.id,
            title: `${item.title} — ${occurrence.title}`,
            child: true,
        })),
    ]);

const LABEL = 'mb-1 block text-xs font-bold text-gray-600';

/**
 * Where an activity appears in the course and when it is open. For a placement that exists, only what was changed
 * is handed on: a stored time carries seconds, which the fields would cut off.
 */
export default function PlacementDialog({
    course,
    placement,
    busy,
    problem,
    onClose,
    onSave,
}: {
    course: Course;
    /** The placement to change; without one, a new one is made. */
    placement?: AssessmentPlacement;
    busy: boolean;
    /** Why the last save was refused. */
    problem: string;
    onClose: () => void;
    onSave: (values: Partial<PlacementValues>) => void;
}) {
    const baseId = useId();
    const [scopeType, setScopeType] = useState(placement?.scope_type ?? 'course');
    const [scopeId, setScopeId] = useState(placement?.scope_id ?? 0);
    const [required, setRequired] = useState(placement?.required ?? true);
    const [contribution, setContribution] = useState(
        placement?.completion_contribution ?? 'passed',
    );
    const [opens, setOpens] = useState(() => toLocalField(placement?.available_at));
    const [due, setDue] = useState(() => toLocalField(placement?.due_at));
    const [missing, setMissing] = useState('');

    const submit = () => {
        if (scopeType !== 'course' && !scopeId) {
            setMissing(__('Choose the session it belongs to.', 'iarf-network'));
            return;
        }
        if (opens && due && new Date(due) <= new Date(opens)) {
            setMissing(__('The due date must be later than the opening date.', 'iarf-network'));
            return;
        }
        setMissing('');
        const values: PlacementValues = {
            scope_type: scopeType,
            scope_id: scopeType === 'course' ? 0 : scopeId,
            required,
            completion_contribution: contribution,
            available_at: fromLocalField(opens),
            due_at: fromLocalField(due),
        };
        if (!placement) {
            onSave(values);
            return;
        }
        const changed: Partial<PlacementValues> = {};
        if (values.scope_type !== placement.scope_type || values.scope_id !== placement.scope_id) {
            changed.scope_type = values.scope_type;
            changed.scope_id = values.scope_id;
        }
        if (required !== placement.required) changed.required = required;
        if (contribution !== placement.completion_contribution)
            changed.completion_contribution = contribution;
        if (opens !== toLocalField(placement.available_at))
            changed.available_at = values.available_at;
        if (due !== toLocalField(placement.due_at)) changed.due_at = values.due_at;
        if (Object.keys(changed).length) onSave(changed);
        else onClose();
    };

    const sessions = syllabusOptions(course).filter((option) =>
        scopeType === 'occurrence' ? option.child : !option.child,
    );
    const alert = missing || problem;
    return (
        <Dialog
            title={
                placement
                    ? __('Change where and when it appears', 'iarf-network')
                    : __('Where should this activity appear?', 'iarf-network')
            }
            description={
                placement
                    ? __(
                          'Learners see the change once the course is published, together with everything else that is still a draft.',
                          'iarf-network',
                      )
                    : __('Learners see it once the course is published.', 'iarf-network')
            }
            onClose={onClose}
            onSubmit={submit}
            submitLabel={
                busy ? __('Saving…', 'iarf-network') : __('Save placement', 'iarf-network')
            }
            submitDisabled={busy}
        >
            <div className="space-y-4">
                {alert && (
                    <p
                        role="alert"
                        className="rounded-lg bg-red-50 px-3 py-2 text-sm font-bold text-red-700"
                    >
                        {alert}
                    </p>
                )}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label htmlFor={`${baseId}-scope`} className={LABEL}>
                            {__('Place', 'iarf-network')}
                        </label>
                        <SelectField
                            id={`${baseId}-scope`}
                            value={scopeType}
                            onChange={(event) => {
                                setScopeType(
                                    event.target.value as AssessmentPlacement['scope_type'],
                                );
                                setScopeId(0);
                            }}
                        >
                            <option value="course">{__('Course level', 'iarf-network')}</option>
                            <option value="syllabus_item">{__('Session', 'iarf-network')}</option>
                            <option value="session_series">
                                {__('Session series', 'iarf-network')}
                            </option>
                            <option value="occurrence">{__('Occurrence', 'iarf-network')}</option>
                        </SelectField>
                    </div>
                    {scopeType !== 'course' && (
                        <div>
                            <label htmlFor={`${baseId}-session`} className={LABEL}>
                                {__('Session / occurrence', 'iarf-network')}
                            </label>
                            <SelectField
                                id={`${baseId}-session`}
                                value={scopeId}
                                onChange={(event) => setScopeId(Number(event.target.value))}
                            >
                                <option value={0}>{__('Choose…', 'iarf-network')}</option>
                                {sessions.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.title}
                                    </option>
                                ))}
                            </SelectField>
                        </div>
                    )}
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label htmlFor={`${baseId}-opens`} className={LABEL}>
                            {__('Opens', 'iarf-network')}
                        </label>
                        <TextField
                            id={`${baseId}-opens`}
                            type="datetime-local"
                            value={opens}
                            onChange={(event) => setOpens(event.target.value)}
                        />
                    </div>
                    <div>
                        <label htmlFor={`${baseId}-due`} className={LABEL}>
                            {__('Due', 'iarf-network')}
                        </label>
                        <TextField
                            id={`${baseId}-due`}
                            type="datetime-local"
                            value={due}
                            onChange={(event) => setDue(event.target.value)}
                        />
                    </div>
                    <p className="text-xs leading-5 text-gray-500 sm:col-span-2">
                        {__(
                            'In your own time zone. Leave a date empty for no limit. After the due date nobody can start, and work in progress is handed in as it stands.',
                            'iarf-network',
                        )}
                        {placement &&
                            ` ${__(
                                'A later date also applies to work in progress. Work the old date has already closed stays closed; reopen it from Grading.',
                                'iarf-network',
                            )}`}
                    </p>
                </div>
                <div>
                    <label htmlFor={`${baseId}-counts`} className={LABEL}>
                        {__('Counts towards completion when', 'iarf-network')}
                    </label>
                    <SelectField
                        id={`${baseId}-counts`}
                        value={contribution}
                        onChange={(event) =>
                            setContribution(
                                event.target
                                    .value as AssessmentPlacement['completion_contribution'],
                            )
                        }
                    >
                        <option value="none">{__('It does not count', 'iarf-network')}</option>
                        <option value="attempted">{__('Attempted', 'iarf-network')}</option>
                        <option value="passed">{__('Passed', 'iarf-network')}</option>
                        <option value="graded">{__('Graded', 'iarf-network')}</option>
                    </SelectField>
                </div>
                <label className="flex min-h-11 items-center gap-2 text-sm font-semibold text-gray-700">
                    <input
                        type="checkbox"
                        checked={required}
                        onChange={(event) => setRequired(event.target.checked)}
                    />
                    {__('Required activity', 'iarf-network')}
                </label>
            </div>
        </Dialog>
    );
}
