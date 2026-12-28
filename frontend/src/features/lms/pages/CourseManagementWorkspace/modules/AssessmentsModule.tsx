import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router';
import {
    createAssessment,
    deleteAssessment,
    getAssessment,
    getAssessmentPlacements,
    getAssessments,
    updateAssessment,
    type Assessment,
    type AssessmentEvaluationMode,
    type AssessmentItem,
    type AssessmentItemType,
    type AssessmentRubricCriterion,
    type AssessmentType,
} from '@/api';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { EmptyState, Notice, SectionHeading } from '../components/WorkspacePrimitives';
import { DraftListInput, DraftNumberInput } from './DraftFields';
import PlacementPanel, { type PlacementForm } from './PlacementPanel';
import { __, sprintf } from '@/shared/i18n/wordpress';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

const uuid = () =>
    typeof crypto?.randomUUID === 'function'
        ? crypto.randomUUID()
        : `${Date.now()}-0000-4000-8000-${Math.random().toString(16).slice(2).padEnd(12, '0').slice(0, 12)}`;
const clone = <T,>(value: T): T =>
    typeof structuredClone === 'function'
        ? structuredClone(value)
        : (JSON.parse(JSON.stringify(value)) as T);

const confirmDiscardDraft = () =>
    confirmDialog({
        title: __('Discard unsaved assessment changes?', 'iarf-network'),
        message: __('Save this assessment first to keep your edits.', 'iarf-network'),
        confirmLabel: __('Discard unsaved changes', 'iarf-network'),
        cancelLabel: __('Keep editing', 'iarf-network'),
        tone: 'danger',
    });

const newChoiceItem = (): AssessmentItem => ({
    item_uuid: uuid(),
    item_type: 'single_choice',
    prompt: 'Question',
    guidance: '',
    points: 1,
    settings: { required: true },
    options: [
        { option_uuid: uuid(), option_text: 'Option 1', is_correct: true },
        { option_uuid: uuid(), option_text: 'Option 2', is_correct: false },
    ],
});

const newAssessment = (type: AssessmentType): Partial<Assessment> => ({
    assessment_type: type,
    title: type === 'assignment' ? 'New assignment' : type === 'test' ? 'New test' : 'New quiz',
    instructions: '',
    sort_order: 0,
    settings: {
        evaluation_mode: 'graded',
        attempt_policy: {
            max_attempts: 1,
            scoring_strategy: 'highest',
            passing_percent: 70,
            time_limit_minutes: 0,
            shuffle_items: false,
            shuffle_options: false,
            feedback_mode: 'after_grading',
        },
        rubric: [],
    },
    items:
        type === 'assignment'
            ? [
                  {
                      item_uuid: uuid(),
                      item_type: 'file_submission',
                      prompt: 'Upload your assignment',
                      guidance: '',
                      points: 100,
                      settings: {
                          required: true,
                          max_file_size_mb: 20,
                          max_files: 5,
                          accepted_file_types: ['pdf', 'docx', 'odt'],
                      },
                      options: [],
                  },
              ]
            : [newChoiceItem()],
});

/** The name of each kind of item, as the item menu lists them. */
const itemLabels = (): Record<AssessmentItemType, string> => ({
    single_choice: __('Single choice', 'iarf-network'),
    multiple_response: __('Multiple response', 'iarf-network'),
    true_false: __('True / false', 'iarf-network'),
    short_answer: __('Short answer', 'iarf-network'),
    long_answer: __('Long answer', 'iarf-network'),
    file_submission: __('File submission', 'iarf-network'),
});

const choiceTypes: AssessmentItemType[] = ['single_choice', 'multiple_response', 'true_false'];
const manualTypes: AssessmentItemType[] = ['short_answer', 'long_answer', 'file_submission'];

