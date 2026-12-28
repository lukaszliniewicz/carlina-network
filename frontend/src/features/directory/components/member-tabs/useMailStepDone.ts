import { useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { FIRST_STEPS_KEY, markFirstStep } from '@/api/firstSteps';

/** A new member who has seen the mail settings has done that first step, whatever they chose. */
export function useMailStepDone(): void {
    const queryClient = useQueryClient();
    useEffect(() => {
        if (!window.IARF_Settings?.first_steps) return;
        void markFirstStep('email')
            .then((steps) => queryClient.setQueryData(FIRST_STEPS_KEY, steps))
            // The step stays open and the next visit marks it.
            .catch(() => undefined);
    }, [queryClient]);
}
