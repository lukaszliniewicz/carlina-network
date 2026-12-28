import type { XProfileField, XProfileFieldValue } from '@/api';

export const profileAppNames = ['WhatsApp', 'Signal', 'Telegram', 'Messenger'] as const;

export type ProfileAppName = (typeof profileAppNames)[number];

const fieldValueToList = (value: XProfileFieldValue): string[] => {
    if (Array.isArray(value)) return value.map(String);
    return value === null || value === '' ? [] : [String(value)];
};

const normalizeProfileAppName = (value: string): ProfileAppName | undefined => {
    const normalized = value.trim().toLocaleLowerCase();
    return profileAppNames.find((app) => app.toLocaleLowerCase() === normalized);
};

/** Whether a name is one of the four apps that have a brand mark. */
export const isProfileAppName = (value: string): value is ProfileAppName =>
    (profileAppNames as readonly string[]).includes(value);

/**
 * The apps a member has chosen, with no external destination inferred. The four known apps come first, in
 * their own order; any other choice the site offers is kept by its name, without a mark.
 */
export const getSelectedProfileApps = (field: XProfileField): string[] => {
    const values = [...fieldValueToList(field.value), ...fieldValueToList(field.raw_value ?? null)]
        .flatMap((value) => value.split(','))
        .map((value) => value.trim())
        .filter(Boolean);

    const known = profileAppNames.filter((app) =>
        values.some((value) => normalizeProfileAppName(value) === app),
    );
    const others = [...new Set(values.filter((value) => !normalizeProfileAppName(value)))];
    return [...known, ...others];
};
