export interface LocalTimeContent {
    instant: string;
    sourceLocal: string;
    sourceTimezone: string;
}

export const getBrowserTimezone = (): string => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
};

export const validTimezone = (timezone: string): boolean => {
    try {
        new Intl.DateTimeFormat('en', { timeZone: timezone }).format(new Date());
        return true;
    } catch {
        return false;
    }
};

export const localTimeFromElement = (element: Element): LocalTimeContent | null => {
    const instant = element.getAttribute('datetime') || '';
    const sourceLocal = element.getAttribute('data-iarf-source-local') || '';
    const sourceTimezone = element.getAttribute('data-iarf-source-timezone') || '';

    if (
        !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(instant) ||
        !/^\d{2}-\d{2}-\d{4} \d{2}:\d{2}$/.test(sourceLocal) ||
        !validTimezone(sourceTimezone)
    ) {
        return null;
    }

    const parsedInstant = new Date(instant);
    if (Number.isNaN(parsedInstant.getTime())) return null;

    return { instant: parsedInstant.toISOString(), sourceLocal, sourceTimezone };
};
