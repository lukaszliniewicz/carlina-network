import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getAssessmentPlacements,
    getCompletionRules,
    previewCompletionRules,
    saveCompletionRules,
    type AssessmentPlacement,
} from '@/api';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { EmptyState, Notice, SectionHeading } from '../components/WorkspacePrimitives';
import ParticipantPicker, { type ChosenParticipant } from './ParticipantPicker';

import {
    useCompletionDraft,
    type ConditionType,
    type CompletionCondition,
    type CompletionResponse,
    type SavedCompletionRules,
} from './useCompletionDraft';

const labels = (): Record<ConditionType, { title: string; description: string; icon: string }> => ({
    syllabus_item_completed: {
        title: __('Plan item completed', 'iarf-network'),
        description: __('Require a specific session or plan item.', 'iarf-network'),
        icon: 'check-square',
    },
    media_coverage: {
        title: __('Media coverage', 'iarf-network'),
        description: __(
            'Require unique timeline coverage, not merely an open player.',
            'iarf-network',
        ),
        icon: 'film',
    },
    attendance_minutes: {
        title: __('Verified attendance', 'iarf-network'),
        description: __('Minutes from the registers of the sessions.', 'iarf-network'),
        icon: 'user-check',
    },
    assessment_placement_passed: {
        title: __('Assessment passed', 'iarf-network'),
        description: __('Require a passing result for one placed quiz or test.', 'iarf-network'),
        icon: 'clipboard-list',
    },
    assignment_placement_graded: {
        title: __('Assignment grade', 'iarf-network'),
        description: __('Require a graded assignment at or above a threshold.', 'iarf-network'),
        icon: 'file-lines',
    },
    overall_points: {
        title: __('Overall assessment points', 'iarf-network'),
        description: __('Require an aggregate percentage across graded work.', 'iarf-network'),
        icon: 'square-poll-horizontal',
    },
    manager_approval: {
        title: __('Manager approval', 'iarf-network'),
        description: __('Require an explicit, audited human decision.', 'iarf-network'),
        icon: 'shield-alt',
    },
});

const flattenSyllabus = (items: CourseSyllabusItem[] = []) => {
    const rows: Array<{ id: number; title: string; depth: number }> = [];
    items.forEach((item) => {
        rows.push({ id: Number(item.id), title: item.title, depth: 0 });
        (item.occurrences || []).forEach((child) =>
            rows.push({ id: Number(child.id), title: child.title, depth: 1 }),
        );
    });
    return rows.filter((row) => row.id > 0);
};

const newCondition = (type: ConditionType): CompletionCondition => {
    const _key =
        typeof crypto?.randomUUID === 'function' ? crypto.randomUUID() : `${type}-${Math.random()}`;
    if (type === 'attendance_minutes') return { _key, type, minimum_minutes: 60 };
    if (type === 'media_coverage')
        return { _key, type, logical_media_key: '', minimum_percent: 80 };
    if (type === 'assignment_placement_graded' || type === 'overall_points')
        return {
            _key,
            type,
            minimum_percent: 70,
            ...(type === 'assignment_placement_graded' ? { placement_id: 0 } : {}),
        };
    if (type === 'syllabus_item_completed') return { _key, type, syllabus_id: 0 };
    if (type === 'assessment_placement_passed') return { _key, type, placement_id: 0 };
    return { _key, type };
};

