import type { AssessmentRubricCriterion, AssessmentRubricScore } from '@/api';
import SafeHtml from '@/shared/components/SafeHtml';
import { __ } from '@/shared/i18n/wordpress';

export function RubricPanel({
    criteria,
    scores,
}: {
    criteria: AssessmentRubricCriterion[];
    scores: AssessmentRubricScore[];
}) {
    if (!criteria.length) return null;
    const scoreByCriterion = new Map(scores.map((score) => [score.criterion_uuid, score]));
    return (
        <section
            className="mt-3 rounded-2xl border border-blue-100 bg-blue-50/50 p-4"
            aria-label={__('Grading rubric', 'iarf-network')}
        >
            <p className="text-[11px] font-bold uppercase tracking-wider text-primary">
                {__('Grading rubric', 'iarf-network')}
            </p>
            <div className="mt-3 space-y-3">
                {criteria.map((criterion) => {
                    const score = scoreByCriterion.get(criterion.criterion_uuid);
                    return (
                        <div
                            key={criterion.criterion_uuid}
                            className="rounded-xl bg-white p-3 shadow-sm"
                        >
                            <div className="flex items-start justify-between gap-3">
                                <div>
                                    <p className="text-sm font-bold text-gray-900">
                                        {criterion.label}
                                    </p>
                                    {criterion.description && (
                                        <SafeHtml
                                            as="div"
                                            className="prose prose-sm mt-1 max-w-none text-gray-500"
                                            html={criterion.description}
                                        />
                                    )}
                                </div>
                                <span className="text-xs font-bold text-gray-500">
                                    {score ? `${score.points} / ` : ''}
                                    {criterion.points}
                                </span>
                            </div>
                            <div className="mt-2 flex flex-wrap gap-2">
                                {criterion.levels.map((level) => (
                                    <span
                                        key={level.level_uuid}
                                        className={`rounded-full border px-2.5 py-1 text-xs font-semibold ${score?.level_uuid === level.level_uuid ? 'border-primary bg-blue-50 text-primary' : 'border-gray-200 text-gray-500'}`}
                                    >
                                        {level.label} · {level.points}
                                    </span>
                                ))}
                            </div>
                            {score?.feedback && (
                                <div className="mt-3 rounded-lg bg-orange-50 p-3 text-xs leading-5 text-orange-900">
                                    {score.feedback}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
