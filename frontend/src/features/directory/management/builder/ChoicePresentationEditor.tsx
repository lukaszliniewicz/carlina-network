import { useId } from 'react';
import { Button, TextField } from '@/shared/components/ui';
import type { CompiledField, ItemPresentation } from '../../fields/schema';
import {
    LINK_HINT,
    assignChoiceGroup,
    copyProblem,
    setChoiceDescription,
    staleChoiceValues,
    textareaClass,
    updateChoiceGroups,
    withoutStaleChoices,
} from './registrationBuilderModel';
import { __, sprintf } from '@/shared/i18n/wordpress';

/* eslint-disable @eslint-react/no-array-index-key -- Groups have no stored IDs; position is their identity while editing. */

interface Props {
    field: CompiledField;
    presentation: ItemPresentation;
    disabled: boolean;
    onChange: (presentation: ItemPresentation) => void;
}

/** Groups and per-answer descriptions for one question, stored with the form draft. */
export default function ChoicePresentationEditor({
    field,
    presentation,
    disabled,
    onChange,
}: Props) {
    const id = useId();
    const order = field.choices.map((choice) => choice.value);
    const groups = presentation.choice_groups ?? [];
    const descriptions = new Map(
        (presentation.choice_descriptions ?? []).map((entry) => [entry.value, entry.description]),
    );
    const stale = staleChoiceValues(presentation, order);
    const groupName = (index: number) => groups[index]?.title.trim() || `Group ${index + 1}`;
    const updateGroup = (index: number, patch: Partial<(typeof groups)[number]>) =>
        onChange(
            updateChoiceGroups(presentation, (current) =>
                current.map((group, position) =>
                    position === index ? { ...group, ...patch } : group,
                ),
            ),
        );
    const moveGroup = (index: number, direction: -1 | 1) =>
        onChange(
            updateChoiceGroups(presentation, (current) => {
                const next = [...current];
                [next[index], next[index + direction]] = [next[index + direction], next[index]];
                return next;
            }),
        );

    return (
        <fieldset disabled={disabled} className="space-y-5 border-t border-gray-200 pt-5">
            <legend className="text-sm font-semibold text-gray-900">
                {__('Answer groups and descriptions', 'iarf-network')}
            </legend>
            <p className="text-xs leading-relaxed text-gray-600">
                {__(
                    'These show when the answers appear as tiles or checkboxes. In a dropdown, group titles become headings and descriptions are left out.',
                    'iarf-network',
                )}
            </p>

            <div className="space-y-3">
                <p className="text-sm font-medium text-gray-800">{__('Groups', 'iarf-network')}</p>
                {!groups.length && (
                    <p className="text-xs text-gray-600">
                        {__('No groups. All answers are shown together.', 'iarf-network')}
                    </p>
                )}
                {groups.map((group, index) => {
                    const titleId = `${id}-group-${index}-title`;
                    const titleProblem = group.title.trim()
                        ? copyProblem(group.title, 120, 'refused')
                        : __('Enter a title for this group.', 'iarf-network');
                    const descriptionProblem = copyProblem(group.description, 500);
                    return (
                        <section
                            key={index}
                            aria-label={sprintf(__('Answer group %1$s', 'iarf-network'), index + 1)}
                            className="space-y-3 rounded-lg border border-gray-200 p-3"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="text-xs font-semibold text-gray-600">
                                    {sprintf(__('Group %1$s', 'iarf-network'), index + 1)}
                                </p>
                                <div className="flex gap-1">
                                    <Button
                                        size="xs"
                                        aria-label={sprintf(
                                            __('Move %1$s up', 'iarf-network'),
                                            groupName(index),
                                        )}
                                        disabled={index === 0}
                                        onClick={() => moveGroup(index, -1)}
                                    >
                                        ↑
                                    </Button>
                                    <Button
                                        size="xs"
                                        aria-label={sprintf(
                                            __('Move %1$s down', 'iarf-network'),
                                            groupName(index),
                                        )}
                                        disabled={index === groups.length - 1}
                                        onClick={() => moveGroup(index, 1)}
                                    >
                                        ↓
                                    </Button>
                                    <Button
                                        size="xs"
                                        aria-label={sprintf(
                                            __('Remove %1$s', 'iarf-network'),
                                            groupName(index),
                                        )}
                                        onClick={() =>
                                            onChange(
                                                updateChoiceGroups(presentation, (current) =>
                                                    current.filter(
                                                        (_, position) => position !== index,
                                                    ),
                                                ),
                                            )
                                        }
                                    >
                                        {__('Remove', 'iarf-network')}
                                    </Button>
                                </div>
                            </div>
                            <label
                                htmlFor={titleId}
                                className="block text-xs font-medium text-gray-700"
                            >
                                {__('Title', 'iarf-network')}
                            </label>
                            <TextField
                                id={titleId}
                                value={group.title}
                                maxLength={120}
                                aria-invalid={!!titleProblem}
                                aria-describedby={titleProblem ? `${titleId}-problem` : undefined}
                                onChange={(event) =>
                                    updateGroup(index, { title: event.target.value })
                                }
                            />
                            {titleProblem && (
                                <p id={`${titleId}-problem`} className="text-xs text-red-700">
                                    {titleProblem}
                                </p>
                            )}
                            <label className="block text-xs font-medium text-gray-700">
                                {__('Description (optional)', 'iarf-network')}
                                <textarea
                                    value={group.description}
                                    maxLength={500}
                                    rows={2}
                                    aria-invalid={!!descriptionProblem}
                                    aria-describedby={
                                        descriptionProblem
                                            ? `${id}-group-${index}-description-problem`
                                            : undefined
                                    }
                                    onChange={(event) =>
                                        updateGroup(index, { description: event.target.value })
                                    }
                                    className={textareaClass}
                                />
                            </label>
                            {descriptionProblem && (
                                <p
                                    id={`${id}-group-${index}-description-problem`}
                                    className="text-xs text-red-700"
                                >
                                    {descriptionProblem}
                                </p>
                            )}
                            {!group.values.some((value) => order.includes(value)) && (
                                <p className="text-xs text-amber-800">
                                    {__(
                                        'Choose this group for at least one answer below. A group without answers cannot be saved.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                        </section>
                    );
                })}
                <Button
                    size="sm"
                    disabled={groups.length >= 8}
                    onClick={() =>
                        onChange(
                            updateChoiceGroups(presentation, (current) => [
                                ...current,
                                { title: '', description: '', values: [] },
                            ]),
                        )
                    }
                >
                    {__('Add group', 'iarf-network')}
                </Button>
            </div>

            <div className="space-y-3">
                <p className="text-sm font-medium text-gray-800">{__('Answers', 'iarf-network')}</p>
                <ol className="m-0 list-none space-y-3 p-0">
                    {field.choices.map((choice, choiceIndex) => {
                        const description = descriptions.get(choice.value) ?? '';
                        const groupIndex = groups.findIndex((group) =>
                            group.values.includes(choice.value),
                        );
                        const problem = copyProblem(description, 500);
                        const problemId = `${id}-answer-${choiceIndex}-problem`;
                        return (
                            <li
                                key={choice.value}
                                className="space-y-2 rounded-lg border border-gray-200 p-3"
                            >
                                <p className="text-sm font-medium text-gray-900">{choice.label}</p>
                                {groups.length > 0 && (
                                    <label className="block text-xs font-medium text-gray-700">
                                        {__('Group', 'iarf-network')}
                                        <select
                                            aria-label={sprintf(
                                                __('Group for %1$s', 'iarf-network'),
                                                choice.label,
                                            )}
                                            value={groupIndex < 0 ? '' : String(groupIndex)}
                                            onChange={(event) =>
                                                onChange(
                                                    assignChoiceGroup(
                                                        presentation,
                                                        choice.value,
                                                        event.target.value === ''
                                                            ? null
                                                            : Number(event.target.value),
                                                        order,
                                                    ),
                                                )
                                            }
                                            className={textareaClass}
                                        >
                                            <option value="">
                                                {__(
                                                    'No group (shown after the groups)',
                                                    'iarf-network',
                                                )}
                                            </option>
                                            {groups.map((_, index) => (
                                                <option key={index} value={String(index)}>
                                                    {groupName(index)}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                )}
                                <label className="block text-xs font-medium text-gray-700">
                                    {__('Description (optional)', 'iarf-network')}
                                    <textarea
                                        aria-label={sprintf(
                                            __('Description for %1$s', 'iarf-network'),
                                            choice.label,
                                        )}
                                        value={description}
                                        maxLength={500}
                                        rows={2}
                                        aria-invalid={!!problem}
                                        aria-describedby={problem ? problemId : undefined}
                                        onChange={(event) =>
                                            onChange(
                                                setChoiceDescription(
                                                    presentation,
                                                    choice.value,
                                                    event.target.value,
                                                    order,
                                                ),
                                            )
                                        }
                                        className={textareaClass}
                                    />
                                </label>
                                {problem && (
                                    <p id={problemId} className="text-xs text-red-700">
                                        {problem}
                                    </p>
                                )}
                            </li>
                        );
                    })}
                </ol>
                <p className="text-xs leading-relaxed text-gray-600">{LINK_HINT}</p>
            </div>

            {stale.length > 0 && (
                <div className="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                    <p>
                        {sprintf(
                            __(
                                'Some groups or descriptions refer to answers this question no longer offers (%s). The form ignores them.',
                                'iarf-network',
                            ),
                            stale.join(', '),
                        )}
                    </p>
                    <Button
                        size="sm"
                        onClick={() => onChange(withoutStaleChoices(presentation, order))}
                    >
                        {__('Remove them', 'iarf-network')}
                    </Button>
                </div>
            )}
        </fieldset>
    );
}
