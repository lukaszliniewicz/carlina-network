import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getCourses, updateLmsSettings } from '@/api';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';

export default function CatalogueGroupingSettingsPanel() {
    const queryClient = useQueryClient();
    const courses = useQuery({
        queryKey: ['lms-catalogue-grouping-courses'],
        staleTime: 0,
        queryFn: () => getCourses({ scope: 'all', fields: 'card' }),
    });
    const update = useMutation({
        // The panel shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: ({
            courseId,
            group,
        }: {
            courseId: number;
            group: 'auto' | 'current' | 'past';
        }) => updateLmsSettings({ catalogue_group_update: { course_id: courseId, group } }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['lms-catalogue-grouping-courses'] });
            void queryClient.invalidateQueries({ queryKey: ['lms-courses'] });
        },
    });
    return (
        <section className="rounded-xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-surface)] p-6">
            <Heading as="h3" size="subsection" weight="bold">
                {__('Catalogue grouping', 'iarf-network')}
            </Heading>
            <p className="mt-2 text-sm leading-6 text-[var(--iarf-appearance-muted)]">
                {__(
                    'Automatic grouping uses the schedule, course format and completed flag. Open-ended discussion series remain running between sessions; self-paced courses have their own section, “At your own pace”. Overrides only change catalogue placement, never enrolment, completion or access.',
                    'iarf-network',
                )}
            </p>
            {(courses.isError || update.isError) && (
                <p role="alert" className="mt-3 text-sm text-[var(--iarf-appearance-danger)]">
                    {getApiErrorMessage(
                        update.error || courses.error,
                        __('Could not update catalogue grouping.', 'iarf-network'),
                    )}
                </p>
            )}
            {courses.isPending && (
                <p role="status" className="mt-4 text-sm text-[var(--iarf-appearance-muted)]">
                    {__('Loading courses…', 'iarf-network')}
                </p>
            )}
            <div className="mt-4 divide-y divide-[var(--iarf-appearance-border)]">
                {(courses.data || []).map((course) => (
                    <label
                        key={course.id}
                        className="flex flex-col gap-2 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
                    >
                        <span className="font-medium text-[var(--iarf-appearance-text)]">
                            {course.title}
                        </span>
                        <select
                            className="text-[var(--iarf-appearance-text)] rounded-lg border border-[var(--iarf-appearance-control-border)] bg-[var(--iarf-appearance-surface)] px-3 py-2"
                            value={course.catalogue_group_override || 'auto'}
                            disabled={update.isPending}
                            onChange={(event) =>
                                update.mutate({
                                    courseId: course.id,
                                    group: event.target.value as 'auto' | 'current' | 'past',
                                })
                            }
                        >
                            <option value="auto">{__('Automatic', 'iarf-network')}</option>
                            <option value="current">{__('Running Series', 'iarf-network')}</option>
                            <option value="past">
                                {__('Past courses and webinars', 'iarf-network')}
                            </option>
                        </select>
                    </label>
                ))}
            </div>
        </section>
    );
}
