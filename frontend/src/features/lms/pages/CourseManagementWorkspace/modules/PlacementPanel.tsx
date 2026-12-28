import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    createAssessmentPlacement,
    deleteAssessmentPlacement,
    updateAssessmentPlacement,
    type AssessmentPlacement,
} from '@/api';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { toast } from '@/shared/feedback';
import { formatDateTime } from '@/shared/i18n';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import PlacementDialog, { type PlacementValues } from './PlacementDialog';

/** The placement form that is open: for one that exists, or for a new one of this assessment. */
export type PlacementForm = { assessmentId: number; placement?: AssessmentPlacement };

/** Where one assessment, or every one, appears in the course, and when it is open. */
export default function PlacementPanel({
    course,
    courseRevision,
    onRevision,
    placements,
    loaded,
    assessmentId,
    form,
    onForm,
}: {
    course: Course;
    courseRevision: number;
    onRevision: (revision: number) => void;
    placements: AssessmentPlacement[];
    loaded: boolean;
    /** The assessment being edited; 0 lists them all. */
    assessmentId: number;
    form: PlacementForm | null;
    onForm: (form: PlacementForm | null) => void;
}) {
    const queryClient = useQueryClient();
    const settle = (result: { content_revision?: number }) => {
        if (result.content_revision) onRevision(result.content_revision);
        void queryClient.invalidateQueries({ queryKey: ['lms-assessment-placements', course.id] });
    };
    const saveMutation = useMutation({
        mutationFn: ({
            placement,
            ...values
        }: Partial<PlacementValues> & Partial<PlacementForm>) =>
            placement
                ? updateAssessmentPlacement(course.id, placement.id, {
                      ...values,
                      expected_revision: courseRevision,
                      expected_config_revision: placement.config_revision,
                  })
                : createAssessmentPlacement(course.id, {
                      ...values,
                      assessment_id: form?.assessmentId ?? 0,
                      expected_revision: courseRevision,
                      availability_mode:
                          values.available_at || values.due_at ? 'absolute' : 'inherited',
                  }),
        onSuccess: (saved, { placement }) => {
            settle(saved);
            onForm(null);
            toast.success(
                placement
                    ? __(
                          'Placement saved. Learners see the change once the course is published.',
                          'iarf-network',
                      )
                    : __(
                          'Assessment placed. It becomes visible to participants only after publication.',
                          'iarf-network',
                      ),
            );
        },
    });
    const removeMutation = useMutation({
        mutationFn: (placementId: number) =>
            deleteAssessmentPlacement(course.id, placementId, courseRevision),
        onSuccess: settle,
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The placement could not be removed.', 'iarf-network'),
                ),
            ),
    });
    const open = (next: PlacementForm) => {
        saveMutation.reset();
        onForm(next);
    };
    const shown = placements.filter(
        (placement) => !assessmentId || placement.assessment_id === assessmentId,
    );

    return (
        <aside className="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
            <div className="flex items-center justify-between">
                <Heading
                    as="h3"
                    size="caption"
                    weight="bold"
                    className="text-xs font-bold uppercase tracking-wider text-gray-500"
                >
                    {__('Placements', 'iarf-network')}
                </Heading>
                {assessmentId > 0 && (
                    <button
                        type="button"
                        onClick={() => open({ assessmentId })}
                        className="rounded-lg p-2 text-primary hover:bg-blue-50"
                        aria-label={__('Add placement', 'iarf-network')}
                    >
                        <Icon name="plus" />
                    </button>
                )}
            </div>
            <div className="mt-3 space-y-2">
                {shown.map((placement) => {
                    const place = placement.scope?.title || __('Course level', 'iarf-network');
                    return (
                        <div key={placement.id} className="rounded-xl border border-gray-200 p-3">
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <div className="text-sm font-bold text-gray-900">{place}</div>
                                    {placement.available_at && (
                                        <p className="mt-1 text-xs leading-5 text-gray-600">
                                            {sprintf(
                                                /* translators: %s: the date and time the activity opens. */
                                                __('Opens %s', 'iarf-network'),
                                                formatDateTime(placement.available_at),
                                            )}
                                        </p>
                                    )}
                                    <p className="mt-1 text-xs leading-5 text-gray-600">
                                        {placement.due_at
                                            ? sprintf(
                                                  /* translators: %s: the date and time the activity is due. */
                                                  __('Due %s', 'iarf-network'),
                                                  formatDateTime(placement.due_at),
                                              )
                                            : __('No due date', 'iarf-network')}
                                    </p>
                                </div>
                                <div className="flex shrink-0">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            open({
                                                assessmentId: placement.assessment_id,
                                                placement,
                                            })
                                        }
                                        className="rounded p-1.5 text-gray-500 hover:bg-blue-50 hover:text-primary"
                                        aria-label={sprintf(
                                            /* translators: %s: the session or course the activity is placed in. */
                                            __('Change the placement in %s', 'iarf-network'),
                                            place,
                                        )}
                                    >
                                        <Icon name="pen" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => removeMutation.mutate(placement.id)}
                                        disabled={removeMutation.isPending}
                                        className="rounded p-1.5 text-gray-500 hover:bg-red-50 hover:text-red-600"
                                        aria-label={__('Remove placement', 'iarf-network')}
                                    >
                                        <Icon name="trash" />
                                    </button>
                                </div>
                            </div>
                            <div className="mt-2 flex flex-wrap gap-1.5">
                                {placement.required && (
                                    <span className="rounded-full bg-red-50 px-2 py-0.5 text-xs font-bold text-red-700">
                                        {__('Required', 'iarf-network')}
                                    </span>
                                )}
                                {placement.status === 'draft' && (
                                    <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">
                                        {__('Not published yet', 'iarf-network')}
                                    </span>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>
            {loaded && !shown.length && (
                <p className="mt-3 text-xs leading-5 text-gray-500">
                    {__(
                        'A saved assessment still needs a placement before publication.',
                        'iarf-network',
                    )}
                </p>
            )}
            {form && (
                <PlacementDialog
                    key={form.placement?.id ?? 'new'}
                    course={course}
                    placement={form.placement}
                    busy={saveMutation.isPending}
                    problem={
                        saveMutation.isError
                            ? getApiErrorMessage(
                                  saveMutation.error,
                                  __('The placement could not be saved.', 'iarf-network'),
                              )
                            : ''
                    }
                    onClose={() => onForm(null)}
                    onSave={(values) =>
                        saveMutation.mutate({ ...values, placement: form.placement })
                    }
                />
            )}
        </aside>
    );
}
