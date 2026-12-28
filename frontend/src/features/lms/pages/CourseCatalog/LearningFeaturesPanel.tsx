import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateLmsSettings } from '@/api/lms';
import type { LearningFeatureKey, LmsSettings, LmsSettingsUpdate } from '@/api/lms';
import { toast } from '@/shared/feedback';
import { __, _x } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

/**
 * Features that the server refuses to serve without another one: course work needs assessments and placements, and
 * assignments need assessments. Turning a feature on switches these on with it; turning one off switches off the
 * features that need it.
 */
const NEEDS: Partial<Record<LearningFeatureKey, LearningFeatureKey[]>> = {
    assignments: ['assessments'],
    learner_course_work: ['assessments', 'assessment_placements'],
};

const FEATURE_ORDER: LearningFeatureKey[] = [
    'course_staff',
    'learning_profiles',
    'learning_events',
    'learning_rollups',
    'management_workspace',
    'assessments',
    'assessment_placements',
    'learner_course_work',
    'assignments',
    'completion_engine',
    'certificates',
];

/** The feature and every feature it switches with it, in either direction. */
const switchedWith = (feature: LearningFeatureKey, on: boolean): LearningFeatureKey[] => {
    const found = new Set<LearningFeatureKey>([feature]);
    const pending: LearningFeatureKey[] = [feature];
    for (let next = pending.pop(); next; next = pending.pop()) {
        const linked = on
            ? (NEEDS[next] ?? [])
            : FEATURE_ORDER.filter((other) => (NEEDS[other] ?? []).includes(next));
        for (const item of linked) {
            if (!found.has(item)) {
                found.add(item);
                pending.push(item);
            }
        }
    }
    return [...found];
};

const LearningFeaturesPanel = ({ lmsSettings }: { lmsSettings?: LmsSettings }) => {
    const queryClient = useQueryClient();
    const ready = Boolean(lmsSettings?.learning_migration_ready);
    const text: Record<LearningFeatureKey, { label: string; help: string }> = {
        course_staff: {
            label: __('Course staff', 'iarf-network'),
            help: __('Lets each course have its own instructors and staff.', 'iarf-network'),
        },
        learning_profiles: {
            label: __('Learning settings per course', 'iarf-network'),
            help: __('Lets each course say how its learners are followed.', 'iarf-network'),
        },
        learning_events: {
            label: __('Record of activity', 'iarf-network'),
            help: __('Records what learners do in a course.', 'iarf-network'),
        },
        learning_rollups: {
            label: __('Progress summaries', 'iarf-network'),
            help: __('Adds up the recorded activity for the progress pages.', 'iarf-network'),
        },
        management_workspace: {
            label: __('Course management', 'iarf-network'),
            help: __('Opens the management pages of a course to its staff.', 'iarf-network'),
        },
        assessments: {
            label: __('Assessments', 'iarf-network'),
            help: __('Lets course staff write quizzes and other assessments.', 'iarf-network'),
        },
        assessment_placements: {
            label: __('Assessments inside a course', 'iarf-network'),
            help: __('Lets course staff put assessments beside lessons.', 'iarf-network'),
        },
        learner_course_work: {
            label: __('Course work for learners', 'iarf-network'),
            help: __('Lets learners take the assessments placed in a course.', 'iarf-network'),
        },
        assignments: {
            label: _x('Assignments', 'course work that learners hand in', 'iarf-network'),
            help: __('Lets a course set assignments that learners submit.', 'iarf-network'),
        },
        completion_engine: {
            label: __('Completion rules', 'iarf-network'),
            help: __('Marks a course complete when its completion rules are met.', 'iarf-network'),
        },
        certificates: {
            label: __('Certificates', 'iarf-network'),
            help: __('Issues certificates to learners who complete a course.', 'iarf-network'),
        },
    };
    const mutation = useMutation({
        mutationFn: (payload: LmsSettingsUpdate) => updateLmsSettings(payload),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['lms-settings'] });
            toast.success(__('Learning features updated.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not update learning features.', 'iarf-network'),
                ),
            ),
    });
    const setFeature = (feature: LearningFeatureKey, on: boolean) => {
        const payload: LmsSettingsUpdate = {};
        for (const item of switchedWith(feature, on)) payload[`${item}_enabled`] = on;
        mutation.mutate(payload);
    };

    return (
        <section className="space-y-4 rounded-2xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-info-surface)] p-5 shadow-sm sm:p-7">
            <fieldset
                className="m-0 min-w-0 space-y-4 border-0 p-0"
                disabled={!ready || mutation.isPending}
            >
                <legend className="text-xl font-bold text-[var(--iarf-appearance-text)]">
                    {__('Learning features', 'iarf-network')}
                </legend>
                <p className="m-0 text-sm text-gray-600">
                    {__(
                        'Switching a feature on also switches on the features it needs. Switching one off also switches off the features that need it.',
                        'iarf-network',
                    )}
                </p>
                {!ready && (
                    <p role="status" className="m-0 text-sm font-semibold text-amber-800">
                        {__(
                            'The course tables need an upgrade before these features can be switched on. The command "wp iarf-network upgrade" says what is missing.',
                            'iarf-network',
                        )}
                    </p>
                )}
                <div className="grid gap-3 md:grid-cols-2">
                    {FEATURE_ORDER.map((feature) => (
                        <label
                            key={feature}
                            className="flex items-start gap-3 rounded-xl border border-[var(--iarf-appearance-border)] bg-white p-4 text-sm"
                        >
                            <input
                                type="checkbox"
                                className="mt-1 h-4 w-4 rounded border-[var(--iarf-appearance-control-border)] text-[var(--iarf-appearance-link)]"
                                checked={Boolean(lmsSettings?.[`${feature}_enabled`])}
                                onChange={(event) => setFeature(feature, event.target.checked)}
                            />
                            <span>
                                <strong className="block text-sm text-[var(--iarf-appearance-text)]">
                                    {text[feature].label}
                                </strong>
                                <span className="mt-1 block text-xs text-gray-600">
                                    {text[feature].help}
                                </span>
                            </span>
                        </label>
                    ))}
                </div>
            </fieldset>
        </section>
    );
};

export default LearningFeaturesPanel;
