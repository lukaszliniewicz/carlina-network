import { Button } from '@/shared/components/ui';
import type { CompiledField, FieldCondition } from '../../fields/schema';
import { firstCondition, inputClass } from './conditionEditorModel';
import { __ } from '@/shared/i18n/wordpress';
type LeafCondition = Extract<FieldCondition, { item_id: string }>;
interface Props {
    condition: LeafCondition;
    sources: CompiledField[];
    onChange: (condition: FieldCondition | undefined) => void;
    disabled: boolean;
    depth: number;
}
export default function ConditionLeafEditor({
    condition,
    sources,
    onChange,
    disabled,
    depth,
}: Props) {
    const source = sources.find((item) => item.id === condition.item_id);
    const presence = condition.op === 'answered' || condition.op === 'not_answered';
    const value = 'value' in condition ? condition.value : '';
    const updateValue = (nextValue: string | number | boolean) => {
        if (condition.op === 'answered' || condition.op === 'not_answered') return;
        if (condition.op === 'contains' || condition.op === 'not_contains') {
            onChange({ item_id: condition.item_id, op: condition.op, value: String(nextValue) });
        } else if (condition.op === 'eq' || condition.op === 'neq') {
            onChange({ item_id: condition.item_id, op: condition.op, value: nextValue });
        }
    };
    return (
        <div className="space-y-2 rounded-lg border border-gray-200 p-3">
            <label className="block text-xs font-medium text-gray-600">
                {__('Answer to', 'iarf-network')}
                <select
                    aria-label={__('Condition field', 'iarf-network')}
                    value={condition.item_id}
                    disabled={disabled}
                    onChange={(event) => {
                        const next = sources.find((item) => item.id === event.target.value);
                        if (next) onChange(firstCondition(next));
                    }}
                    className={inputClass}
                >
                    {!source && (
                        <option value={condition.item_id}>
                            {__('Unavailable field', 'iarf-network')}
                        </option>
                    )}
                    {sources.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.label}
                        </option>
                    ))}
                </select>
            </label>
            <label className="block text-xs font-medium text-gray-600">
                {__('Comparison', 'iarf-network')}
                <select
                    aria-label={__('Condition comparison', 'iarf-network')}
                    value={condition.op}
                    disabled={disabled}
                    className={inputClass}
                    onChange={(event) => {
                        const op = event.target.value;
                        if (op === 'answered' || op === 'not_answered')
                            onChange({ item_id: condition.item_id, op });
                        else if (source) {
                            const initial = firstCondition(source);
                            const nextValue =
                                'value' in condition
                                    ? condition.value
                                    : 'value' in initial
                                      ? initial.value
                                      : '';
                            if (op === 'contains' || op === 'not_contains')
                                onChange({
                                    item_id: condition.item_id,
                                    op,
                                    value: String(nextValue),
                                });
                            else if (op === 'eq' || op === 'neq')
                                onChange({ item_id: condition.item_id, op, value: nextValue });
                        }
                    }}
                >
                    {source?.value_kind === 'multi_choice' ? (
                        <>
                            <option value="contains">{__('Includes', 'iarf-network')}</option>
                            <option value="not_contains">
                                {__('Does not include', 'iarf-network')}
                            </option>
                        </>
                    ) : (
                        <>
                            <option value="eq">{__('Equals', 'iarf-network')}</option>
                            <option value="neq">{__('Is not', 'iarf-network')}</option>
                        </>
                    )}
                    <option value="answered">{__('Is answered', 'iarf-network')}</option>
                    <option value="not_answered">{__('Is not answered', 'iarf-network')}</option>
                </select>
            </label>
            {!presence && (
                <>
                    {source?.value_kind === 'boolean' ? (
                        <select
                            aria-label={__('Condition value', 'iarf-network')}
                            value={String(value)}
                            disabled={disabled}
                            onChange={(event) => updateValue(event.target.value === 'true')}
                            className={inputClass}
                        >
                            <option value="true">{__('Yes', 'iarf-network')}</option>
                            <option value="false">{__('No', 'iarf-network')}</option>
                        </select>
                    ) : source?.choices.length ? (
                        <select
                            aria-label={__('Condition value', 'iarf-network')}
                            value={String(value)}
                            disabled={disabled}
                            onChange={(event) => updateValue(event.target.value)}
                            className={inputClass}
                        >
                            <option value="">{__('Choose an answer', 'iarf-network')}</option>
                            {source.choices.map((choice) => (
                                <option key={choice.value} value={choice.value}>
                                    {choice.label}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <input
                            aria-label={__('Condition value', 'iarf-network')}
                            type={
                                source?.value_kind === 'number'
                                    ? 'number'
                                    : source?.value_kind === 'date'
                                      ? 'date'
                                      : 'text'
                            }
                            value={
                                source?.value_kind === 'date'
                                    ? String(value).slice(0, 10)
                                    : String(value)
                            }
                            disabled={disabled}
                            onChange={(event) =>
                                updateValue(
                                    source?.value_kind === 'number' && event.target.value !== ''
                                        ? Number(event.target.value)
                                        : event.target.value,
                                )
                            }
                            className={inputClass}
                        />
                    )}
                </>
            )}
            <div className="flex flex-wrap gap-2">
                <Button size="sm" disabled={disabled} onClick={() => onChange(undefined)}>
                    {__('Remove condition', 'iarf-network')}
                </Button>
                {depth < 3 && (
                    <Button
                        size="sm"
                        disabled={disabled || !sources.length}
                        onClick={() => onChange({ all: [condition, firstCondition(sources[0])] })}
                    >
                        {__('Add a condition group', 'iarf-network')}
                    </Button>
                )}
            </div>
        </div>
    );
}
