import { useEffect } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getLearningProfile,
    updateLearningProfile,
    type CredentialMode,
    type LearningProfile,
    type LearningProgressMode,
} from '@/api';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import { Notice, SectionHeading, Toggle } from '../components/WorkspacePrimitives';
import { useLearningDesignDraft } from './useLearningDesignDraft';

interface EditorProps {
    course: Course;
    courseRevision: number;
    onRevision: (revision: number) => void;
    onDirtyChange?: (dirty: boolean) => void;
    readOnly?: boolean;
}

export default function LearningDesignModule(props: EditorProps) {
    const { course } = props;
    const profileQuery = useQuery({
        queryKey: ['lms-learning-profile', course.id],
        queryFn: () => getLearningProfile(course.id),
        staleTime: 60_000,
        retry: false,
    });
    if (profileQuery.isLoading)
        return <div className="h-64 animate-pulse rounded-2xl bg-gray-100" />;
    if (profileQuery.isLoadingError)
        return (
            <LoadFailed
                query={profileQuery}
                message={__('The learning profile could not be loaded.', 'iarf-network')}
            />
        );
    if (!profileQuery.data)
        return (
            <Notice
                tone="amber"
                title={__(
                    'Learning profiles are not available for this course yet.',
                    'iarf-network',
                )}
            >
                {__(
                    'Assessments and credentials cannot be set up here until they are. Ask the site administrator when they will be switched on.',
                    'iarf-network',
                )}
            </Notice>
        );
    return <LearningDesignEditor key={course.id} {...props} profile={profileQuery.data} />;
}

