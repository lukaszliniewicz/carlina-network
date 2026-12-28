import type { AssessmentPreviewResult } from '@/api';
import Icon from '@/shared/components/Icon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

type Outcome = AssessmentPreviewResult['items'][number];

const look = (): Record<Outcome['outcome'], { text: string; icon: string; tone: string }> => ({
    right: {
        text: __('Right', 'iarf-network'),
        icon: 'check-circle',
        tone: 'bg-emerald-50 text-emerald-900',
    },
    wrong: {
        text: __('Wrong', 'iarf-network'),
        icon: 'times-circle',
        tone: 'bg-red-50 text-red-800',
    },
    unanswered: {
        text: __('Not answered', 'iarf-network'),
        icon: 'minus',
        tone: 'bg-gray-100 text-gray-700',
    },
    person: {
        text: __('A person grades this answer.', 'iarf-network'),
        icon: 'user',
        tone: 'bg-violet-50 text-violet-900',
    },
});

/** How one answer of a preview was scored. */
export function OutcomeLine({ outcome, showPoints }: { outcome: Outcome; showPoints: boolean }) {
    const { text, icon, tone } = look()[outcome.outcome];
    return (
        <p
            className={`mt-2 flex items-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold ${tone}`}
        >
            <Icon name={icon} /> {text}
            {showPoints && outcome.outcome !== 'person' && (
                <span className="ml-auto font-normal">
                    {sprintf(
                        /* translators: 1: points earned, 2: points available. */
                        _n(
                            '%1$s/%2$s point',
                            '%1$s/%2$s points',
                            Number(outcome.points_possible),
                            'iarf-network',
                        ),
                        outcome.points,
                        outcome.points_possible,
                    )}
                </span>
            )}
        </p>
    );
}
