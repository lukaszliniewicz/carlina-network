import { firstCondition, inputClass } from './rules/conditionEditorModel';
import ConditionLeafEditor from './rules/ConditionLeafEditor';
import { Button } from '@/shared/components/ui';
import type { CompiledField, FieldCondition } from '../fields/schema';
import { __ } from '@/shared/i18n/wordpress';

/* eslint-disable @eslint-react/no-array-index-key -- Conditions have no stored row IDs. These stateless rows keep positional identity so typing a condition value does not remount its input. */

interface ConditionEditorProps {
    condition: FieldCondition | undefined;
    sources: CompiledField[];
    onChange: (condition: FieldCondition | undefined) => void;
    disabled?: boolean;
    depth?: number;
}

export default function ConditionEditor({
    condition,
    sources,
    onChange,
    disabled = false,
    depth = 0,
}: ConditionEditorProps) {
    if (!condition)
        return (
            <Button
                size="sm"
                disabled={disabled || !sources.length}
                onClick={() => onChange(firstCondition(sources[0]))}
            >
                {__('Add condition', 'iarf-network')}
            </Button>
        );
    if ('all' in condition || 'any' in condition) {
        const mode = 'all' in condition ? 'all' : 'any';
        const children = 'all' in condition ? condition.all : condition.any;
        return (
            <div className="space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
                <div className="flex flex-wrap items-center gap-2">
                    <select
                        aria-label={__('Match condition group', 'iarf-network')}
                        value={mode}
                        disabled={disabled}
                        onChange={(event) =>
                            onChange(
                                event.target.value === 'all'
                                    ? { all: children }
                                    : { any: children },
                            )
                        }
                        className={inputClass}
                    >
                        <option value="all">
                            {__('All conditions must match', 'iarf-network')}
                        </option>
                        <option value="any">{__('Any condition may match', 'iarf-network')}</option>
                    </select>
                    <Button size="sm" disabled={disabled} onClick={() => onChange(undefined)}>
                        {__('Remove group', 'iarf-network')}
                    </Button>
                </div>
                {children.map((child, index) => (
                    <ConditionEditor
                        key={index}
                        condition={child}
                        sources={sources}
                        disabled={disabled}
                        depth={depth + 1}
                        onChange={(updated) => {
                            const next = updated
                                ? children.map((item, position) =>
                                      position === index ? updated : item,
                                  )
                                : children.filter((_, position) => position !== index);
                            onChange(
                                next.length
                                    ? mode === 'all'
                                        ? { all: next }
                                        : { any: next }
                                    : undefined,
                            );
                        }}
                    />
                ))}
                <Button
                    size="sm"
                    disabled={disabled || children.length >= 16 || !sources.length}
                    onClick={() =>
                        onChange(
                            mode === 'all'
                                ? { all: [...children, firstCondition(sources[0])] }
                                : { any: [...children, firstCondition(sources[0])] },
                        )
                    }
                >
                    {__('Add another condition', 'iarf-network')}
                </Button>
            </div>
        );
    }
    return (
        <ConditionLeafEditor
            condition={condition}
            sources={sources}
            onChange={onChange}
            disabled={disabled}
            depth={depth}
        />
    );
}
