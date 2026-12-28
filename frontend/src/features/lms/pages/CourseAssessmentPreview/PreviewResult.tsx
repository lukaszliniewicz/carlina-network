import type { AssessmentPreviewResult } from '@/api';
import { __, sprintf } from '@/shared/i18n/wordpress';

/** The outcome of a checked preview. There is no verdict while a person has part of it to grade. */
export function PreviewResult({ result }: { result: AssessmentPreviewResult }) {
    const verdict =
        result.passed === null
            ? __('A person grades part of it, so there is no overall result yet.', 'iarf-network')
            : result.passed
              ? __('A learner with these answers would pass.', 'iarf-network')
              : __('A learner with these answers would not pass.', 'iarf-network');
    return (
        <div role="status" className="mb-4 rounded-xl bg-gray-50 p-4">
            <p className="text-2xl font-bold text-gray-900">
                {sprintf(
                    /* translators: 1: points earned, 2: points available. */
                    __('%1$s of %2$s', 'iarf-network'),
                    result.points_earned,
                    result.points_possible,
                )}
            </p>
            <p
                className={`mt-1 text-sm leading-5 ${result.passed === null ? 'text-gray-600' : result.passed ? 'text-emerald-800' : 'text-red-700'}`}
            >
                {verdict}
            </p>
        </div>
    );
}
