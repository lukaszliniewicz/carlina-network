import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    finalizeGrade,
    saveGradeDraft,
    transitionGradingAttempt,
    type AssessmentArtifact,
    type AssessmentRubricCriterion,
} from '@/api';
import type { AssessmentEvaluationMode } from '@/api';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import Heading from '@/shared/components/ui/Heading';
import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { Notice } from '../components/WorkspacePrimitives';
import { formatDateTime } from '../components/workspaceFormatters';
import { manualTypes, type GradeDraft, type GradingAttempt } from './gradingTypes';
import { DraftNumberInput } from './DraftFields';
import ReopenDialog, { type ReopenValues } from './ReopenDialog';
import { useGradingDraft } from './useGradingDraft';
import { responseIsEmpty, responseText, statusClass, statusLabel } from './gradingFormatters';

/**
 * What the grader changed since the attempt was read. Points go only when they changed, and a
 * cleared mark goes as null, so the server unmarks the answer rather than keeping its old points.
 */
const gradeChanges = (grades: Record<string, GradeDraft>, saved: Record<string, GradeDraft>) =>
    Object.values(grades).flatMap((grade) => {
        const before = saved[grade.item_uuid];
        const pointsChanged = before?.manual_points !== grade.manual_points;
        if (before && !pointsChanged && before.feedback === grade.feedback) return [];
        return [
            {
                item_uuid: grade.item_uuid,
                feedback: grade.feedback,
                ...(pointsChanged ? { manual_points: grade.manual_points } : {}),
            },
        ];
    });

/** Work that was handed in can be given back at any point, also before anyone has marked it. */
const REOPENABLE = ['submitted', 'needs_grading', 'graded', 'auto_graded', 'returned'];