function ItemEditor({
    item,
    index,
    showPoints,
    onChange,
    onRemove,
    onMove,
}: {
    item: AssessmentItem;
    index: number;
    showPoints: boolean;
    onChange: (item: AssessmentItem) => void;
    onRemove: () => void;
    onMove: (offset: number) => void;
}) {
    const update = <K extends keyof AssessmentItem>(key: K, value: AssessmentItem[K]) =>
        onChange({ ...item, [key]: value });
    const changeType = (type: AssessmentItemType) => {
        let options = item.options;
        if (type === 'true_false')
            options = [
                { option_uuid: uuid(), option_text: 'True', is_correct: true },
                { option_uuid: uuid(), option_text: 'False', is_correct: false },
            ];
        else if (choiceTypes.includes(type) && options.length < 2)
            options = newChoiceItem().options;
        else if (!choiceTypes.includes(type)) options = [];
        onChange({ ...item, item_type: type, options });
    };
    const setCorrect = (optionIndex: number, checked: boolean) =>
        update(
            'options',
            item.options.map((option, currentIndex) => ({
                ...option,
                is_correct:
                    item.item_type === 'multiple_response'
                        ? currentIndex === optionIndex
                            ? checked
                            : option.is_correct
                        : currentIndex === optionIndex,
            })),
        );

    return (
        <article className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <div className="flex flex-wrap items-center gap-2">
                <span className="flex h-8 w-8 items-center justify-center rounded-full bg-blue-50 text-sm font-bold text-primary">
                    {index + 1}
                </span>
                <select
                    value={item.item_type}
                    onChange={(event) => changeType(event.target.value as AssessmentItemType)}
                    className="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-gray-800"
                >
                    {Object.entries(itemLabels()).map(([value, label]) => (
                        <option key={value} value={value}>
                            {label}
                        </option>
                    ))}
                </select>
                {showPoints ? (
                    <label className="ml-auto flex items-center gap-2 text-xs font-semibold text-gray-600">
                        {__('Points', 'iarf-network')}{' '}
                        <DraftNumberInput
                            min={0.01}
                            max={10000}
                            step="0.25"
                            value={Number(item.points || 1)}
                            emptyValue={1}
                            onCommit={(points) => update('points', points ?? 1)}
                            className="w-20 rounded-lg border border-gray-300 px-2 py-1.5"
                        />
                    </label>
                ) : (
                    <span className="ml-auto rounded-full bg-violet-50 px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-violet-700">
                        {__('Equal pass/fail weight', 'iarf-network')}
                    </span>
                )}
                <button
                    type="button"
                    onClick={() => onMove(-1)}
                    className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                    aria-label={__('Move item up', 'iarf-network')}
                >
                    <Icon name="chevron-up" />
                </button>
                <button
                    type="button"
                    onClick={() => onMove(1)}
                    className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                    aria-label={__('Move item down', 'iarf-network')}
                >
                    <Icon name="chevron-down" />
                </button>
                <button
                    type="button"
                    onClick={onRemove}
                    className="rounded-lg p-2 text-gray-500 hover:bg-red-50 hover:text-red-600"
                    aria-label={__('Remove item', 'iarf-network')}
                >
                    <Icon name="trash" />
                </button>
            </div>
            <label className="mt-4 block text-xs font-bold uppercase tracking-wide text-gray-500">
                {__('Prompt', 'iarf-network')}
                <textarea
                    value={item.prompt}
                    onChange={(event) => update('prompt', event.target.value)}
                    rows={2}
                    className="mt-1 w-full rounded-xl border border-gray-300 p-3 text-sm font-normal normal-case tracking-normal text-gray-900"
                />
            </label>
            <label className="mt-3 block text-xs font-bold uppercase tracking-wide text-gray-500">
                {__('Guidance', 'iarf-network')}
                <textarea
                    value={item.guidance || ''}
                    onChange={(event) => update('guidance', event.target.value)}
                    rows={2}
                    className="mt-1 w-full rounded-xl border border-gray-300 p-3 text-sm font-normal normal-case tracking-normal text-gray-900"
                />
            </label>
            <label className="mt-3 inline-flex items-center gap-2 text-xs font-semibold text-gray-700">
                <input
                    type="checkbox"
                    checked={item.settings?.required !== false}
                    onChange={(event) =>
                        update('settings', { ...item.settings, required: event.target.checked })
                    }
                />{' '}
                {__('Required response', 'iarf-network')}
            </label>

            {choiceTypes.includes(item.item_type) && (
                <div className="mt-4 space-y-2">
                    <div className="text-xs font-bold uppercase tracking-wide text-gray-500">
                        {__('Answer options', 'iarf-network')}
                    </div>
                    {item.options.map((option, optionIndex) => (
                        <div
                            key={option.option_uuid || `${item.item_uuid}-${option.option_text}`}
                            className="flex items-center gap-2 rounded-xl bg-gray-50 p-2"
                        >
                            <input
                                type={item.item_type === 'multiple_response' ? 'checkbox' : 'radio'}
                                name={`correct-${item.item_uuid}`}
                                checked={option.is_correct}
                                onChange={(event) => setCorrect(optionIndex, event.target.checked)}
                                aria-label={sprintf(
                                    __('Option %d is a correct answer', 'iarf-network'),
                                    optionIndex + 1,
                                )}
                            />
                            <input
                                aria-label={sprintf(
                                    __('Option %d', 'iarf-network'),
                                    optionIndex + 1,
                                )}
                                value={option.option_text}
                                onChange={(event) =>
                                    update(
                                        'options',
                                        item.options.map((row, currentIndex) =>
                                            currentIndex === optionIndex
                                                ? { ...row, option_text: event.target.value }
                                                : row,
                                        ),
                                    )
                                }
                                className="min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm"
                            />
                            {item.item_type !== 'true_false' && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        update(
                                            'options',
                                            item.options.filter(
                                                (_, currentIndex) => currentIndex !== optionIndex,
                                            ),
                                        )
                                    }
                                    className="rounded p-2 text-gray-500 hover:text-red-600"
                                    aria-label={sprintf(
                                        __('Remove option %d', 'iarf-network'),
                                        optionIndex + 1,
                                    )}
                                >
                                    <Icon name="times" />
                                </button>
                            )}
                        </div>
                    ))}
                    {item.item_type !== 'true_false' && (
                        <button
                            type="button"
                            onClick={() =>
                                update('options', [
                                    ...item.options,
                                    {
                                        option_uuid: uuid(),
                                        option_text: `Option ${item.options.length + 1}`,
                                        is_correct: false,
                                    },
                                ])
                            }
                            className="inline-flex items-center gap-1.5 text-xs font-bold text-primary hover:underline"
                        >
                            <Icon name="plus" /> {__('Add option', 'iarf-network')}
                        </button>
                    )}
                </div>
            )}

            {item.item_type === 'file_submission' && (
                <div className="mt-4 grid grid-cols-1 gap-3 rounded-xl bg-gray-50 p-4 sm:grid-cols-3">
                    <label className="text-xs font-bold text-gray-600">
                        {__('Max files', 'iarf-network')}
                        <DraftNumberInput
                            min={1}
                            max={20}
                            value={item.settings?.max_files || 5}
                            emptyValue={5}
                            onCommit={(maxFiles) =>
                                update('settings', {
                                    ...item.settings,
                                    max_files: maxFiles ?? 5,
                                })
                            }
                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                        />
                    </label>
                    <label className="text-xs font-bold text-gray-600">
                        {__('MB per file', 'iarf-network')}
                        <DraftNumberInput
                            min={1}
                            max={100}
                            value={item.settings?.max_file_size_mb || 20}
                            emptyValue={20}
                            onCommit={(sizeMb) =>
                                update('settings', {
                                    ...item.settings,
                                    max_file_size_mb: sizeMb ?? 20,
                                })
                            }
                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                        />
                    </label>
                    <label className="text-xs font-bold text-gray-600">
                        {__('Extensions', 'iarf-network')}
                        <DraftListInput
                            value={item.settings?.accepted_file_types || []}
                            onCommit={(types) =>
                                update('settings', {
                                    ...item.settings,
                                    accepted_file_types: types
                                        .map((type) => type.replace(/^\./, ''))
                                        .filter(Boolean),
                                })
                            }
                            placeholder={__('pdf, docx, odt', 'iarf-network')}
                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                        />
                    </label>
                </div>
            )}
        </article>
    );
}