function ConditionEditor({
    condition,
    index,
    syllabus,
    placements,
    mediaOptions,
    onChange,
    onRemove,
}: {
    condition: CompletionCondition;
    index: number;
    syllabus: ReturnType<typeof flattenSyllabus>;
    placements: AssessmentPlacement[];
    mediaOptions: Array<{ key: string; label: string }>;
    onChange: (condition: CompletionCondition) => void;
    onRemove: () => void;
}) {
    const definition = labels()[condition.type];
    return (
        <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <div className="flex items-start gap-4">
                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-primary">
                    <Icon name={definition.icon} />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                {sprintf(
                                    /* translators: %d: the position of the requirement in the list. */
                                    __('Requirement %d', 'iarf-network'),
                                    index + 1,
                                )}
                            </p>
                            <Heading
                                as="h3"
                                size="card"
                                weight="bold"
                                className="font-bold text-gray-900"
                            >
                                {definition.title}
                            </Heading>
                            <p className="mt-1 text-xs text-gray-500">{definition.description}</p>
                        </div>
                        <button
                            type="button"
                            onClick={onRemove}
                            className="rounded-lg p-2 text-gray-500 hover:bg-red-50 hover:text-red-600"
                            aria-label={__('Remove requirement', 'iarf-network')}
                        >
                            <Icon name="trash" />
                        </button>
                    </div>

                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                        <label className="text-xs font-bold text-gray-600">
                            {__('Requirement type', 'iarf-network')}
                            <select
                                value={condition.type}
                                onChange={(event) =>
                                    onChange(newCondition(event.target.value as ConditionType))
                                }
                                className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                            >
                                <option value="syllabus_item_completed">
                                    {__('Plan item completed', 'iarf-network')}
                                </option>
                                <option value="media_coverage">
                                    {__('Media coverage', 'iarf-network')}
                                </option>
                                <option value="attendance_minutes">
                                    {__('Verified attendance', 'iarf-network')}
                                </option>
                                <option value="assessment_placement_passed">
                                    {__('Assessment passed', 'iarf-network')}
                                </option>
                                <option value="assignment_placement_graded">
                                    {__('Assignment grade', 'iarf-network')}
                                </option>
                                <option value="overall_points">
                                    {__('Overall points', 'iarf-network')}
                                </option>
                                <option value="manager_approval">
                                    {__('Manager approval', 'iarf-network')}
                                </option>
                            </select>
                        </label>

                        {condition.type === 'syllabus_item_completed' && (
                            <label className="text-xs font-bold text-gray-600">
                                {__('Plan item', 'iarf-network')}
                                <select
                                    value={condition.syllabus_id || 0}
                                    onChange={(event) =>
                                        onChange({
                                            ...condition,
                                            syllabus_id: Number(event.target.value),
                                        })
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                >
                                    <option value={0}>{__('Choose…', 'iarf-network')}</option>
                                    {syllabus.map((row) => (
                                        <option key={row.id} value={row.id}>
                                            {row.depth ? '↳ ' : ''}
                                            {row.title}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        )}
                        {condition.type === 'media_coverage' && (
                            <>
                                <label className="text-xs font-bold text-gray-600">
                                    {__('Media timeline', 'iarf-network')}
                                    <select
                                        value={condition.logical_media_key || ''}
                                        onChange={(event) =>
                                            onChange({
                                                ...condition,
                                                logical_media_key: event.target.value,
                                            })
                                        }
                                        className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                    >
                                        <option value="">{__('Choose…', 'iarf-network')}</option>
                                        {mediaOptions.map((media) => (
                                            <option key={media.key} value={media.key}>
                                                {media.label}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label className="text-xs font-bold text-gray-600">
                                    {__('Minimum unique coverage %', 'iarf-network')}
                                    <input
                                        type="number"
                                        min={1}
                                        max={100}
                                        value={condition.minimum_percent || 0}
                                        onChange={(event) =>
                                            onChange({
                                                ...condition,
                                                minimum_percent: Number(event.target.value),
                                            })
                                        }
                                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                </label>
                            </>
                        )}
                        {condition.type === 'attendance_minutes' && (
                            <label className="text-xs font-bold text-gray-600">
                                {__('Minimum verified minutes', 'iarf-network')}
                                <input
                                    type="number"
                                    min={1}
                                    max={100000}
                                    value={condition.minimum_minutes || 0}
                                    onChange={(event) =>
                                        onChange({
                                            ...condition,
                                            minimum_minutes: Number(event.target.value),
                                        })
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                />
                            </label>
                        )}
                        {['assessment_placement_passed', 'assignment_placement_graded'].includes(
                            condition.type,
                        ) && (
                            <label className="text-xs font-bold text-gray-600">
                                {__('Placed activity', 'iarf-network')}
                                <select
                                    value={condition.placement_id || 0}
                                    onChange={(event) =>
                                        onChange({
                                            ...condition,
                                            placement_id: Number(event.target.value),
                                        })
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                >
                                    <option value={0}>{__('Choose…', 'iarf-network')}</option>
                                    {placements
                                        .filter(
                                            (row) =>
                                                condition.type !== 'assignment_placement_graded' ||
                                                row.assessment_type === 'assignment',
                                        )
                                        .map((row) => (
                                            <option key={row.id} value={row.id}>
                                                {row.title} ·{' '}
                                                {row.scope?.title ||
                                                    __('course level', 'iarf-network')}
                                            </option>
                                        ))}
                                </select>
                            </label>
                        )}
                        {['assignment_placement_graded', 'overall_points'].includes(
                            condition.type,
                        ) && (
                            <label className="text-xs font-bold text-gray-600">
                                {__('Minimum score %', 'iarf-network')}
                                <input
                                    type="number"
                                    min={0}
                                    max={100}
                                    value={condition.minimum_percent || 0}
                                    onChange={(event) =>
                                        onChange({
                                            ...condition,
                                            minimum_percent: Number(event.target.value),
                                        })
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                />
                            </label>
                        )}
                        {condition.type === 'manager_approval' && (
                            <div className="rounded-xl bg-amber-50 p-3 text-xs leading-5 text-amber-900">
                                <Icon name="info-circle" />{' '}
                                {__(
                                    'A course manager must grant approval from the participant record. The decision and reason are audited.',
                                    'iarf-network',
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}

interface EditorProps {
    course: Course;
    courseRevision: number;
    onRevision: (revision: number) => void;
    onDirtyChange?: (dirty: boolean) => void;
}
export default function CompletionModule(props: EditorProps) {
    const { course } = props;
    const rulesQuery = useQuery<CompletionResponse>({
        queryKey: ['lms-completion-rules', course.id],
        queryFn: () => getCompletionRules(course.id),
        staleTime: 60_000,
    });
    if (rulesQuery.isLoading) return <div className="h-64 animate-pulse rounded-2xl bg-gray-100" />;
    if (!rulesQuery.data)
        return (
            <Notice
                tone="amber"
                title={__('Completion rules could not be loaded.', 'iarf-network')}
            >
                {__('Reload this section before editing completion requirements.', 'iarf-network')}
            </Notice>
        );
    return <CompletionEditor key={course.id} {...props} response={rulesQuery.data} />;
}
function CompletionEditor({
    course,
    courseRevision,
    onRevision,
    onDirtyChange,
    response,
}: EditorProps & { response: CompletionResponse }) {
    const queryClient = useQueryClient();
    const editor = useCompletionDraft(course.id, response, courseRevision);
    const draft = editor.values;
    const setDraft = editor.update;
    useEffect(() => {
        onDirtyChange?.(editor.dirty);
    }, [editor.dirty, onDirtyChange]);
    useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);
    const placementsQuery = useQuery({
        queryKey: ['lms-assessment-placements', course.id],
        queryFn: () => getAssessmentPlacements(course.id),
        staleTime: 30_000,
    });
    const [previewPerson, setPreviewPerson] = useState<ChosenParticipant | null>(null);
    const [preview, setPreview] = useState<Record<string, unknown> | null>(null);

    const saveMutation = useMutation({
        mutationFn: () => {
            if (editor.stale)
                throw new Error(
                    __(
                        'The completion rules changed. Load the latest rules before saving.',
                        'iarf-network',
                    ),
                );
            return saveCompletionRules(course.id, {
                rules: draft,
                expected_rule_revision: editor.expectedRuleRevision,
                expected_revision: editor.expectedCourseRevision,
                reason: 'Updated in course management workspace',
            });
        },
        onSuccess: (saved: SavedCompletionRules) => {
            const key = ['lms-completion-rules', course.id];
            const cached = queryClient.getQueryData<CompletionResponse>(key);
            if (!cached || saved.revision_number >= (cached.rule_set?.revision_number || 0))
                queryClient.setQueryData(key, { ...response, rule_set: saved });
            editor.acknowledge(saved);
            if (saved.content_revision) onRevision(saved.content_revision);
            queryClient.invalidateQueries({ queryKey: key });
            toast.success(
                __(
                    'Completion rules saved. They affect participants only after publication.',
                    'iarf-network',
                ),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Completion rules could not be saved.', 'iarf-network'),
                ),
            ),
    });
    const previewMutation = useMutation({
        mutationFn: () =>
            previewCompletionRules(course.id, {
                rules: draft,
                user_id: previewPerson?.user_id ?? 0,
            }),
        onSuccess: (result: Record<string, unknown>) => setPreview(result),
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('The completion preview failed.', 'iarf-network')),
            ),
    });

    const syllabus = useMemo(() => flattenSyllabus(course.syllabus), [course.syllabus]);
    const placements = placementsQuery.data?.placements || [];
    const mediaOptions = useMemo(() => {
        const seen = new Set<string>();
        return (course.media_tracks || []).flatMap((track) => {
            const key = `course-${course.id}:syllabus-${Number(track.entity_type === 'syllabus' ? track.entity_id : 0)}:timeline-${track.timeline_group || 'default'}`;
            if (seen.has(key) || !['main', 'dub'].includes(String(track.role || ''))) return [];
            seen.add(key);
            const item = syllabus.find((row) => row.id === Number(track.entity_id));
            return [
                {
                    key,
                    label: `${item?.title || __('Course media', 'iarf-network')} · ${track.label || track.language_code || track.timeline_group || __('default', 'iarf-network')}`,
                },
            ];
        });
    }, [course.id, course.media_tracks, syllabus]);

    const addCondition = (type: ConditionType) =>
        setDraft((current) => ({ ...current, rules: [...current.rules, newCondition(type)] }));
    const validation = response.validation || [];
    const evaluation = (preview?.evaluation || null) as {
        passed?: boolean;
        children?: Array<{ type?: string; passed?: boolean; actual?: unknown; required?: unknown }>;
    } | null;

    return (
        <div>
            <SectionHeading
                title={__('Completion and passing rules', 'iarf-network')}
                description={__(
                    'Decide what somebody has to do to complete this course: attend, watch, finish the plan, pass an assessment, or be marked as complete by a person. New rules apply once you publish the course.',
                    'iarf-network',
                )}
                actions={
                    <button
                        type="button"
                        onClick={() => saveMutation.mutate()}
                        disabled={saveMutation.isPending || editor.stale || !draft.rules.length}
                        className="inline-flex items-center gap-1.5 rounded-xl bg-primary px-5 py-2.5 text-sm font-bold text-white shadow disabled:opacity-50"
                    >
                        <Icon name="save" />{' '}
                        {saveMutation.isPending
                            ? __('Saving…', 'iarf-network')
                            : __('Save rules', 'iarf-network')}
                    </button>
                }
            />

            {editor.stale && (
                <Notice
                    tone="amber"
                    title={__(
                        'The completion rules changed while you were editing.',
                        'iarf-network',
                    )}
                >
                    {__(
                        'Your unsaved requirements are preserved. Load the latest rules before saving to avoid overwriting another update.',
                        'iarf-network',
                    )}
                    <button
                        type="button"
                        disabled={saveMutation.isPending}
                        onClick={editor.reloadLatest}
                        className="mt-3 block rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-bold disabled:opacity-50"
                    >
                        {__('Discard edits and load latest rules', 'iarf-network')}
                    </button>
                </Notice>
            )}

            <Notice title={__('Passing rules are explicit gates.', 'iarf-network')}>
                {__(
                    'Use “all” when every requirement must pass, or “any” when one path is sufficient. For a course without assessments, attendance and media-consumption targets can still form the complete policy.',
                    'iarf-network',
                )}
            </Notice>

            <fieldset disabled={saveMutation.isPending} className="min-w-0 border-0 p-0">
                <div className="mt-5 flex flex-wrap items-center gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
                    <span className="text-sm font-bold text-gray-800">
                        {__('A participant passes when', 'iarf-network')}
                    </span>
                    <select
                        value={draft.operator}
                        onChange={(event) =>
                            setDraft((current) => ({
                                ...current,
                                operator: event.target.value as 'all' | 'any',
                            }))
                        }
                        className="rounded-xl border border-blue-200 bg-blue-50 px-4 py-2 text-sm font-bold text-primary"
                    >
                        <option value="all">{__('all requirements pass', 'iarf-network')}</option>
                        <option value="any">{__('any requirement passes', 'iarf-network')}</option>
                    </select>
                    <span className="ml-auto text-xs font-semibold text-gray-500">
                        {sprintf(
                            /* translators: 1: the rule revision number, 2: the state of the rules, such as a draft or a published set, or the words new draft. */
                            __('Rule revision %1$s · %2$s', 'iarf-network'),
                            editor.expectedRuleRevision,
                            response.rule_set?.state || __('new draft', 'iarf-network'),
                        )}
                    </span>
                </div>

                <div className="mt-5 grid gap-5 xl:grid-cols-[minmax(0,1fr)_300px]">
                    <main className="space-y-4">
                        {draft.rules.map((condition, index) => (
                            <ConditionEditor
                                key={
                                    condition._key ||
                                    `${condition.type}-${condition.syllabus_id || condition.placement_id || condition.logical_media_key || ''}`
                                }
                                condition={condition}
                                index={index}
                                syllabus={syllabus}
                                placements={placements}
                                mediaOptions={mediaOptions}
                                onChange={(next) =>
                                    setDraft((current) => ({
                                        ...current,
                                        rules: current.rules.map((row, rowIndex) =>
                                            rowIndex === index
                                                ? { ...next, _key: next._key || row._key }
                                                : row,
                                        ),
                                    }))
                                }
                                onRemove={() =>
                                    setDraft((current) => ({
                                        ...current,
                                        rules: current.rules.filter(
                                            (_, rowIndex) => rowIndex !== index,
                                        ),
                                    }))
                                }
                            />
                        ))}
                        {!draft.rules.length && (
                            <EmptyState
                                icon="sitemap"
                                title={__('No passing requirements yet', 'iarf-network')}
                                description={__(
                                    'Add only evidence that is meaningful and realistically collectible for this learning item.',
                                    'iarf-network',
                                )}
                            />
                        )}
                    </main>

                    <aside className="space-y-4">
                        <section className="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
                            <Heading
                                as="h3"
                                size="caption"
                                weight="bold"
                                className="text-xs font-bold uppercase tracking-wider text-gray-500"
                            >
                                {__('Add requirement', 'iarf-network')}
                            </Heading>
                            <div className="mt-3 space-y-1">
                                {(Object.keys(labels()) as ConditionType[]).map((type) => (
                                    <button
                                        key={type}
                                        type="button"
                                        onClick={() => addCondition(type)}
                                        className="flex w-full items-start gap-3 rounded-xl p-3 text-left hover:bg-blue-50"
                                    >
                                        <Icon
                                            name={labels()[type].icon}
                                            className="mt-0.5 text-primary"
                                        />
                                        <span>
                                            <span className="block text-sm font-bold text-gray-800">
                                                {labels()[type].title}
                                            </span>
                                            <span className="mt-0.5 block text-xs leading-4 text-gray-500">
                                                {labels()[type].description}
                                            </span>
                                        </span>
                                    </button>
                                ))}
                            </div>
                        </section>

                        <section className="rounded-2xl border border-gray-200 bg-gray-50 p-4">
                            <Heading
                                as="h3"
                                size="caption"
                                weight="bold"
                                className="text-xs font-bold uppercase tracking-wider text-gray-500"
                            >
                                {__('Preview decision', 'iarf-network')}
                            </Heading>
                            <p className="mt-2 text-xs leading-5 text-gray-500">
                                {__(
                                    'Choose a participant to check this unsaved draft against their current evidence, or leave this empty to check only the structure.',
                                    'iarf-network',
                                )}
                            </p>
                            <div className="mt-3">
                                <ParticipantPicker
                                    courseId={course.id}
                                    chosen={previewPerson}
                                    label={__('Participant to check', 'iarf-network')}
                                    onChoose={setPreviewPerson}
                                />
                            </div>
                            <button
                                type="button"
                                onClick={() => previewMutation.mutate()}
                                disabled={previewMutation.isPending || !draft.rules.length}
                                className="mt-2 flex w-full items-center justify-center gap-1.5 rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm font-bold text-primary disabled:opacity-50"
                            >
                                <Icon name="eye" /> {__('Preview', 'iarf-network')}
                            </button>
                            {preview && (
                                <div
                                    className={`mt-3 rounded-xl p-3 text-sm ${evaluation?.passed ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'}`}
                                >
                                    <div className="font-bold">
                                        {evaluation
                                            ? evaluation.passed
                                                ? __('Would pass', 'iarf-network')
                                                : __('Would not yet pass', 'iarf-network')
                                            : preview.valid
                                              ? __('Rules are valid', 'iarf-network')
                                              : __('Rules need work', 'iarf-network')}
                                    </div>
                                    {evaluation?.children?.map((child) => (
                                        <div key={JSON.stringify(child)} className="mt-1 text-xs">
                                            {sprintf(
                                                /* translators: 1: the type of requirement, 2: pass or not met, 3: the value reached, 4: the value required. */
                                                __('%1$s: %2$s (%3$s / %4$s)', 'iarf-network'),
                                                String(
                                                    child.type || __('group', 'iarf-network'),
                                                ).replaceAll('_', ' '),
                                                child.passed
                                                    ? __('pass', 'iarf-network')
                                                    : __('not met', 'iarf-network'),
                                                String(child.actual ?? '—'),
                                                String(child.required ?? '—'),
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>
                    </aside>
                </div>
            </fieldset>

            {!!validation.length && (
                <div className="mt-5 space-y-2">
                    {validation.map((issue) => (
                        <Notice
                            key={`${issue.path}-${issue.code}`}
                            tone="amber"
                            title={issue.message}
                        >
                            <code className="text-xs">{issue.path}</code>
                        </Notice>
                    ))}
                </div>
            )}
        </div>
    );
}