export default function GradingAttemptEditor({
    courseId,
    source,
    onDirtyChange,
    onBusyChange,
}: {
    courseId: number;
    source: GradingAttempt;
    onDirtyChange: (dirty: boolean) => void;
    onBusyChange: (busy: boolean) => void;
}) {
    const client = useQueryClient();
    const editor = useGradingDraft(source);
    const attempt = editor.attempt;
    const { grades, rubricScores, passDecision } = editor.values;
    const { setGrades, setRubricScores, setPassDecision } = editor;
    const baseId = useId();
    const [busy, setBusy] = useState(false);
    const [reopening, setReopening] = useState<{
        attemptId: number;
        expectedRevision: number;
    } | null>(null);
    const pendingRef = useRef(false);
    const aliveRef = useRef(true);
    useEffect(() => {
        onDirtyChange(editor.dirty);
        return () => onDirtyChange(false);
    }, [editor.dirty, onDirtyChange]);
    useEffect(() => {
        aliveRef.current = true;
        return () => {
            aliveRef.current = false;
            onBusyChange(false);
        };
    }, [onBusyChange]);
    const begin = () => {
        if (pendingRef.current || editor.stale) return false;
        pendingRef.current = true;
        setBusy(true);
        onBusyChange(true);
        return true;
    };
    const finish = () => {
        pendingRef.current = false;
        if (aliveRef.current) {
            setBusy(false);
            onBusyChange(false);
        }
    };
    const invalidate = () => {
        void client.invalidateQueries({ queryKey: ['lms-grading-queue', courseId] });
        void client.invalidateQueries({ queryKey: ['lms-learning-summary', courseId] });
        void client.invalidateQueries({ queryKey: ['lms-learning-participants', courseId] });
    };
    const acknowledge = (saved: GradingAttempt, preserveDecision = false) => {
        const key = ['lms-grading-attempt', courseId, saved.id];
        const cached = client.getQueryData<GradingAttempt>(key);
        if (!cached || Number(cached.attempt_revision) <= Number(saved.attempt_revision))
            client.setQueryData(key, saved);
        if (aliveRef.current) editor.acknowledge(saved, preserveDecision);
    };
    const capture = () => {
        const passFail =
            (attempt.attempt_snapshot.assessment.evaluation_mode || 'graded') === 'pass_fail';
        const needsDecision =
            passFail &&
            attempt.attempt_snapshot.assessment.items.some((item) =>
                manualTypes.includes(item.item_type),
            );
        return {
            attemptId: attempt.id,
            expectedRevision: editor.expectedRevision,
            needsDecision,
            passDecision,
            payload: {
                expected_attempt_revision: editor.expectedRevision,
                responses: passFail
                    ? Object.values(grades).map((grade) => ({ ...grade, manual_points: 0 }))
                    : gradeChanges(grades, editor.baseline.grades),
                ...(!passFail ? { rubric_scores: Object.values(rubricScores) } : {}),
                reason: 'Grading draft saved in course management workspace',
            },
        };
    };
    type Command = ReturnType<typeof capture>;
    const failed = async (error: unknown, fallback: string, attemptId: number) => {
        if (aliveRef.current) toast.error(getApiErrorMessage(error, fallback));
        // Failure can follow a committed private draft or a post-commit callback.
        // Observe authoritative state without replacing dirty intent or its baseline.
        await client.invalidateQueries({ queryKey: ['lms-grading-attempt', courseId, attemptId] });
        invalidate();
    };
    const saveMutation = useMutation({
        mutationFn: (command: Command): Promise<GradingAttempt> =>
            saveGradeDraft(courseId, command.attemptId, command.payload),
        onSuccess: (saved) => {
            acknowledge(saved, true);
            invalidate();
            if (aliveRef.current)
                toast.success(
                    __(
                        'Grading draft saved privately. Finalise it when the review is complete.',
                        'iarf-network',
                    ),
                );
        },
        onError: (error, command) =>
            failed(error, __('The grade could not be saved.', 'iarf-network'), command.attemptId),
        onSettled: finish,
    });
    const finalizeMutation = useMutation({
        mutationFn: async (command: Command): Promise<GradingAttempt> => {
            const draft = (await saveGradeDraft(
                courseId,
                command.attemptId,
                command.payload,
            )) as GradingAttempt;
            // This first write has committed even if finalization subsequently fails.
            acknowledge(draft, true);
            return finalizeGrade(
                courseId,
                draft.id,
                draft.attempt_revision,
                'Result finalised in course management workspace',
                command.needsDecision ? Boolean(command.passDecision) : undefined,
            );
        },
        onSuccess: (saved) => {
            acknowledge(saved);
            invalidate();
            if (aliveRef.current)
                toast.success(
                    __(
                        'Result finalised. The participant can see it now; return it to share your written feedback.',
                        'iarf-network',
                    ),
                );
        },
        onError: (error, command) =>
            failed(
                error,
                __('The grade could not be finalised.', 'iarf-network'),
                command.attemptId,
            ),
        onSettled: finish,
    });
    type Transition = 'return' | 'reopen' | 'void';
    const transitionMutation = useMutation({
        mutationFn: (command: {
            attemptId: number;
            expectedRevision: number;
            transition: Transition;
            transitionReason: string;
            learnerNote?: string;
            deadlineAt?: string;
        }): Promise<GradingAttempt> =>
            transitionGradingAttempt(courseId, command.attemptId, command.transition, {
                expected_attempt_revision: command.expectedRevision,
                reason: command.transitionReason,
                ...(command.learnerNote ? { learner_note: command.learnerNote } : {}),
                ...(command.deadlineAt ? { deadline_at: command.deadlineAt } : {}),
            }),
        onSuccess: (saved) => {
            acknowledge(saved);
            invalidate();
            if (aliveRef.current)
                toast.success(
                    sprintf(
                        __('Attempt is now %s.', 'iarf-network'),
                        saved.status.replaceAll('_', ' '),
                    ),
                );
        },
        onError: (error, command) =>
            failed(
                error,
                __('The grading transition could not be completed.', 'iarf-network'),
                command.attemptId,
            ),
        onSettled: finish,
    });
    const runSave = async () => {
        if (
            attempt.status === 'graded' &&
            !(await confirmDialog({
                title: __('Save draft and withdraw the result?', 'iarf-network'),
                message: __(
                    'The participant can see this result now. Saving a draft withdraws the result until you finalise again.',
                    'iarf-network',
                ),
                confirmLabel: __('Save draft', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        if (begin()) saveMutation.mutate(capture());
    };
    const runFinalize = () => {
        const command = capture();
        if (command.needsDecision && command.passDecision === null) {
            toast.warning(__('Choose Pass or Not passed before finalising.', 'iarf-network'));
            return;
        }
        if (begin()) finalizeMutation.mutate(command);
    };
    const runTransition = async (transition: Transition) => {
        if (editor.dirty || !begin()) return;
        if (transition === 'reopen') {
            setReopening({ attemptId: attempt.id, expectedRevision: editor.expectedRevision });
            return;
        }
        const captured = {
            attemptId: attempt.id,
            expectedRevision: editor.expectedRevision,
            transition,
        };
        const required = transition === 'void';
        try {
            const reason = await promptDialog({
                title:
                    transition === 'void'
                        ? __('Void this attempt?', 'iarf-network')
                        : __('Return grade to participant', 'iarf-network'),
                message:
                    transition === 'void'
                        ? __('Enter an audit reason of at least three characters.', 'iarf-network')
                        : __(
                              'The participant reads this message with the returned result. Leave it empty to return the grade without one.',
                              'iarf-network',
                          ),
                inputLabel:
                    transition === 'void'
                        ? __('Audit reason', 'iarf-network')
                        : __('Message to the participant', 'iarf-network'),
                placeholder:
                    transition === 'void'
                        ? __('Why is this status changing?', 'iarf-network')
                        : __('Optional message', 'iarf-network'),
                confirmLabel:
                    transition === 'void'
                        ? __('Void attempt', 'iarf-network')
                        : __('Return grade', 'iarf-network'),
                required,
                multiline: true,
                tone: transition === 'void' ? 'danger' : 'default',
            });
            if (reason === null || !aliveRef.current) {
                finish();
                return;
            }
            if (required && reason.trim().length < 3) {
                toast.warning(
                    __(
                        'Please provide an audit reason of at least three characters.',
                        'iarf-network',
                    ),
                );
                finish();
                return;
            }
            transitionMutation.mutate(
                transition === 'return'
                    ? {
                          ...captured,
                          transitionReason: 'Grade returned in course management workspace',
                          learnerNote: reason.trim(),
                      }
                    : { ...captured, transitionReason: reason.trim() },
            );
        } catch (error) {
            finish();
            if (aliveRef.current)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('The grading transition could not be prepared.', 'iarf-network'),
                    ),
                );
        }
    };
    const confirmReopen = ({ reason, learnerNote, deadlineAt }: ReopenValues) => {
        const pending = reopening;
        setReopening(null);
        if (!pending) {
            finish();
            return;
        }
        transitionMutation.mutate({
            ...pending,
            transition: 'reopen',
            transitionReason: reason,
            learnerNote,
            deadlineAt,
        });
    };
    const cancelReopen = () => {
        setReopening(null);
        finish();
    };
    const items = attempt?.attempt_snapshot.assessment.items || [];
    const evaluationMode: AssessmentEvaluationMode =
        attempt?.attempt_snapshot.assessment.evaluation_mode || 'graded';
    const passFail = evaluationMode === 'pass_fail';
    const manualPassFail = passFail && items.some((item) => manualTypes.includes(item.item_type));
    const rubricByItem = useMemo(() => {
        const grouped = new Map<string, AssessmentRubricCriterion[]>();
        (attempt?.attempt_snapshot.rubric || []).forEach((criterion) =>
            grouped.set(criterion.item_uuid, [
                ...(grouped.get(criterion.item_uuid) || []),
                criterion,
            ]),
        );
        return grouped;
    }, [attempt]);
    const responses = useMemo(
        () => new Map((attempt?.responses || []).map((response) => [response.item_uuid, response])),
        [attempt],
    );
    const artifactsByItem = useMemo(() => {
        const grouped = new Map<string, AssessmentArtifact[]>();
        (attempt?.artifacts || []).forEach((artifact) =>
            grouped.set(artifact.item_uuid, [...(grouped.get(artifact.item_uuid) || []), artifact]),
        );
        return grouped;
    }, [attempt]);
    const proposedPoints = items.reduce((sum, item) => {
        const response = responses.get(String(item.item_uuid));
        const criteria = rubricByItem.get(String(item.item_uuid)) || [];
        const manualPoints = criteria.length
            ? criteria.reduce(
                  (rubricSum, criterion) =>
                      rubricSum + Number(rubricScores[criterion.criterion_uuid]?.points || 0),
                  0,
              )
            : Number(grades[String(item.item_uuid)]?.manual_points || 0);
        return sum + Number(response?.auto_points || 0) + manualPoints;
    }, 0);

    const pointsFieldId = (uuid: string) => `${baseId}-points-${uuid}`;
    // Finalising needs points for every written or file answer that has content, as the server checks it.
    const unmarked: { uuid: string; number: number }[] = passFail
        ? []
        : items.flatMap((item, index) => {
              const uuid = String(item.item_uuid || '');
              const response = responses.get(uuid);
              if (!manualTypes.includes(item.item_type) || !response) return [];
              if (responseIsEmpty(response.response)) return [];
              const criteria = rubricByItem.get(uuid) || [];
              const missing = criteria.length
                  ? criteria.some((criterion) => !rubricScores[criterion.criterion_uuid])
                  : grades[uuid]?.manual_points == null;
              return missing ? [{ uuid, number: index + 1 }] : [];
          });

    return (
        <fieldset disabled={busy} className="min-w-0 space-y-4 border-0 p-0">
            <p role="status" className="text-sm text-gray-600">
                {editor.dirty
                    ? __('Unsaved grading changes', 'iarf-network')
                    : __('Grading is up to date', 'iarf-network')}
            </p>
            {editor.stale && (
                <Notice
                    tone="amber"
                    title={__('This attempt changed while you were editing.', 'iarf-network')}
                >
                    <p>
                        {__(
                            'Your feedback and decision are preserved. Load the latest attempt before saving.',
                            'iarf-network',
                        )}
                    </p>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={editor.reloadLatest}
                        className="mt-3 rounded-lg border border-amber-300 bg-white px-3 py-2 font-bold"
                    >
                        {__('Discard edits and load latest attempt', 'iarf-network')}
                    </button>
                </Notice>
            )}
            {unmarked.length > 0 && (
                <Notice
                    tone="amber"
                    title={__(
                        'Some questions still need points before you finalise.',
                        'iarf-network',
                    )}
                >
                    <p>
                        {__(
                            'An answer without points is not counted as zero. Choose a question to enter its points.',
                            'iarf-network',
                        )}
                    </p>
                    <div className="mt-3 flex flex-wrap gap-2">
                        {unmarked.map((question) => (
                            <button
                                key={question.uuid}
                                type="button"
                                onClick={() =>
                                    document.getElementById(pointsFieldId(question.uuid))?.focus()
                                }
                                className="rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm font-bold"
                            >
                                {sprintf(__('Question %d', 'iarf-network'), question.number)}
                            </button>
                        ))}
                    </div>
                </Notice>
            )}
            {editor.dirty && ['graded', 'auto_graded', 'returned'].includes(attempt.status) && (
                <p className="text-sm text-gray-600">
                    {__(
                        'Save or finalise your changes before returning, reopening or voiding this attempt.',
                        'iarf-network',
                    )}
                </p>
            )}

            <header className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p className="text-xs font-bold uppercase tracking-wide text-primary">
                            {sprintf(
                                /* translators: 1: the kind of assessment, such as quiz or assignment, 2: the number of the attempt. */
                                __('%1$s · attempt %2$s', 'iarf-network'),
                                attempt.attempt_snapshot.assessment.assessment_type,
                                attempt.attempt_number,
                            )}
                        </p>
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            className="mt-1 text-xl font-bold text-gray-950"
                        >
                            {attempt.attempt_snapshot.assessment.title}
                        </Heading>
                        <p className="mt-1 text-sm text-gray-500">
                            {sprintf(
                                /* translators: 1: the name of the participant, 2: the date and time the work was submitted. */
                                __('%1$s · submitted %2$s', 'iarf-network'),
                                attempt.participant.display_name,
                                formatDateTime(attempt.submitted_at),
                            )}
                        </p>
                    </div>
                    <div className="text-right">
                        <span
                            className={`rounded-full px-3 py-1 text-xs font-bold uppercase ${statusClass(attempt.status)}`}
                        >
                            {statusLabel(attempt.status)}
                        </span>
                        <p className="mt-2 text-sm font-bold text-gray-950">
                            {passFail
                                ? __('Simple pass/fail review', 'iarf-network')
                                : `${proposedPoints} / ${attempt.points_possible}`}
                        </p>
                    </div>
                </div>
            </header>

            {items.map((item, index) => {
                const uuid = String(item.item_uuid || '');
                const response = responses.get(uuid);
                const files = artifactsByItem.get(uuid) || [];
                const draft = grades[uuid] || {
                    item_uuid: uuid,
                    manual_points: null,
                    feedback: '',
                };
                const criteria = rubricByItem.get(uuid) || [];
                const manualItem = manualTypes.includes(item.item_type);
                return (
                    <section
                        key={uuid || `${item.item_type}-${item.prompt}`}
                        className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                    >
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                    {sprintf(
                                        /* translators: 1: the number of the question, 2: the type of question, such as short answer. */
                                        __('Question %1$d · %2$s', 'iarf-network'),
                                        index + 1,
                                        item.item_type.replaceAll('_', ' '),
                                    )}
                                </p>
                                <SafeHtml
                                    className="prose mt-2 max-w-none text-gray-900"
                                    html={item.prompt}
                                />
                            </div>
                            {!passFail && (
                                <span className="rounded-full bg-gray-100 px-3 py-1 text-xs font-bold text-gray-600">
                                    {sprintf(
                                        /* translators: %s: the points a question is worth. */
                                        _n(
                                            '%s point',
                                            '%s points',
                                            Number(item.points),
                                            'iarf-network',
                                        ),
                                        item.points ?? 0,
                                    )}
                                </span>
                            )}
                        </div>
                        <div className="mt-4 rounded-xl bg-gray-50 p-4">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                {__('Participant response', 'iarf-network')}
                            </p>
                            <div className="mt-2 whitespace-pre-wrap text-sm leading-6 text-gray-800">
                                {responseText(response?.response, item)}
                            </div>
                        </div>
                        {!!files.length && (
                            <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {files.map((file) => (
                                    <a
                                        key={file.id}
                                        href={file.download_url || '#'}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="flex items-center gap-3 rounded-xl border border-gray-200 p-3 no-underline hover:border-blue-300"
                                    >
                                        <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-blue-50 text-primary">
                                            <Icon name="paperclip" />
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-sm font-bold text-gray-800">
                                                {file.filename}
                                            </span>
                                            <span className="text-xs text-gray-500">
                                                {sprintf(
                                                    /* translators: 1: the size of the file in kilobytes, 2: the result of the virus scan. */
                                                    __('%1$s KB · %2$s', 'iarf-network'),
                                                    Math.ceil(file.bytes / 1024),
                                                    file.scan_status,
                                                )}
                                            </span>
                                        </span>
                                        <Icon name="download" className="text-gray-400" />
                                    </a>
                                ))}
                            </div>
                        )}
                        {!passFail && !!criteria.length && (
                            <div className="mt-4 space-y-3 rounded-xl border border-blue-100 bg-blue-50/50 p-4">
                                <p className="text-[11px] font-bold uppercase tracking-wider text-primary">
                                    {(() => {
                                        const total = criteria.reduce(
                                            (sum, criterion) => sum + Number(criterion.points),
                                            0,
                                        );
                                        return sprintf(
                                            /* translators: %s: the points the rubric is worth in total. */
                                            _n(
                                                'Rubric · %s point',
                                                'Rubric · %s points',
                                                total,
                                                'iarf-network',
                                            ),
                                            total,
                                        );
                                    })()}
                                </p>
                                {criteria.map((criterion) => {
                                    const selected = rubricScores[criterion.criterion_uuid];
                                    return (
                                        <div
                                            key={criterion.criterion_uuid}
                                            className="rounded-xl bg-white p-3 shadow-sm"
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <div>
                                                    <p className="text-sm font-bold text-gray-900">
                                                        {criterion.label}
                                                    </p>
                                                    {criterion.description && (
                                                        <SafeHtml
                                                            className="prose prose-sm mt-1 max-w-none text-gray-500"
                                                            html={criterion.description}
                                                        />
                                                    )}
                                                </div>
                                                <span className="text-xs font-bold text-gray-500">
                                                    /{criterion.points}
                                                </span>
                                            </div>
                                            <div
                                                className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3"
                                                role="radiogroup"
                                                aria-label={criterion.label}
                                            >
                                                {criterion.levels.map((level) => {
                                                    const checked =
                                                        selected?.level_uuid === level.level_uuid;
                                                    return (
                                                        <button
                                                            key={level.level_uuid}
                                                            type="button"
                                                            role="radio"
                                                            aria-checked={checked}
                                                            onClick={() =>
                                                                setRubricScores((current) => ({
                                                                    ...current,
                                                                    [criterion.criterion_uuid]: {
                                                                        item_uuid: uuid,
                                                                        criterion_uuid:
                                                                            criterion.criterion_uuid,
                                                                        level_uuid:
                                                                            level.level_uuid,
                                                                        points: Number(
                                                                            level.points,
                                                                        ),
                                                                        feedback:
                                                                            current[
                                                                                criterion
                                                                                    .criterion_uuid
                                                                            ]?.feedback || '',
                                                                    },
                                                                }))
                                                            }
                                                            className={`rounded-lg border p-3 text-left ${checked ? 'border-primary bg-blue-50 ring-1 ring-primary' : 'border-gray-200 hover:border-blue-300'}`}
                                                        >
                                                            <span className="flex justify-between gap-2 text-xs font-bold text-gray-800">
                                                                <span>{level.label}</span>
                                                                <span>{level.points}</span>
                                                            </span>
                                                            {level.description && (
                                                                <span className="mt-1 block text-xs leading-4 text-gray-500">
                                                                    {level.description.replace(
                                                                        /<[^>]*>/g,
                                                                        '',
                                                                    )}
                                                                </span>
                                                            )}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                            <label className="mt-3 block text-xs font-bold text-gray-600">
                                                {__('Criterion feedback', 'iarf-network')}
                                                <textarea
                                                    rows={2}
                                                    disabled={!selected?.level_uuid}
                                                    value={selected?.feedback || ''}
                                                    onChange={(event) =>
                                                        setRubricScores((current) => ({
                                                            ...current,
                                                            [criterion.criterion_uuid]: {
                                                                item_uuid: uuid,
                                                                criterion_uuid:
                                                                    criterion.criterion_uuid,
                                                                level_uuid:
                                                                    current[
                                                                        criterion.criterion_uuid
                                                                    ]?.level_uuid || '',
                                                                points: Number(
                                                                    current[
                                                                        criterion.criterion_uuid
                                                                    ]?.points || 0,
                                                                ),
                                                                feedback: event.target.value,
                                                            },
                                                        }))
                                                    }
                                                    className="mt-1 w-full rounded-lg border border-gray-300 p-2 font-normal disabled:bg-gray-100"
                                                    placeholder={
                                                        selected?.level_uuid
                                                            ? __(
                                                                  'Optional criterion-specific feedback…',
                                                                  'iarf-network',
                                                              )
                                                            : __(
                                                                  'Select a level first',
                                                                  'iarf-network',
                                                              )
                                                    }
                                                />
                                            </label>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                        <div
                            className={`mt-4 grid gap-3 ${passFail ? '' : 'sm:grid-cols-[160px_minmax(0,1fr)]'}`}
                        >
                            {!passFail && (
                                <label className="text-xs font-bold text-gray-600">
                                    {criteria.length
                                        ? __('Rubric points', 'iarf-network')
                                        : manualItem
                                          ? __('Manual points', 'iarf-network')
                                          : __('Automatic points', 'iarf-network')}
                                    <DraftNumberInput
                                        id={pointsFieldId(uuid)}
                                        min={0}
                                        max={Number(item.points || 0)}
                                        step="0.1"
                                        disabled={!manualItem || !!criteria.length}
                                        value={
                                            criteria.length
                                                ? criteria.reduce(
                                                      (sum, criterion) =>
                                                          sum +
                                                          Number(
                                                              rubricScores[criterion.criterion_uuid]
                                                                  ?.points || 0,
                                                          ),
                                                      0,
                                                  )
                                                : manualItem
                                                  ? draft.manual_points
                                                  : Number(response?.auto_points || 0)
                                        }
                                        onCommit={(manual_points) =>
                                            setGrades((current) => ({
                                                ...current,
                                                [uuid]: { ...draft, manual_points },
                                            }))
                                        }
                                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 disabled:bg-gray-100 disabled:text-gray-500"
                                    />
                                    <span className="mt-1 block font-normal text-gray-500">
                                        {manualItem
                                            ? criteria.length
                                                ? __('Derived from selected levels', 'iarf-network')
                                                : sprintf(
                                                      __('Maximum %s', 'iarf-network'),
                                                      item.points,
                                                  )
                                            : __(
                                                  'Server scored; no additive points',
                                                  'iarf-network',
                                              )}
                                    </span>
                                </label>
                            )}
                            <label className="text-xs font-bold text-gray-600">
                                {__('Feedback', 'iarf-network')}
                                <textarea
                                    rows={3}
                                    value={draft.feedback}
                                    onChange={(event) =>
                                        setGrades((current) => ({
                                            ...current,
                                            [uuid]: { ...draft, feedback: event.target.value },
                                        }))
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 p-3 font-normal"
                                    placeholder={__(
                                        'Specific, actionable feedback…',
                                        'iarf-network',
                                    )}
                                />
                            </label>
                        </div>
                    </section>
                );
            })}

            {manualPassFail && (
                <section className="rounded-2xl border border-violet-200 bg-violet-50 p-5">
                    <p className="text-xs font-bold uppercase tracking-wide text-violet-700">
                        {__('Overall result', 'iarf-network')}
                    </p>
                    <Heading
                        as="h3"
                        size="subsection"
                        weight="bold"
                        className="mt-1 text-lg font-bold text-gray-950"
                    >
                        {__('Does this submission pass?', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 text-xs leading-5 text-violet-800">
                        {__(
                            'Review the complete submission and feedback, then record one clear result. No numeric grade is calculated or shown.',
                            'iarf-network',
                        )}
                    </p>
                    <div
                        className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2"
                        role="radiogroup"
                        aria-label={__('Overall pass/fail result', 'iarf-network')}
                    >
                        <button
                            type="button"
                            role="radio"
                            aria-checked={passDecision === true}
                            onClick={() => setPassDecision(true)}
                            className={`rounded-xl border px-5 py-4 text-left ${passDecision === true ? 'border-emerald-500 bg-emerald-100 ring-2 ring-emerald-200' : 'border-emerald-200 bg-white hover:border-emerald-400'}`}
                        >
                            <span className="inline-flex items-center gap-1.5 block text-sm font-bold text-emerald-800">
                                <Icon name="check-circle" /> {__('Pass', 'iarf-network')}
                            </span>
                            <span className="mt-1 block text-xs text-emerald-700">
                                {__('The submitted work meets the requirement.', 'iarf-network')}
                            </span>
                        </button>
                        <button
                            type="button"
                            role="radio"
                            aria-checked={passDecision === false}
                            onClick={() => setPassDecision(false)}
                            className={`rounded-xl border px-5 py-4 text-left ${passDecision === false ? 'border-red-500 bg-red-100 ring-2 ring-red-200' : 'border-red-200 bg-white hover:border-red-400'}`}
                        >
                            <span className="inline-flex items-center gap-1.5 block text-sm font-bold text-red-800">
                                <Icon name="times-circle" /> {__('Not passed', 'iarf-network')}
                            </span>
                            <span className="mt-1 block text-xs text-red-700">
                                {__('The requirement is not yet met.', 'iarf-network')}
                            </span>
                        </button>
                    </div>
                </section>
            )}

            <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-gray-200 bg-white/95 p-4 shadow-lg backdrop-blur">
                <div className="flex flex-wrap gap-2">
                    {['graded', 'auto_graded'].includes(attempt.status) && (
                        <button
                            type="button"
                            onClick={() => runTransition('return')}
                            disabled={busy || editor.dirty || editor.stale}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-violet-200 px-4 py-2 text-sm font-bold text-violet-700"
                        >
                            <Icon name="reply" /> {__('Return to participant', 'iarf-network')}
                        </button>
                    )}
                    {REOPENABLE.includes(attempt.status) && (
                        <button
                            type="button"
                            onClick={() => runTransition('reopen')}
                            disabled={busy || editor.dirty || editor.stale}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700"
                        >
                            <Icon name="unlock-keyhole" /> {__('Reopen', 'iarf-network')}
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => runTransition('void')}
                        disabled={
                            busy || editor.dirty || editor.stale || attempt.status === 'voided'
                        }
                        className="inline-flex items-center gap-1.5 rounded-xl px-4 py-2 text-sm font-bold text-red-600 disabled:opacity-40"
                    >
                        <Icon name="circle-exclamation" /> {__('Void', 'iarf-network')}
                    </button>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() => void runSave()}
                        disabled={
                            busy ||
                            editor.stale ||
                            !['submitted', 'needs_grading', 'graded'].includes(attempt.status)
                        }
                        className="inline-flex items-center gap-1.5 rounded-xl border border-blue-200 bg-white px-5 py-2.5 text-sm font-bold text-primary disabled:opacity-50"
                    >
                        <Icon name="save" />{' '}
                        {saveMutation.isPending
                            ? __('Saving…', 'iarf-network')
                            : __('Save draft', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        onClick={runFinalize}
                        disabled={
                            busy ||
                            editor.stale ||
                            unmarked.length > 0 ||
                            (manualPassFail && passDecision === null) ||
                            !['submitted', 'needs_grading', 'graded'].includes(attempt.status)
                        }
                        className="inline-flex items-center gap-1.5 rounded-xl bg-primary px-5 py-2.5 text-sm font-bold text-white shadow disabled:opacity-50"
                    >
                        <Icon name="check-circle" />{' '}
                        {finalizeMutation.isPending
                            ? __('Finalising…', 'iarf-network')
                            : passFail
                              ? __('Finalise result', 'iarf-network')
                              : __('Finalise grade', 'iarf-network')}
                    </button>
                </div>
            </div>
            {reopening && <ReopenDialog onCancel={cancelReopen} onConfirm={confirmReopen} />}
        </fieldset>
    );
}