const sameAmount = (first: number, second: number) => Math.abs(first - second) < 0.00005;

// The levels that are worth the criterion's maximum, by their ids.
const topLevelIds = (criterion: AssessmentRubricCriterion) =>
    criterion.levels
        .filter((level) => sameAmount(Number(level.points), Number(criterion.points)))
        .map((level) => level.level_uuid);

// A level worth more than its criterion's maximum. Changing a maximum can cause this, so the
// module does not save until it is put right.
const aboveMaximum = (criterion: AssessmentRubricCriterion) =>
    criterion.levels.some((level) => Number(level.points) - Number(criterion.points) > 0.00005);

function RubricEditor({
    items,
    criteria,
    onChange,
}: {
    items: AssessmentItem[];
    criteria: AssessmentRubricCriterion[];
    onChange: (criteria: AssessmentRubricCriterion[]) => void;
}) {
    // The levels that held each criterion's maximum when editing of it began.
    const topLevelsRef = useRef<Record<string, string[]>>({});
    const manualItems = items.filter(
        (item) => manualTypes.includes(item.item_type) && item.item_uuid,
    );
    const itemLabel = (itemUuid: string) => {
        const index = items.findIndex((item) => item.item_uuid === itemUuid);
        return index >= 0
            ? sprintf(
                  /* translators: 1: the number of the item, 2: the start of its question, or the name of its kind when the question is empty. */
                  __('Item %1$d: %2$s', 'iarf-network'),
                  index + 1,
                  items[index].prompt.replace(/<[^>]*>/g, '').slice(0, 64) ||
                      itemLabels()[items[index].item_type],
              )
            : __('Missing item', 'iarf-network');
    };
    const addCriterion = () => {
        const item = manualItems[0];
        if (!item?.item_uuid) return;
        const points = Number(item.points || 1);
        onChange([
            ...criteria,
            {
                criterion_uuid: uuid(),
                item_uuid: item.item_uuid,
                label: 'Criterion',
                description: '',
                points,
                levels: [
                    { level_uuid: uuid(), label: 'Not demonstrated', description: '', points: 0 },
                    {
                        level_uuid: uuid(),
                        label: 'Developing',
                        description: '',
                        points: Number((points / 2).toFixed(2)),
                    },
                    { level_uuid: uuid(), label: 'Meets expectations', description: '', points },
                ],
            },
        ]);
    };
    const updateCriterion = (index: number, next: AssessmentRubricCriterion) =>
        onChange(
            criteria.map((criterion, currentIndex) => (currentIndex === index ? next : criterion)),
        );
    // Only the levels that held the maximum when editing began move with it, one keystroke at a
    // time. The others keep their points, and the warning under the criterion names any that are
    // now worth more than the maximum.
    const changeMaximum = (index: number, criterion: AssessmentRubricCriterion, points: number) => {
        const moving = topLevelsRef.current[criterion.criterion_uuid] ?? topLevelIds(criterion);
        updateCriterion(index, {
            ...criterion,
            points,
            levels: criterion.levels.map((level) =>
                moving.includes(level.level_uuid) ? { ...level, points } : level,
            ),
        });
    };

    return (
        <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p className="text-xs font-bold uppercase tracking-wide text-primary">
                        {__('Optional structured grading', 'iarf-network')}
                    </p>
                    <Heading
                        as="h3"
                        size="subsection"
                        weight="bold"
                        className="mt-1 text-lg font-bold text-gray-950"
                    >
                        {__('Rubric', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 max-w-2xl text-xs leading-5 text-gray-500">
                        {__(
                            'Criteria for marking written answers and files. Whoever marks the work picks a level for each criterion. The highest levels together have to add up to the points of the question.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <button
                    type="button"
                    onClick={addCriterion}
                    disabled={!manualItems.length}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-blue-200 px-4 py-2 text-sm font-bold text-primary disabled:cursor-not-allowed disabled:opacity-40"
                >
                    <Icon name="plus" /> {__('Add criterion', 'iarf-network')}
                </button>
            </div>
            {!manualItems.length && (
                <p className="mt-4 rounded-xl bg-gray-50 p-3 text-xs text-gray-500">
                    {__(
                        'Add a short answer, long answer, or file submission item to use a rubric.',
                        'iarf-network',
                    )}
                </p>
            )}
            {!!manualItems.length && !criteria.length && (
                <p className="mt-4 rounded-xl bg-blue-50 p-3 text-xs leading-5 text-blue-800">
                    {__(
                        'No rubric is configured. Graders will enter points directly for manual-response items.',
                        'iarf-network',
                    )}
                </p>
            )}
            <div className="mt-4 space-y-4">
                {criteria.map((criterion, criterionIndex) => (
                    <article
                        key={criterion.criterion_uuid}
                        className="rounded-xl border border-gray-200 bg-gray-50 p-4"
                    >
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_120px_auto]">
                            <label className="text-xs font-bold text-gray-600">
                                {__('Criterion', 'iarf-network')}
                                <input
                                    value={criterion.label}
                                    onChange={(event) =>
                                        updateCriterion(criterionIndex, {
                                            ...criterion,
                                            label: event.target.value,
                                        })
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                />
                            </label>
                            <label className="text-xs font-bold text-gray-600">
                                {__('Target item', 'iarf-network')}
                                <select
                                    value={criterion.item_uuid}
                                    onChange={(event) =>
                                        updateCriterion(criterionIndex, {
                                            ...criterion,
                                            item_uuid: event.target.value,
                                        })
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                >
                                    {manualItems.map((item) => (
                                        <option key={item.item_uuid} value={item.item_uuid}>
                                            {itemLabel(String(item.item_uuid))}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="text-xs font-bold text-gray-600">
                                {__('Maximum', 'iarf-network')}
                                <DraftNumberInput
                                    min={0.01}
                                    step="0.25"
                                    value={criterion.points}
                                    emptyValue={criterion.points}
                                    valid={(points) => points > 0}
                                    onFocus={() => {
                                        topLevelsRef.current[criterion.criterion_uuid] =
                                            topLevelIds(criterion);
                                    }}
                                    onCommit={(points) => {
                                        if (points !== null)
                                            changeMaximum(criterionIndex, criterion, points);
                                    }}
                                    className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                />
                            </label>
                            <button
                                type="button"
                                onClick={() =>
                                    onChange(
                                        criteria.filter((_, index) => index !== criterionIndex),
                                    )
                                }
                                className="mt-5 rounded-lg p-2 text-gray-500 hover:bg-red-50 hover:text-red-600"
                                aria-label={__('Remove rubric criterion', 'iarf-network')}
                            >
                                <Icon name="trash" />
                            </button>
                        </div>
                        <label className="mt-3 block text-xs font-bold text-gray-600">
                            {__('Description', 'iarf-network')}
                            <textarea
                                rows={2}
                                value={criterion.description || ''}
                                onChange={(event) =>
                                    updateCriterion(criterionIndex, {
                                        ...criterion,
                                        description: event.target.value,
                                    })
                                }
                                className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-3 font-normal"
                            />
                        </label>
                        {aboveMaximum(criterion) && (
                            <p
                                role="alert"
                                className="mt-3 rounded-lg bg-amber-50 p-3 text-xs leading-5 text-amber-900"
                            >
                                {__(
                                    'One or more levels are worth more than the maximum of this criterion. Lower their points or raise the maximum before you save.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                        <div className="mt-4 space-y-2">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                {__('Performance levels', 'iarf-network')}
                            </p>
                            {criterion.levels.map((level, levelIndex) => (
                                <div
                                    key={level.level_uuid}
                                    className="grid grid-cols-1 gap-2 rounded-lg bg-white p-2 sm:grid-cols-[minmax(0,1fr)_100px_minmax(0,1.4fr)_auto]"
                                >
                                    <input
                                        aria-label={__('Level label', 'iarf-network')}
                                        value={level.label}
                                        onChange={(event) =>
                                            updateCriterion(criterionIndex, {
                                                ...criterion,
                                                levels: criterion.levels.map((row, index) =>
                                                    index === levelIndex
                                                        ? { ...row, label: event.target.value }
                                                        : row,
                                                ),
                                            })
                                        }
                                        className="rounded-lg border border-gray-300 px-3 py-2 text-sm"
                                    />
                                    <DraftNumberInput
                                        aria-label={__('Level points', 'iarf-network')}
                                        min={0}
                                        max={criterion.points}
                                        step="0.25"
                                        value={level.points}
                                        emptyValue={0}
                                        onCommit={(points) =>
                                            updateCriterion(criterionIndex, {
                                                ...criterion,
                                                levels: criterion.levels.map((row, index) =>
                                                    index === levelIndex
                                                        ? { ...row, points: points ?? 0 }
                                                        : row,
                                                ),
                                            })
                                        }
                                        className="rounded-lg border border-gray-300 px-3 py-2 text-sm"
                                    />
                                    <input
                                        aria-label={__('Level description', 'iarf-network')}
                                        value={level.description || ''}
                                        onChange={(event) =>
                                            updateCriterion(criterionIndex, {
                                                ...criterion,
                                                levels: criterion.levels.map((row, index) =>
                                                    index === levelIndex
                                                        ? {
                                                              ...row,
                                                              description: event.target.value,
                                                          }
                                                        : row,
                                                ),
                                            })
                                        }
                                        placeholder={__('Observable evidence…', 'iarf-network')}
                                        className="rounded-lg border border-gray-300 px-3 py-2 text-sm"
                                    />
                                    <button
                                        type="button"
                                        onClick={() =>
                                            updateCriterion(criterionIndex, {
                                                ...criterion,
                                                levels: criterion.levels.filter(
                                                    (_, index) => index !== levelIndex,
                                                ),
                                            })
                                        }
                                        className="rounded p-2 text-gray-500 hover:text-red-600"
                                        aria-label={__('Remove rubric level', 'iarf-network')}
                                    >
                                        <Icon name="times" />
                                    </button>
                                </div>
                            ))}
                            <button
                                type="button"
                                onClick={() =>
                                    updateCriterion(criterionIndex, {
                                        ...criterion,
                                        levels: [
                                            ...criterion.levels,
                                            {
                                                level_uuid: uuid(),
                                                label: 'New level',
                                                description: '',
                                                points: 0,
                                            },
                                        ],
                                    })
                                }
                                className="inline-flex items-center gap-1.5 text-xs font-bold text-primary hover:underline"
                            >
                                <Icon name="plus" /> {__('Add level', 'iarf-network')}
                            </button>
                        </div>
                    </article>
                ))}
            </div>
        </section>
    );
}

export default function AssessmentsModule({
    course,
    courseRevision,
    onRevision,
    quizzesEnabled,
    assignmentsEnabled,
    onDirtyChange,
}: {
    course: Course;
    courseRevision: number;
    onRevision: (revision: number) => void;
    quizzesEnabled: boolean;
    assignmentsEnabled: boolean;
    onDirtyChange?: (dirty: boolean) => void;
}) {
    const queryClient = useQueryClient();
    const assessmentsQuery = useQuery({
        queryKey: ['lms-assessments', course.id],
        queryFn: () => getAssessments(course.id),
        staleTime: 30_000,
        retry: false,
    });
    const placementsQuery = useQuery({
        queryKey: ['lms-assessment-placements', course.id],
        queryFn: () => getAssessmentPlacements(course.id),
        staleTime: 30_000,
        retry: false,
    });
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    // The preview leads back to the assessment it showed.
    const [selectedId, setSelectedId] = useState(() => Number(searchParams.get('assessment')) || 0);
    const [selected, setSelected] = useState<Assessment | null>(null);
    // The version the server last gave or took: the draft is unsaved while it differs.
    const [savedSnapshot, setSavedSnapshot] = useState('');
    // The draft the last save sent, so a save answered after more typing keeps that typing.
    const sentAssessmentRef = useRef<Assessment | null>(null);
    const assessmentDetailQuery = useQuery({
        queryKey: ['lms-assessment', course.id, selectedId],
        queryFn: () => getAssessment(course.id, selectedId),
        enabled: selectedId > 0,
        staleTime: 30_000,
        retry: false,
    });
    const [placementForm, setPlacementForm] = useState<PlacementForm | null>(null);

    useEffect(() => {
        if (!selectedId && assessmentsQuery.data?.assessments.length) {
            // eslint-disable-next-line react-hooks/set-state-in-effect -- select the first summary, then hydrate its complete versioned draft separately.
            setSelectedId(assessmentsQuery.data.assessments[0].id);
        }
    }, [assessmentsQuery.data, selectedId]);

    useEffect(() => {
        const detail = assessmentDetailQuery.data;
        if (detail && (!selected || selected.id !== detail.id)) {
            // eslint-disable-next-line react-hooks/set-state-in-effect -- hydrate local editable state only when the selected assessment changes.
            setSelected(clone(detail));
            setSavedSnapshot(JSON.stringify(detail));
        }
    }, [assessmentDetailQuery.data, selected]);

    const dirty = Boolean(selected) && JSON.stringify(selected) !== savedSnapshot;
    useEffect(() => {
        onDirtyChange?.(dirty);
    }, [dirty, onDirtyChange]);
    useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);

    const chooseAssessment = async (assessmentId: number) => {
        if (assessmentId === selectedId && selected?.id === assessmentId) return;
        if (dirty && !(await confirmDiscardDraft())) return;
        setSelectedId(assessmentId);
        setSelected(null);
        setSavedSnapshot('');
    };

    const createMutation = useMutation({
        mutationFn: (type: AssessmentType) =>
            createAssessment(course.id, {
                ...newAssessment(type),
                expected_revision: courseRevision,
            }),
        onSuccess: (created) => {
            onRevision(Number(created.content_revision || courseRevision));
            queryClient.invalidateQueries({ queryKey: ['lms-assessments', course.id] });
            queryClient.setQueryData(['lms-assessment', course.id, created.id], created);
            setSelectedId(created.id);
            setSelected(clone(created));
            setSavedSnapshot(JSON.stringify(created));
            toast.success(__('Draft assessment created.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The assessment could not be created.', 'iarf-network'),
                ),
            ),
    });
    const startNew = async (type: AssessmentType) => {
        if (dirty && !(await confirmDiscardDraft())) return;
        createMutation.mutate(type);
    };
    const saveMutation = useMutation({
        mutationFn: () => {
            if (!selected) throw new Error(__('Choose an assessment.', 'iarf-network'));
            sentAssessmentRef.current = selected;
            // The route names the course and the assessment: send only what the editor edits,
            // so a body id can never stand in for the route's.
            const { id: assessmentId, course_id: _courseId, ...editable } = selected;
            return updateAssessment(course.id, assessmentId, {
                ...editable,
                expected_revision: courseRevision,
                expected_draft_revision: selected.draft_revision,
            });
        },
        onSuccess: (saved) => {
            onRevision(Number(saved.content_revision || courseRevision));
            queryClient.setQueryData(['lms-assessment', course.id, saved.id], saved);
            const sent = sentAssessmentRef.current;
            sentAssessmentRef.current = null;
            setSelected((current) =>
                // Text typed while the save was being answered stays; the saved draft
                // supplies the revisions the next save must send.
                !current || !sent || JSON.stringify(current) === JSON.stringify(sent)
                    ? clone(saved)
                    : {
                          ...current,
                          draft_revision: saved.draft_revision,
                          content_revision: saved.content_revision,
                      },
            );
            setSavedSnapshot(JSON.stringify(saved));
            queryClient.invalidateQueries({ queryKey: ['lms-assessments', course.id] });
            toast.success(__('Assessment draft saved.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('The assessment could not be saved.', 'iarf-network')),
            ),
    });
    const deleteMutation = useMutation({
        mutationFn: (assessment: Assessment) =>
            deleteAssessment(course.id, assessment.id, courseRevision),
        onSuccess: (result: { content_revision?: number }, assessment: Assessment) => {
            if (result.content_revision) onRevision(result.content_revision);
            queryClient.removeQueries({
                queryKey: ['lms-assessment', course.id, assessment.id],
                exact: true,
            });
            setSelectedId(0);
            setSelected(null);
            setSavedSnapshot('');
            queryClient.invalidateQueries({ queryKey: ['lms-assessments', course.id] });
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The assessment could not be retired.', 'iarf-network'),
                ),
            ),
    });
    const openPreview = () => {
        if (!selected) return;
        const path = `${ROOT}/courses/${course.id}/manage/assessments/${selected.id}/preview`;
        // The preview shows what the server holds, so edits are saved first.
        if (dirty) saveMutation.mutate(undefined, { onSuccess: () => navigate(path) });
        else navigate(path);
    };

    if (!quizzesEnabled && !assignmentsEnabled)
        return (
            <EmptyState
                icon="eye-slash"
                title={__('Course Work is disabled', 'iarf-network')}
                description={__(
                    'Enable quizzes/tests or assignments in Learning design. Until then, the assessment builder and participant Course Work remain hidden.',
                    'iarf-network',
                )}
            />
        );
    const list = assessmentsQuery.data?.assessments || [];
    const placements = placementsQuery.data?.placements || [];
    const evaluationMode: AssessmentEvaluationMode =
        selected?.settings?.evaluation_mode || 'graded';
    const passFail = evaluationMode === 'pass_fail';
    const hasManualItems = Boolean(
        (selected?.items ?? []).some((item) => manualTypes.includes(item.item_type)),
    );

    const updateItem = (index: number, item: AssessmentItem) => {
        if (!selected) return;
        const rubric = manualTypes.includes(item.item_type)
            ? selected.settings.rubric || []
            : (selected.settings.rubric || []).filter(
                  (criterion) => criterion.item_uuid !== item.item_uuid,
              );
        setSelected({
            ...selected,
            settings: { ...selected.settings, rubric },
            items: selected.items.map((row, currentIndex) => (currentIndex === index ? item : row)),
        });
    };
    const moveItem = (index: number, offset: number) => {
        if (!selected) return;
        const target = index + offset;
        if (target < 0 || target >= selected.items.length) return;
        const items = [...selected.items];
        [items[index], items[target]] = [items[target], items[index]];
        setSelected({ ...selected, items });
    };
    const setEvaluationMode = (mode: AssessmentEvaluationMode) => {
        if (!selected) return;
        setSelected({
            ...selected,
            settings: {
                ...selected.settings,
                evaluation_mode: mode,
                rubric: mode === 'pass_fail' ? [] : selected.settings.rubric || [],
            },
            items: selected.items.map((item) => ({
                ...item,
                points: mode === 'pass_fail' ? 1 : Number(item.points || 1),
            })),
        });
    };

    return (
        <div>
            <SectionHeading
                title={__('Quizzes, tests, and assignments', 'iarf-network')}
                description={__(
                    'Write quizzes, tests and assignments here, then choose where in the course each one appears. Answers already given stay with the questions as they were.',
                    'iarf-network',
                )}
                actions={
                    <div className="flex gap-2">
                        {quizzesEnabled && (
                            <>
                                <button
                                    onClick={() => void startNew('quiz')}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:border-blue-300 hover:text-primary"
                                >
                                    <Icon name="plus" /> {__('Quiz', 'iarf-network')}
                                </button>
                                <button
                                    onClick={() => void startNew('test')}
                                    className="inline-flex items-center gap-1.5 rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:border-blue-300 hover:text-primary"
                                >
                                    <Icon name="plus" /> {__('Test', 'iarf-network')}
                                </button>
                            </>
                        )}
                        {assignmentsEnabled && (
                            <button
                                onClick={() => void startNew('assignment')}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-primary px-4 py-2 text-sm font-bold text-white"
                            >
                                <Icon name="plus" /> {__('Assignment', 'iarf-network')}
                            </button>
                        )}
                    </div>
                }
            />

            <div className="grid grid-cols-1 min-h-[600px] gap-5 xl:grid-cols-[260px_minmax(0,1fr)_300px]">
                <aside className="rounded-2xl border border-gray-200 bg-gray-50 p-3">
                    <Heading
                        as="h3"
                        size="caption"
                        weight="bold"
                        className="px-2 py-2 text-xs font-bold uppercase tracking-wider text-gray-500"
                    >
                        {__('Assessment library', 'iarf-network')}
                    </Heading>
                    <div className="space-y-1">
                        {list.map((assessment) => (
                            <button
                                key={assessment.id}
                                onClick={() => void chooseAssessment(assessment.id)}
                                className={`w-full rounded-xl p-3 text-left ${selectedId === assessment.id ? 'bg-white text-primary shadow-sm ring-1 ring-blue-100' : 'text-gray-700 hover:bg-white'}`}
                            >
                                <span className="block truncate text-sm font-bold">
                                    {assessment.title}
                                </span>
                                <span className="mt-1 flex items-center justify-between text-[11px] uppercase text-gray-500">
                                    <span>{assessment.assessment_type}</span>
                                    <span>
                                        {assessment.settings?.evaluation_mode === 'pass_fail'
                                            ? __('Pass/fail', 'iarf-network')
                                            : sprintf(
                                                  __('%s pts', 'iarf-network'),
                                                  assessment.points_possible,
                                              )}
                                    </span>
                                </span>
                            </button>
                        ))}
                    </div>
                    {assessmentsQuery.isLoadingError && (
                        <LoadFailed
                            query={assessmentsQuery}
                            message={__('The assessments could not be loaded.', 'iarf-network')}
                        />
                    )}
                    {assessmentsQuery.isSuccess && !list.length && (
                        <p className="p-3 text-xs leading-5 text-gray-500">
                            {__('Create an assessment to begin.', 'iarf-network')}
                        </p>
                    )}
                </aside>

                <main className="min-w-0">
                    {assessmentDetailQuery.isLoadingError ? (
                        <Notice
                            tone="red"
                            title={__('The assessment could not be loaded', 'iarf-network')}
                        >
                            {__(
                                'Choose it again, or reload the workspace. The summary list remains available and no draft has been changed.',
                                'iarf-network',
                            )}
                        </Notice>
                    ) : !selected ? (
                        <EmptyState
                            icon="clipboard-list"
                            title={
                                selectedId
                                    ? __('Loading assessment…', 'iarf-network')
                                    : __('No assessment selected', 'iarf-network')
                            }
                            description={
                                selectedId
                                    ? __('Loading the draft and its questions.', 'iarf-network')
                                    : __(
                                          'Create a quiz, test or assignment. It stays private until you place it in the course and publish the course.',
                                          'iarf-network',
                                      )
                            }
                        />
                    ) : (
                        <div>
                            <div className="@container rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                                <div className="flex flex-wrap items-start gap-4">
                                    <label className="min-w-0 flex-1 text-xs font-bold uppercase tracking-wide text-gray-500">
                                        {__('Title', 'iarf-network')}
                                        <input
                                            value={selected.title}
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    title: event.target.value,
                                                })
                                            }
                                            className="mt-1 w-full rounded-xl border border-gray-300 px-4 py-3 text-lg font-bold normal-case tracking-normal text-gray-900"
                                        />
                                    </label>
                                    <label className="text-xs font-bold uppercase tracking-wide text-gray-500">
                                        {__('Type', 'iarf-network')}
                                        <select
                                            value={selected.assessment_type}
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    assessment_type: event.target
                                                        .value as AssessmentType,
                                                })
                                            }
                                            className="mt-1 block rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm normal-case"
                                        >
                                            <option value="quiz">
                                                {__('Quiz', 'iarf-network')}
                                            </option>
                                            <option value="test">
                                                {__('Test', 'iarf-network')}
                                            </option>
                                            <option value="assignment">
                                                {__('Assignment', 'iarf-network')}
                                            </option>
                                        </select>
                                    </label>
                                </div>
                                <label className="mt-4 block text-xs font-bold uppercase tracking-wide text-gray-500">
                                    {__('Instructions', 'iarf-network')}
                                    <textarea
                                        value={selected.instructions}
                                        onChange={(event) =>
                                            setSelected({
                                                ...selected,
                                                instructions: event.target.value,
                                            })
                                        }
                                        rows={3}
                                        className="mt-1 w-full rounded-xl border border-gray-300 p-3 text-sm font-normal normal-case tracking-normal"
                                    />
                                </label>
                                <div className="mt-4 grid grid-cols-1 gap-3 rounded-xl bg-gray-50 p-4 @md:grid-cols-2 @2xl:grid-cols-3">
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Evaluation', 'iarf-network')}
                                        <select
                                            value={evaluationMode}
                                            onChange={(event) =>
                                                setEvaluationMode(
                                                    event.target.value as AssessmentEvaluationMode,
                                                )
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                        >
                                            <option value="graded">
                                                {__('Graded (points)', 'iarf-network')}
                                            </option>
                                            <option value="pass_fail">
                                                {__('Simple pass/fail', 'iarf-network')}
                                            </option>
                                        </select>
                                    </label>
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Attempts', 'iarf-network')}
                                        <input
                                            type="number"
                                            min={1}
                                            max={100}
                                            value={selected.settings.attempt_policy.max_attempts}
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    settings: {
                                                        ...selected.settings,
                                                        attempt_policy: {
                                                            ...selected.settings.attempt_policy,
                                                            max_attempts: Number(
                                                                event.target.value,
                                                            ),
                                                        },
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                        />
                                    </label>
                                    {(!passFail || !hasManualItems) && (
                                        <label className="text-xs font-bold text-gray-600">
                                            {passFail
                                                ? __('Auto-pass threshold %', 'iarf-network')
                                                : __('Passing %', 'iarf-network')}
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                value={
                                                    selected.settings.attempt_policy.passing_percent
                                                }
                                                onChange={(event) =>
                                                    setSelected({
                                                        ...selected,
                                                        settings: {
                                                            ...selected.settings,
                                                            attempt_policy: {
                                                                ...selected.settings.attempt_policy,
                                                                passing_percent: Number(
                                                                    event.target.value,
                                                                ),
                                                            },
                                                        },
                                                    })
                                                }
                                                className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                            />
                                        </label>
                                    )}
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Time limit (minutes)', 'iarf-network')}
                                        <input
                                            type="number"
                                            min={0}
                                            max={1440}
                                            value={
                                                selected.settings.attempt_policy.time_limit_minutes
                                            }
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    settings: {
                                                        ...selected.settings,
                                                        attempt_policy: {
                                                            ...selected.settings.attempt_policy,
                                                            time_limit_minutes: Number(
                                                                event.target.value,
                                                            ),
                                                        },
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                        />
                                    </label>
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Feedback', 'iarf-network')}
                                        <select
                                            value={selected.settings.attempt_policy.feedback_mode}
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    settings: {
                                                        ...selected.settings,
                                                        attempt_policy: {
                                                            ...selected.settings.attempt_policy,
                                                            feedback_mode: event.target.value as
                                                                | 'never'
                                                                | 'after_submission'
                                                                | 'after_grading',
                                                        },
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                        >
                                            <option value="never">
                                                {__('Never', 'iarf-network')}
                                            </option>
                                            <option value="after_submission">
                                                {__('After submission', 'iarf-network')}
                                            </option>
                                            <option value="after_grading">
                                                {__('After grading', 'iarf-network')}
                                            </option>
                                        </select>
                                    </label>
                                </div>
                                {passFail && (
                                    <p className="mt-3 rounded-xl bg-violet-50 px-4 py-3 text-xs leading-5 text-violet-800">
                                        {hasManualItems
                                            ? __(
                                                  'A course grader reviews the submitted work and records one clear Pass or Not passed decision. Points and rubrics are not used.',
                                                  'iarf-network',
                                              )
                                            : __(
                                                  'Automatically scored questions count equally. The threshold decides Pass or Not passed; participants do not see a numeric grade.',
                                                  'iarf-network',
                                              )}
                                    </p>
                                )}
                                <div className="mt-4 flex flex-wrap items-center gap-4 text-xs font-semibold text-gray-600">
                                    <label>
                                        <input
                                            type="checkbox"
                                            checked={selected.settings.attempt_policy.shuffle_items}
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    settings: {
                                                        ...selected.settings,
                                                        attempt_policy: {
                                                            ...selected.settings.attempt_policy,
                                                            shuffle_items: event.target.checked,
                                                        },
                                                    },
                                                })
                                            }
                                            className="mr-2"
                                        />
                                        {__('Shuffle items', 'iarf-network')}
                                    </label>
                                    <label>
                                        <input
                                            type="checkbox"
                                            checked={
                                                selected.settings.attempt_policy.shuffle_options
                                            }
                                            onChange={(event) =>
                                                setSelected({
                                                    ...selected,
                                                    settings: {
                                                        ...selected.settings,
                                                        attempt_policy: {
                                                            ...selected.settings.attempt_policy,
                                                            shuffle_options: event.target.checked,
                                                        },
                                                    },
                                                })
                                            }
                                            className="mr-2"
                                        />
                                        {__('Shuffle options', 'iarf-network')}
                                    </label>
                                </div>
                            </div>

                            <div className="mt-4 space-y-4">
                                {selected.items.map((item, index) => (
                                    <ItemEditor
                                        key={item.item_uuid || `${item.item_type}-${item.prompt}`}
                                        item={item}
                                        index={index}
                                        showPoints={!passFail}
                                        onChange={(next) => updateItem(index, next)}
                                        onRemove={() =>
                                            setSelected({
                                                ...selected,
                                                settings: {
                                                    ...selected.settings,
                                                    rubric: (selected.settings.rubric || []).filter(
                                                        (criterion) =>
                                                            criterion.item_uuid !== item.item_uuid,
                                                    ),
                                                },
                                                items: selected.items.filter(
                                                    (_, currentIndex) => currentIndex !== index,
                                                ),
                                            })
                                        }
                                        onMove={(offset) => moveItem(index, offset)}
                                    />
                                ))}
                            </div>
                            <button
                                type="button"
                                onClick={() =>
                                    setSelected({
                                        ...selected,
                                        items: [...selected.items, newChoiceItem()],
                                    })
                                }
                                className="mt-4 flex w-full items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-gray-300 py-4 text-sm font-bold text-gray-500 hover:border-primary hover:text-primary"
                            >
                                <Icon name="plus" /> {__('Add item', 'iarf-network')}
                            </button>
                            {!passFail && (
                                <RubricEditor
                                    items={selected.items}
                                    criteria={selected.settings.rubric || []}
                                    onChange={(rubric) =>
                                        setSelected({
                                            ...selected,
                                            settings: { ...selected.settings, rubric },
                                        })
                                    }
                                />
                            )}

                            {assessmentsQuery.data?.accepts_files === false &&
                                selected.items.some(
                                    (item) => item.item_type === 'file_submission',
                                ) && (
                                    <div className="mt-4">
                                        <Notice
                                            tone="amber"
                                            title={__(
                                                'This site cannot take files yet',
                                                'iarf-network',
                                            )}
                                        >
                                            {__(
                                                'Files from learners have to be checked for viruses, and no scanner is set up here. Until an administrator adds one, learners cannot hand in files, and a course with an assignment that asks for them cannot be published.',
                                                'iarf-network',
                                            )}
                                        </Notice>
                                    </div>
                                )}

                            {!!selected.validation?.length && (
                                <div className="mt-4 space-y-2">
                                    {selected.validation.map((issue) => (
                                        <Notice
                                            key={`${issue.path}-${issue.code}`}
                                            tone="red"
                                            title={issue.message}
                                        >
                                            <code className="text-xs">{issue.path}</code>
                                        </Notice>
                                    ))}
                                </div>
                            )}
                            <div className="sticky bottom-0 mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 bg-gray-50/95 p-4 backdrop-blur">
                                <button
                                    type="button"
                                    onClick={async () => {
                                        if (
                                            await confirmDialog({
                                                title: __(
                                                    'Retire this assessment?',
                                                    'iarf-network',
                                                ),
                                                message: __(
                                                    'It will disappear from future course revisions. Existing published attempts and grading records remain intact.',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: __(
                                                    'Retire assessment',
                                                    'iarf-network',
                                                ),
                                                tone: 'danger',
                                            })
                                        )
                                            deleteMutation.mutate(selected);
                                    }}
                                    className="inline-flex items-center gap-1.5 text-sm font-bold text-red-600 hover:underline"
                                >
                                    <Icon name="trash" /> {__('Retire', 'iarf-network')}
                                </button>
                                <div className="flex flex-wrap justify-end gap-2">
                                    <button
                                        type="button"
                                        onClick={openPreview}
                                        disabled={
                                            saveMutation.isPending ||
                                            (selected.settings.rubric || []).some(aboveMaximum)
                                        }
                                        className="inline-flex items-center gap-1.5 rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 disabled:opacity-50"
                                    >
                                        <Icon name="eye" />{' '}
                                        {dirty
                                            ? __('Save and preview', 'iarf-network')
                                            : __('Preview as a learner', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setPlacementForm({ assessmentId: selected.id })
                                        }
                                        className="inline-flex items-center gap-1.5 rounded-xl border border-blue-200 bg-white px-4 py-2 text-sm font-bold text-primary"
                                    >
                                        <Icon name="map-marker-alt" />{' '}
                                        {__('Place activity', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => saveMutation.mutate()}
                                        disabled={
                                            saveMutation.isPending ||
                                            (selected.settings.rubric || []).some(aboveMaximum)
                                        }
                                        className="inline-flex items-center gap-1.5 rounded-xl bg-primary px-5 py-2 text-sm font-bold text-white shadow disabled:opacity-50"
                                    >
                                        <Icon name="save" />{' '}
                                        {saveMutation.isPending
                                            ? __('Saving…', 'iarf-network')
                                            : __('Save assessment', 'iarf-network')}
                                    </button>
                                </div>
                            </div>
                        </div>
                    )}
                </main>

                <PlacementPanel
                    course={course}
                    courseRevision={courseRevision}
                    onRevision={onRevision}
                    placements={placements}
                    loaded={placementsQuery.isSuccess}
                    assessmentId={selected?.id ?? 0}
                    form={placementForm}
                    onForm={setPlacementForm}
                />
            </div>
        </div>
    );
}
