import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Link, useParams } from 'react-router';
import { previewAssessment, type AssessmentPreviewPlacement } from '@/api';
import SafeHtml from '@/shared/components/SafeHtml';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { formatDateTime } from '@/shared/i18n';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { Question } from '../CourseAssessmentAttempt/Question';
import { RubricPanel } from '../CourseAssessmentAttempt/RubricPanel';
import { useCourseNumber } from '../../utils/useCourseNumber';
import { OutcomeLine } from './OutcomeLine';
import { PreviewFacts } from './PreviewFacts';
import { PreviewResult } from './PreviewResult';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

const placementLabel = (placement: AssessmentPreviewPlacement) => {
    const place = placement.scope?.title || __('Course level', 'iarf-network');
    return placement.due_at
        ? sprintf(
              /* translators: 1: where in the course the activity is, 2: the date and time it is due. */
              __('%1$s, due %2$s', 'iarf-network'),
              place,
              formatDateTime(placement.due_at),
          )
        : place;
};

/**
 * A saved draft as a learner would meet it. The teacher can answer and have the answers checked by the code that
 * scores learners. Nothing is stored, here or on the server: leaving the page is the end of it.
 */
export default function CourseAssessmentPreview() {
    const { id = '', assessmentId = '' } = useParams();
    const { courseId, numberQuery } = useCourseNumber(id);
    const assessment = Number(assessmentId);
    const [placementId, setPlacementId] = useState(0);
    const [responses, setResponses] = useState<Record<string, unknown>>({});
    const editorPath = `${ROOT}/courses/${id}/manage/assessments?assessment=${assessment}`;

    const previewQuery = useQuery({
        queryKey: ['lms-assessment-preview', courseId, assessment, placementId],
        queryFn: () =>
            previewAssessment(
                courseId,
                assessment,
                placementId ? { placement_id: placementId } : {},
            ),
        enabled: courseId > 0 && assessment > 0,
        // The draft may have been saved again a moment ago.
        staleTime: 0,
        placeholderData: (previous) => previous,
        retry: false,
    });
    const checkMutation = useMutation({
        mutationFn: () =>
            previewAssessment(courseId, assessment, {
                ...(placementId ? { placement_id: placementId } : {}),
                responses,
            }),
    });

    const failed = numberQuery.isLoadingError ? numberQuery : previewQuery;
    if (failed.isLoadingError)
        return (
            <main className="mx-auto max-w-3xl p-5 sm:p-10">
                <LoadFailed
                    query={failed}
                    message={__('The preview could not be loaded.', 'iarf-network')}
                />
                <Link
                    className="inline-flex items-center gap-1.5 text-sm font-bold text-gray-500 hover:text-primary"
                    to={editorPath}
                >
                    <Icon name="arrow-left" /> {__('Back to the editor', 'iarf-network')}
                </Link>
            </main>
        );
    const preview = previewQuery.data;
    if (!preview)
        return (
            <div className="p-12 text-center text-gray-500">
                {__('Loading the preview…', 'iarf-network')}
            </div>
        );

    const { assessment: draft, placements } = preview;
    const result = checkMutation.data?.result ?? null;
    const outcomes = new Map((result?.items ?? []).map((item) => [item.item_uuid, item]));
    const answer = (itemUuid: string, value: unknown) => {
        setResponses((current) => ({ ...current, [itemUuid]: value }));
        // A result belongs to the answers it was given for.
        checkMutation.reset();
    };

    return (
        <main className="min-h-screen bg-gray-50">
            <header className="border-b border-amber-200 bg-amber-50 px-4 py-3 text-amber-950 sm:px-8">
                <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-4 gap-y-2">
                    <p className="min-w-0 flex-1 text-sm leading-6">
                        <strong>{__('Preview of the saved draft.', 'iarf-network')}</strong>{' '}
                        {__(
                            'This is what a learner gets. Your answers here are not kept.',
                            'iarf-network',
                        )}
                    </p>
                    <Link
                        className="inline-flex min-h-11 items-center gap-1.5 rounded-xl border border-amber-300 bg-white px-4 text-sm font-bold text-amber-950 no-underline hover:border-amber-500"
                        to={editorPath}
                    >
                        <Icon name="arrow-left" /> {__('Back to the editor', 'iarf-network')}
                    </Link>
                </div>
            </header>

            <div className="mx-auto max-w-6xl px-4 pt-6 sm:px-8">
                <Heading
                    as="h1"
                    size="page"
                    weight="bold"
                    className="font-heading text-2xl font-bold text-gray-900 sm:text-3xl"
                >
                    {draft.title}
                </Heading>
            </div>

            <div className="mx-auto grid max-w-6xl gap-6 p-4 sm:p-8 lg:grid-cols-[minmax(0,1fr)_280px]">
                <div className="space-y-5">
                    {draft.instructions && (
                        <SafeHtml
                            as="div"
                            className="prose max-w-none rounded-2xl border border-blue-100 bg-blue-50 p-5 text-blue-950"
                            html={draft.instructions}
                        />
                    )}
                    {draft.items.map((item, index) => {
                        const itemUuid = String(item.item_uuid);
                        const outcome = outcomes.get(itemUuid);
                        return (
                            <div key={itemUuid}>
                                <Question
                                    item={item}
                                    index={index}
                                    value={responses[itemUuid]}
                                    showPoints={draft.evaluation_mode === 'graded'}
                                    editable={!checkMutation.isPending}
                                    busy={false}
                                    uploadsOff
                                    onChange={(value) => answer(itemUuid, value)}
                                    onCommit={() => undefined}
                                />
                                {outcome && (
                                    <OutcomeLine
                                        outcome={outcome}
                                        showPoints={draft.evaluation_mode === 'graded'}
                                    />
                                )}
                                <RubricPanel
                                    criteria={draft.rubric.filter(
                                        (criterion) => criterion.item_uuid === itemUuid,
                                    )}
                                    scores={[]}
                                />
                            </div>
                        );
                    })}
                </div>

                <aside className="space-y-4 lg:sticky lg:top-6 lg:self-start">
                    {placements.length > 1 && (
                        <label className="block text-sm font-semibold text-gray-700">
                            {__('Show it as placed in', 'iarf-network')}
                            <select
                                value={placementId}
                                onChange={(event) => {
                                    setPlacementId(Number(event.target.value));
                                    checkMutation.reset();
                                }}
                                className="mt-1 min-h-11 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 font-normal"
                            >
                                <option value={0}>{__('No place chosen', 'iarf-network')}</option>
                                {placements.map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {placementLabel(row)}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    <PreviewFacts preview={preview} />
                    <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                        {result && <PreviewResult result={result} />}
                        {checkMutation.isError && (
                            <p
                                role="alert"
                                className="mb-4 rounded-lg bg-red-50 p-3 text-sm leading-5 text-red-700"
                            >
                                {getApiErrorMessage(
                                    checkMutation.error,
                                    __('The answers could not be checked.', 'iarf-network'),
                                )}
                            </p>
                        )}
                        <button
                            type="button"
                            disabled={checkMutation.isPending}
                            onClick={() => checkMutation.mutate()}
                            className="flex min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-3 font-bold text-white shadow hover:opacity-90 disabled:opacity-50"
                        >
                            <Icon name="check" />{' '}
                            {checkMutation.isPending
                                ? __('Checking…', 'iarf-network')
                                : __('Check answers', 'iarf-network')}
                        </button>
                        <p className="mt-3 text-xs leading-5 text-gray-500">
                            {sprintf(
                                /* translators: %d: the number of questions. */
                                _n(
                                    'Answer the %d question as a learner would, and see how it is scored.',
                                    'Answer the %d questions as a learner would, and see how they are scored.',
                                    draft.items.length,
                                    'iarf-network',
                                ),
                                draft.items.length,
                            )}
                        </p>
                    </div>
                </aside>
            </div>
        </main>
    );
}
