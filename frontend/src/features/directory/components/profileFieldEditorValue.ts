import type { XProfileField, XProfileFieldValue } from '@/api';

export const profileFieldEditorValue = (
    field: XProfileField,
): Exclude<XProfileFieldValue, null> => {
    const value = field.raw_value ?? '';
    if (field.type === 'checkbox' || field.type === 'multiselectbox')
        return Array.isArray(value) ? value.map(String) : value === '' ? [] : [String(value)];
    // Native dates include midnight; date inputs accept the calendar date.
    // Keep the stored date independent of the browser's time zone.
    if (field.type === 'datebox')
        return typeof value === 'string'
            ? (value.match(/^(\d{4}-\d{2}-\d{2})(?: 00:00:00)?$/)?.[1] ?? '')
            : '';
    return value;
};