function LearningDesignEditor({
    course,
    courseRevision,
    onRevision,
    onDirtyChange,
    profile,
    readOnly = false,
}: EditorProps & { profile: LearningProfile }) {
    const queryClient = useQueryClient();
    const editor = useLearningDesignDraft(profile, courseRevision);
    const draft = editor.values;
    const setDraft = editor.update;
    useEffect(() => {
        onDirtyChange?.(editor.dirty);
    }, [editor.dirty, onDirtyChange]);
    useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);

    const saveMutation = useMutation({
        mutationFn: () => {
            if (editor.stale)
                throw new Error(
                    __(
                        'The learning design changed. Load the latest design before saving.',
                        'iarf-network',
                    ),
                );
            return updateLearningProfile(course.id, {
                ...draft,
                expected_config_revision: editor.expectedConfigRevision,
                expected_revision: editor.expectedCourseRevision,
                reason: 'Updated in course management workspace',
            });
        },
        onSuccess: (saved) => {
            const key = ['lms-learning-profile', course.id];
            const cached = queryClient.getQueryData<LearningProfile>(key);
            if (!cached || saved.config_revision >= cached.config_revision)
                queryClient.setQueryData(key, saved);
            editor.acknowledge(saved);
            if (saved.content_revision) onRevision(saved.content_revision);
            toast.success(
                __(
                    'Learning design saved. Publish a revision when it is ready for participants.',
                    'iarf-network',
                ),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The learning design could not be saved.', 'iarf-network'),
                ),
            ),
    });

    const readiness = profile.readiness;
    const controlsDisabled = readOnly || saveMutation.isPending;
    const hasWork = draft.quizzes_enabled || draft.assignments_enabled;
    const nonCourse = ['webinar', 'series', 'event'].includes(course.type);

    const applyPreset = (preset: NonNullable<LearningProfile['presets']>[string]) =>
        setDraft((current) => ({
            ...current,
            progress_mode: preset.progress_mode,
            quizzes_enabled: preset.quizzes_enabled,
            assignments_enabled: preset.assignments_enabled,
            credential_mode: preset.credential_mode,
        }));

    return (
        <div>
            <SectionHeading
                title={__('Choose only the capabilities this item needs', 'iarf-network')}
                description={__(
                    'Choose what this course asks of people. A course starts without tests, assignments or certificates; switch on only what you need.',
                    'iarf-network',
                )}
                actions={
                    !readOnly && (
                        <button
                            onClick={() => saveMutation.mutate()}
                            disabled={saveMutation.isPending || editor.stale}
                            className="inline-flex items-center gap-2 rounded-xl bg-primary px-5 py-2.5 text-sm font-bold text-white shadow hover:opacity-90 disabled:opacity-50"
                        >
                            <Icon name="save" />{' '}
                            {saveMutation.isPending
                                ? __('Saving…', 'iarf-network')
                                : __('Save design', 'iarf-network')}
                        </button>
                    )
                }
            />

            {editor.stale && (
                <Notice
                    tone="amber"
                    title={__(
                        'The learning design changed while you were editing.',
                        'iarf-network',
                    )}
                >
                    {__(
                        'Your unsaved choices are preserved. Load the latest design before saving to avoid overwriting another update.',
                        'iarf-network',
                    )}
                    <button
                        type="button"
                        disabled={saveMutation.isPending}
                        onClick={editor.reloadLatest}
                        className="mt-3 block rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-bold disabled:opacity-50"
                    >
                        {__('Discard edits and load latest design', 'iarf-network')}
                    </button>
                </Notice>
            )}

            {readOnly && (
                <Notice
                    title={__(
                        'You can review this learning design, but only course managers can change feature and credential gates.',
                        'iarf-network',
                    )}
                >
                    {__(
                        'Your assessment-authoring access remains available in the Assessments module.',
                        'iarf-network',
                    )}
                </Notice>
            )}
            {nonCourse && (
                <Notice
                    title={__('Credentials for non-course items are optional.', 'iarf-network')}
                >
                    {__(
                        'Attendance or completion certificates can be useful for substantial webinars and events. Keep them off for ordinary meetings and discussion series; the same dashboard still handles content, sessions, translation, staff, and basic participation.',
                        'iarf-network',
                    )}
                </Notice>
            )}

            {!!profile.presets && (
                <div className="mt-5 flex flex-wrap gap-2">
                    {Object.entries(profile.presets).map(([key, preset]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => applyPreset(preset)}
                            disabled={controlsDisabled}
                            className="rounded-full border border-gray-200 bg-white px-4 py-2 text-xs font-bold text-gray-700 shadow-sm hover:border-blue-300 hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                            title={preset.description}
                        >
                            {preset.label}
                        </button>
                    ))}
                </div>
            )}

            <div className="mt-6 grid gap-6 xl:grid-cols-2">
                <section className="rounded-2xl border border-gray-200 bg-gray-50 p-5">
                    <Heading as="h3" size="card" weight="bold" className="font-bold text-gray-900">
                        {__('Progress and passing', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 text-xs leading-5 text-gray-500">
                        {__(
                            'Informational progress never fails a participant. Pass/fail activates completion rules and may combine attendance, media coverage, assessments, or a manager decision.',
                            'iarf-network',
                        )}
                    </p>
                    <div className="mt-4 grid gap-2">
                        {(
                            [
                                [
                                    'off',
                                    __('No tracked learning outcome', 'iarf-network'),
                                    __(
                                        'Keep the current participant experience unchanged.',
                                        'iarf-network',
                                    ),
                                ],
                                [
                                    'informational',
                                    __('Progress only', 'iarf-network'),
                                    __(
                                        'Show personal progress without pass/fail decisions.',
                                        'iarf-network',
                                    ),
                                ],
                                [
                                    'pass_fail',
                                    __('Passing requirements', 'iarf-network'),
                                    __(
                                        'Evaluate published completion rules and eligibility.',
                                        'iarf-network',
                                    ),
                                ],
                            ] as Array<[LearningProgressMode, string, string]>
                        ).map(([value, label, description]) => (
                            <label
                                key={value}
                                className={`${readOnly ? 'cursor-default opacity-70' : 'cursor-pointer'} rounded-xl border p-4 ${draft.progress_mode === value ? 'border-blue-300 bg-blue-50' : 'border-gray-200 bg-white'}`}
                            >
                                <span className="flex items-start gap-3">
                                    <input
                                        type="radio"
                                        className="mt-1"
                                        checked={draft.progress_mode === value}
                                        disabled={controlsDisabled}
                                        onChange={() =>
                                            setDraft((current) => ({
                                                ...current,
                                                progress_mode: value,
                                            }))
                                        }
                                    />
                                    <span>
                                        <span className="block text-sm font-bold text-gray-900">
                                            {label}
                                        </span>
                                        <span className="mt-1 block text-xs leading-5 text-gray-500">
                                            {description}
                                        </span>
                                    </span>
                                </span>
                            </label>
                        ))}
                    </div>
                </section>

                <section className="rounded-2xl border border-gray-200 bg-gray-50 p-5">
                    <Heading as="h3" size="card" weight="bold" className="font-bold text-gray-900">
                        {__('Course Work', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 text-xs leading-5 text-gray-500">
                        {__(
                            'They can belong to the whole course, to a session or to one of its times. Participants see the tab for them once the first one is published.',
                            'iarf-network',
                        )}
                    </p>
                    <div className="mt-4 space-y-3">
                        <Toggle
                            checked={draft.quizzes_enabled}
                            disabled={controlsDisabled}
                            onChange={(checked) =>
                                setDraft((current) => ({ ...current, quizzes_enabled: checked }))
                            }
                            label={__('Quizzes and tests', 'iarf-network')}
                            description={__(
                                'Choice questions are marked automatically, written answers by a person.',
                                'iarf-network',
                            )}
                        />
                        <Toggle
                            checked={draft.assignments_enabled}
                            disabled={controlsDisabled}
                            onChange={(checked) =>
                                setDraft((current) => ({
                                    ...current,
                                    assignments_enabled: checked,
                                }))
                            }
                            label={__('Assignments and file submissions', 'iarf-network')}
                            description={__(
                                'Participants hand in text or files, and get them back with your comments. They can hand in again if you ask for it.',
                                'iarf-network',
                            )}
                        />
                    </div>
                    {!hasWork && (
                        <p className="mt-3 rounded-lg bg-white p-3 text-xs text-gray-500">
                            <Icon name="eye-slash" className="mr-1" />{' '}
                            {__(
                                'Nothing about tests or assignments is shown while both are off.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </section>
            </div>

            <section className="mt-6 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <Heading as="h3" size="card" weight="bold" className="font-bold text-gray-900">
                    {__('Certificate', 'iarf-network')}
                </Heading>
                <p className="mt-1 text-xs leading-5 text-gray-500">
                    {__(
                        'What a certificate for this course says about the person who receives it. It follows the rules of the course as published.',
                        'iarf-network',
                    )}
                </p>
                <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    {(
                        [
                            [
                                'none',
                                __('No certificate', 'iarf-network'),
                                __('Participants do not receive a certificate.', 'iarf-network'),
                            ],
                            [
                                'attendance',
                                __('Attendance', 'iarf-network'),
                                __(
                                    'Says that somebody took part in live sessions.',
                                    'iarf-network',
                                ),
                            ],
                            [
                                'completion',
                                __('Completion', 'iarf-network'),
                                __(
                                    'Says that somebody did everything the course asks for.',
                                    'iarf-network',
                                ),
                            ],
                            [
                                'achievement',
                                __('Achievement', 'iarf-network'),
                                __(
                                    'Says that somebody passed, or with which result.',
                                    'iarf-network',
                                ),
                            ],
                        ] as Array<[CredentialMode, string, string]>
                    ).map(([value, label, description]) => (
                        <label
                            key={value}
                            className={`${readOnly ? 'cursor-default opacity-70' : 'cursor-pointer'} rounded-xl border p-4 ${draft.credential_mode === value ? 'border-blue-300 bg-blue-50' : 'border-gray-200 bg-gray-50'}`}
                        >
                            <input
                                type="radio"
                                checked={draft.credential_mode === value}
                                disabled={controlsDisabled}
                                onChange={() =>
                                    setDraft((current) => ({ ...current, credential_mode: value }))
                                }
                                className="mr-2"
                            />
                            <span className="text-sm font-bold text-gray-900">{label}</span>
                            <span className="mt-2 block text-xs leading-5 text-gray-500">
                                {description}
                            </span>
                        </label>
                    ))}
                </div>
            </section>

            {readiness && (!readiness.valid_for_publication || readiness.warnings.length > 0) && (
                <div className="mt-6 space-y-3">
                    {readiness.errors.map((issue) => (
                        <Notice
                            key={`${issue.path}-${issue.code}`}
                            tone="red"
                            title={issue.message}
                        >
                            <code className="text-xs">{issue.path}</code>
                        </Notice>
                    ))}
                    {readiness.warnings.map((issue) => (
                        <Notice
                            key={`${issue.path}-${issue.code}`}
                            tone="amber"
                            title={issue.message}
                        >
                            <code className="text-xs">{issue.path}</code>
                        </Notice>
                    ))}
                </div>
            )}
        </div>
    );
}
