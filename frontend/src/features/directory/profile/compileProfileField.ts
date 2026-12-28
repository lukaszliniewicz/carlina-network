import type { XProfileField } from '@/api';
import type { CompiledField, FieldValue } from '../fields/schema';

export type EditableProfileField = XProfileField & { field_key: string };

export const isEditable = (field: XProfileField): field is EditableProfileField =>
    Boolean(field.field_key && field.value_kind && field.editable);

/** One profile field in the shape the shared form controls read. */
export const compileProfileField = (field: EditableProfileField): CompiledField => ({
    id: String(field.id),
    kind: 'profile',
    key: field.field_key,
    value_kind: field.value_kind!,
    label: field.name,
    help: field.description ?? '',
    required: field.is_required,
    native_required: field.is_required,
    when: null,
    required_when: null,
    widget: field.presentation?.widget ?? 'default',
    presentation: field.presentation ? { width: field.presentation.width } : undefined,
    choices: (field.options ?? [])
        .filter((option) => !field.retired_choices?.includes(option.value ?? option.name))
        .map((option) => ({ value: option.value ?? option.name, label: option.name })),
    constraints: field.validation ?? {},
});

export const savedChoices = (value: FieldValue): string[] =>
    Array.isArray(value) ? value : typeof value === 'string' && value !== '' ? [value] : [];
