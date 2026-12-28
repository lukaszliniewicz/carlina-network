import type { XProfileField } from '@/api/members';

/** Whether the person has answered this field. */
export const hasProfileValue = (field: XProfileField) => {
    const value = field.raw_value === undefined ? field.value : field.raw_value;
    const values = Array.isArray(value) ? value : [value];
    return values.some((item) => item !== null && String(item).trim() !== '');
};
