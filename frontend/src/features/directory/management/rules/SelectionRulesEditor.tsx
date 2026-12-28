import { Button, TextField } from '@/shared/components/ui';
import type { CompiledField, SelectionRules } from '../../fields/schema';
import ConditionEditor from '../ConditionEditor';
import { firstCondition } from './conditionEditorModel';
import { __, sprintf } from '@/shared/i18n/wordpress';

/* eslint-disable @eslint-react/no-array-index-key -- Rule rows have no independent stored IDs; positional identity preserves focused edits. */

interface Props {
    field: CompiledField;
    rules: SelectionRules | undefined;
    sources: CompiledField[];
    disabled: boolean;
    onChange: (rules: SelectionRules | undefined) => void;
}

export default function SelectionRulesEditor({
    field,
    rules = {},
    sources,
    disabled,
    onChange,
}: Props) {
    if (!field.choices.length) return null;
    const groups = rules.exclusive_groups ?? [];
    const exclusions = rules.exclude_when ?? [];
    const selectClass = 'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';
    return (
        <fieldset disabled={disabled} className="space-y-5 border-t border-gray-200 pt-5">
            <legend className="text-sm font-semibold text-gray-900">
                {__('Selection rules', 'iarf-network')}
            </legend>
            {field.value_kind === 'multi_choice' && (
                <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {(['min', 'max'] as const).map((key) => (
                            <label key={key} className="space-y-2 text-sm font-medium">
                                {key === 'min'
                                    ? __('Minimum selections', 'iarf-network')
                                    : __('Maximum selections', 'iarf-network')}
                                <TextField
                                    type="number"
                                    min={0}
                                    max={field.choices.length}
                                    step={1}
                                    value={rules[key] ?? ''}
                                    onChange={(event) =>
                                        onChange({
                                            ...rules,
                                            [key]:
                                                event.target.value === ''
                                                    ? null
                                                    : Number(event.target.value),
                                        })
                                    }
                                />
                            </label>
                        ))}
                    </div>
                    <p className="text-sm font-medium text-gray-800">
                        {__("Answers that can't be chosen together", 'iarf-network')}
                    </p>
                    <p className="text-xs leading-relaxed text-gray-600">
                        {__(
                            'A person can tick only one answer from each set. Ticking another answer from the same set unticks the first and tells them why.',
                            'iarf-network',
                        )}
                    </p>
                    {groups.map((group, index) => (
                        <fieldset
                            key={index}
                            className="space-y-2 rounded-lg border border-gray-200 p-3"
                        >
                            <legend className="px-1 text-xs font-semibold text-gray-700">
                                {sprintf(__('Set %1$s', 'iarf-network'), index + 1)}
                            </legend>
                            <div className="grid gap-1 sm:grid-cols-2">
                                {field.choices.map((choice) => (
                                    <label
                                        key={choice.value}
                                        className="flex items-center gap-2 text-sm text-gray-800"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={group.includes(choice.value)}
                                            onChange={(event) =>
                                                onChange({
                                                    ...rules,
                                                    exclusive_groups: groups.map(
                                                        (entry, position) =>
                                                            position === index
                                                                ? field.choices
                                                                      .map((item) => item.value)
                                                                      .filter((value) =>
                                                                          value === choice.value
                                                                              ? event.target.checked
                                                                              : entry.includes(
                                                                                    value,
                                                                                ),
                                                                      )
                                                                : entry,
                                                    ),
                                                })
                                            }
                                        />
                                        {choice.label}
                                    </label>
                                ))}
                            </div>
                            {group.length < 2 && (
                                <p className="text-xs text-amber-800">
                                    {__('Tick at least two answers.', 'iarf-network')}
                                </p>
                            )}
                            <Button
                                size="sm"
                                onClick={() =>
                                    onChange({
                                        ...rules,
                                        exclusive_groups: groups.filter(
                                            (_, position) => position !== index,
                                        ),
                                    })
                                }
                            >
                                {sprintf(__('Remove set %1$s', 'iarf-network'), index + 1)}
                            </Button>
                        </fieldset>
                    ))}
                    <Button
                        size="sm"
                        disabled={groups.length >= 32 || field.choices.length < 2}
                        onClick={() => onChange({ ...rules, exclusive_groups: [...groups, []] })}
                    >
                        {__('Add a set', 'iarf-network')}
                    </Button>
                </>
            )}
            <p className="text-xs leading-relaxed text-gray-600">
                {__(
                    'Make choices unavailable when another answer meets a condition.',
                    'iarf-network',
                )}
            </p>
            {exclusions.map((rule, index) => (
                <section
                    key={index}
                    aria-label={sprintf(__('Choice exclusion %1$s', 'iarf-network'), index + 1)}
                    className="space-y-3 rounded-lg border border-gray-200 p-3"
                >
                    <label className="block text-sm font-medium">
                        {__('Unavailable choices', 'iarf-network')}
                        <select
                            aria-label={sprintf(
                                __('Excluded choices %1$s', 'iarf-network'),
                                index + 1,
                            )}
                            multiple
                            value={rule.values}
                            className={selectClass}
                            onChange={(event) =>
                                onChange({
                                    ...rules,
                                    exclude_when: exclusions.map((entry, position) =>
                                        position === index
                                            ? {
                                                  ...entry,
                                                  values: Array.from(
                                                      event.target.selectedOptions,
                                                      (option) => option.value,
                                                  ),
                                              }
                                            : entry,
                                    ),
                                })
                            }
                        >
                            {field.choices.map((choice) => (
                                <option key={choice.value} value={choice.value}>
                                    {choice.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <ConditionEditor
                        condition={rule.when}
                        sources={sources}
                        disabled={disabled}
                        onChange={(when) =>
                            onChange({
                                ...rules,
                                exclude_when: when
                                    ? exclusions.map((entry, position) =>
                                          position === index ? { ...entry, when } : entry,
                                      )
                                    : exclusions.filter((_, position) => position !== index),
                            })
                        }
                    />
                    <Button
                        size="sm"
                        onClick={() =>
                            onChange({
                                ...rules,
                                exclude_when: exclusions.filter(
                                    (_, position) => position !== index,
                                ),
                            })
                        }
                    >
                        {__('Remove exclusion', 'iarf-network')}
                    </Button>
                </section>
            ))}
            <Button
                size="sm"
                disabled={!sources.length || exclusions.length >= 32}
                onClick={() =>
                    sources[0] &&
                    onChange({
                        ...rules,
                        exclude_when: [
                            ...exclusions,
                            { values: [field.choices[0].value], when: firstCondition(sources[0]) },
                        ],
                    })
                }
            >
                {__('Add conditional exclusion', 'iarf-network')}
            </Button>
        </fieldset>
    );
}
