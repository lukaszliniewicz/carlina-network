import { useState } from 'react';

/** Publishing intent survives tab changes within the keyed meeting workspace. */
export function useMeetingSettingsIntent(categoryId?: number) {
    const [republishSubject, setRepublishSubject] = useState('');
    const [publishCategoryOverride, setPublishCategoryOverride] = useState<string | null>(null);
    return {
        republishSubject,
        setRepublishSubject,
        publishCategoryId: publishCategoryOverride ?? (categoryId ? String(categoryId) : ''),
        setPublishCategoryOverride,
    };
}
