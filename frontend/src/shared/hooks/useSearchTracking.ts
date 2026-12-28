import { useEffect, useState } from 'react';
import api from '@/api';

export function useSearchTracking(searchTerm: string, context: string = 'global'): void {
    const [debouncedTerm, setDebouncedTerm] = useState<string>(searchTerm);

    useEffect(() => {
        const handler = setTimeout(() => {
            setDebouncedTerm(searchTerm);
        }, 2000);
        return () => clearTimeout(handler);
    }, [searchTerm]);

    useEffect(() => {
        if (debouncedTerm && debouncedTerm.length >= 3) {
            api.post('iarf/v1/analytics/search', {
                term: debouncedTerm,
                context,
            }).catch(() => {});
        }
    }, [debouncedTerm, context]);
}
