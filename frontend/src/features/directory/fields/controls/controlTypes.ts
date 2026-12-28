import type { InputHTMLAttributes, ReactNode } from 'react';
import type { CompiledField, FieldValue } from '../schema';

export interface ChoiceOption {
    value: string;
    label: string;
}
export interface FieldControlProps {
    field: CompiledField;
    value: FieldValue | undefined;
    onChange: (value: FieldValue) => void;
    input: Pick<
        InputHTMLAttributes<HTMLInputElement>,
        'id' | 'name' | 'disabled' | 'required' | 'aria-invalid' | 'aria-describedby'
    >;
    label: ReactNode;
    /** Help for controls that render their own legend; others show it under the label. */
    help?: ReactNode;
    choices: ChoiceOption[];
    /** Disabled unless already selected: retired saved values and excluded choices. */
    unavailable: string[];
    /** The unavailable choices that another answer excludes, which get a reason. */
    excluded: string[];
    preview: boolean;
}
export type ChoiceControlKind = 'searchable' | 'tiles' | 'select';

/**
 * The control a choice list is drawn with. The control, the question above it and its help all
 * follow this one answer. A multiple choice is never drawn as the browser's multi-select box.
 */
export const choiceControlFor = (field: CompiledField, count: number): ChoiceControlKind => {
    if (['country_picker', 'searchable_select'].includes(field.widget) || count > 40)
        return 'searchable';
    if (['tiles', 'chips', 'checkboxes'].includes(field.widget)) return 'tiles';
    if (field.value_kind === 'multi_choice')
        return count <= 20 && field.widget !== 'select' ? 'tiles' : 'searchable';
    return 'select';
};
