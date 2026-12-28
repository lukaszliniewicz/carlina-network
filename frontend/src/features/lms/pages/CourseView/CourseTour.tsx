import { useEffect, useRef } from 'react';
import { Joyride, STATUS, type Step } from 'react-joyride';
import { __, _x } from '@/shared/i18n/wordpress';
import { tourStepEnd } from './courseTourEvents';

export default function CourseTour({
    steps,
    stepIndex,
    onFinish,
    onStepChange,
}: {
    steps: Step[];
    stepIndex: number;
    onFinish: () => void;
    onStepChange: (index: number) => void;
}) {
    /* translators: keep {current} and {total}; they become the step number and the number of steps. */
    const nextWithProgress = __('Next ({current} of {total})', 'iarf-network');
    // The step whose end has been passed on; cleared when the page moves the tour on.
    const endedStepRef = useRef<number | null>(null);
    useEffect(() => {
        endedStepRef.current = null;
    }, [stepIndex]);
    return (
        <Joyride
            steps={steps}
            run
            stepIndex={stepIndex}
            continuous
            scrollToFirstStep
            onEvent={({ action, index, status, type, lifecycle }) => {
                if (status === STATUS.FINISHED || status === STATUS.SKIPPED) {
                    onFinish();
                    return;
                }
                const direction = tourStepEnd({ type, action, lifecycle });
                if (direction === null || endedStepRef.current === index) return;
                endedStepRef.current = index;
                onStepChange(index + direction);
            }}
            locale={{
                back: __('Back', 'iarf-network'),
                close: __('Close', 'iarf-network'),
                last: _x('Last', 'guided tour button on the final step', 'iarf-network'),
                next: __('Next', 'iarf-network'),
                nextWithProgress,
                open: __('Open the dialog', 'iarf-network'),
                skip: __('Skip', 'iarf-network'),
            }}
            options={{
                buttons: ['back', 'skip', 'primary'],
                primaryColor: 'var(--iarf-ui-primary, #246FBD)',
                scrollOffset: 100,
                showProgress: true,
                zIndex: 10000,
            }}
        />
    );
}
