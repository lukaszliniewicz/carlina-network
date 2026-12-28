import { useState } from 'react';
import type { Course } from '@/types';
import type { CoursePublicationPreview } from '@/api';
import { Button } from '@/shared/components/ui';
import Dialog from '@/shared/components/ui/Dialog';
import { languageName } from '@/shared/i18n/locale';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

/** Labels for the fields that can change. A function, so each label is read in the page language when shown. */
const reviewFieldNames = (): Record<string, string> => ({
    title: __('Title', 'iarf-network'),
    custom_title: __('Title', 'iarf-network'),
    description: __('Description', 'iarf-network'),
    start_date: __('Date and time', 'iarf-network'),
    start_time: __('Date and time', 'iarf-network'),
    duration_minutes: __('Duration', 'iarf-network'),
    image_url: __('Cover image', 'iarf-network'),
    image_attachment_id: __('Cover image', 'iarf-network'),
    image_position_x: __('Image position', 'iarf-network'),
    image_position_y: __('Image position', 'iarf-network'),
    source_hash: __('File or translation revision', 'iarf-network'),
    source_type: __('File source', 'iarf-network'),
    provider_ref: __('Playback source', 'iarf-network'),
    readiness_status: __('File readiness', 'iarf-network'),
    language_code: __('Language', 'iarf-network'),
    language: __('Language', 'iarf-network'),
    workflow_status: __('Approval', 'iarf-network'),
    status: __('Status', 'iarf-network'),
    delivery_level: __('Delivery', 'iarf-network'),
    publish_to_calendar: __('Calendar listing', 'iarf-network'),
    calendar_event_id: __('Calendar link', 'iarf-network'),
    zoom_meeting_id: __('Meeting link', 'iarf-network'),
    recording_plan: __('Recording plan', 'iarf-network'),
    access_mode: __('Course access', 'iarf-network'),
    requires_enrollment: __('Registration', 'iarf-network'),
});

const reviewSessionFor = (id: string | number, course: Course) =>
    (course.syllabus || [])
        .flatMap((session) => [session, ...(session.occurrences || [])])
        .find((session) => Number(session.id) === Number(id));

const reviewChangeLabel = (path: string, course: Course) => {
    const parts = path.split('.');
    const sections: Record<string, string> = {
        course: __('Course', 'iarf-network'),
        syllabus: __('Session', 'iarf-network'),
        media_tracks: __('Media', 'iarf-network'),
        localizations: __('Translation', 'iarf-network'),
        languages: __('Language', 'iarf-network'),
        course_materials: __('Resource', 'iarf-network'),
        course_relationships: __('Organisers and speakers', 'iarf-network'),
        syllabus_relationships: __('Session speakers', 'iarf-network'),
        learning_operations: __('Learning and assessments', 'iarf-network'),
    };
    const session = parts[0] === 'syllabus' ? reviewSessionFor(parts[1], course) : undefined;
    const field = parts.at(-1) || '';
    return sprintf(
        /* translators: 1: the session or section a change belongs to, 2: the field that changed. */
        __('%1$s · %2$s', 'iarf-network'),
        session?.title || sections[parts[0]] || __('Course settings', 'iarf-network'),
        reviewFieldNames()[field] || __('Details', 'iarf-network'),
    );
};

const reviewChangeValue = (value: unknown): string => {
    if (value === null || value === undefined) return __('None', 'iarf-network');
    if (typeof value === 'object') {
        const record = value as Record<string, unknown>;
        return 'value' in record ? reviewChangeValue(record.value) : __('Updated', 'iarf-network');
    }
    if (typeof value === 'boolean')
        return value ? __('Yes', 'iarf-network') : __('No', 'iarf-network');
    return (
        String(value)
            .replace(/<[^>]*>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim() || __('Empty', 'iarf-network')
    );
};

const lostTranslationName = (
    row: { entity_type: 'course' | 'syllabus' | 'attachment'; entity_id: number },
    course: Course,
) => {
    if (row.entity_type === 'course') return __('The course itself', 'iarf-network');
    if (row.entity_type === 'attachment') return __('A file or link', 'iarf-network');
    return reviewSessionFor(row.entity_id, course)?.title || __('A session', 'iarf-network');
};

export default function CoursePublicationReview({
    review,
    course,
    disabled,
    onPublish,
    onKeepEditing,
}: {
    review: CoursePublicationPreview;
    course: Course;
    disabled: boolean;
    onPublish: (acknowledgePublishedTranslationRemoval: boolean) => void;
    onKeepEditing: () => void;
}) {
    const [acknowledgeRemoval, setAcknowledgeRemoval] = useState(false);
    const changedGroups = Object.entries(review.draft_changes).filter(
        ([, changes]) => changes.length > 0,
    );
    const translationLosses = review.workflow?.published_localizations_at_risk ?? [];
    const calendarChangeCount = review.publication_effects.calendar.filter(
        (entry) => !['unchanged', 'disabled'].includes(entry.action),
    ).length;
    return (
        <Dialog
            title={__('Review before publishing', 'iarf-network')}
            description={
                review.reviewed_scope?.candidate_source === 'immutable_request'
                    ? __(
                          'This continues the publication you asked for earlier, with the content it had then. It covers the whole course.',
                          'iarf-network',
                      )
                    : __(
                          'This publishes the whole saved course, including changes outside the session you just edited.',
                          'iarf-network',
                      )
            }
            size="lg"
            onClose={onKeepEditing}
            footer={
                <>
                    <Button variant="outline" onClick={onKeepEditing}>
                        {__('Keep editing', 'iarf-network')}
                    </Button>
                    <Button
                        variant="primary"
                        disabled={disabled || (translationLosses.length > 0 && !acknowledgeRemoval)}
                        onClick={() =>
                            onPublish(translationLosses.length > 0 && acknowledgeRemoval)
                        }
                    >
                        {__('Publish the course', 'iarf-network')}
                    </Button>
                </>
            }
        >
            <ul className="m-0 list-inside list-disc space-y-1 text-sm text-gray-700">
                {changedGroups.map(([group, changes]) => (
                    <li key={group}>
                        {{
                            media: __('Recordings and files', 'iarf-network'),
                            text: __('Titles and descriptions', 'iarf-network'),
                            localization_workflow: __('Languages and translations', 'iarf-network'),
                            other: __('Course details and settings', 'iarf-network'),
                        }[group] || __('Other changes', 'iarf-network')}
                        :{' '}
                        {sprintf(
                            _n('%d change', '%d changes', changes.length, 'iarf-network'),
                            changes.length,
                        )}
                    </li>
                ))}
            </ul>
            <p className="mt-3 text-sm text-gray-700">
                {sprintf(
                    _n(
                        'Calendar: %d changes.',
                        'Calendar: %d changes.',
                        calendarChangeCount,
                        'iarf-network',
                    ),
                    calendarChangeCount,
                )}{' '}
                {review.notification_policy.announcements === 'suppress'
                    ? __('Announcements: suppressed.', 'iarf-network')
                    : __('Announcements: course policy.', 'iarf-network')}{' '}
                {review.notification_policy.reminders === 'suppress'
                    ? __('Reminders: suppressed.', 'iarf-network')
                    : __('Reminders: existing choices.', 'iarf-network')}
            </p>
            <p className="mt-2 text-sm text-gray-700">
                {review.publication_effects.zoom_policy === 'defer'
                    ? __(
                          'New Zoom meetings may be created a little after publishing. Meetings that already exist have to be brought up to date separately.',
                          'iarf-network',
                      )
                    : __(
                          'The Zoom meetings are checked before the course becomes public.',
                          'iarf-network',
                      )}
            </p>
            {review.publication_effects.calendar.some(
                (entry) => !['unchanged', 'disabled'].includes(entry.action),
            ) && (
                <details className="mt-3 text-sm text-gray-700">
                    <summary className="cursor-pointer font-semibold">
                        {__('Show the calendar changes', 'iarf-network')}
                    </summary>
                    <ul className="mt-2 list-inside list-disc space-y-1">
                        {review.publication_effects.calendar
                            .filter((entry) => !['unchanged', 'disabled'].includes(entry.action))
                            .map((entry) => (
                                <li key={entry.syllabus_id}>
                                    {reviewSessionFor(entry.syllabus_id, course)?.title ||
                                        __('Course session', 'iarf-network')}
                                    :{' '}
                                    {{
                                        create: __('add listing', 'iarf-network'),
                                        update: __('update listing', 'iarf-network'),
                                        delete: __('remove listing', 'iarf-network'),
                                    }[entry.action] || __('change listing', 'iarf-network')}
                                </li>
                            ))}
                    </ul>
                </details>
            )}
            <details className="mt-3 text-sm text-gray-700">
                <summary className="cursor-pointer font-semibold">
                    {__('Show all changes', 'iarf-network')}
                </summary>
                <ul className="mt-2 max-h-80 space-y-3 overflow-auto break-words">
                    {Object.values(review.draft_changes)
                        .flat()
                        .map((entry) => (
                            <li key={entry.path} className="border-b border-gray-100 pb-2">
                                <span className="font-semibold">
                                    {reviewChangeLabel(entry.path, course)}
                                </span>
                                <div className="mt-1 text-xs text-gray-500">
                                    {__('Before:', 'iarf-network')}{' '}
                                    {reviewChangeValue(entry.before)}
                                </div>
                                <div className="mt-1 text-xs">
                                    {__('After:', 'iarf-network')} {reviewChangeValue(entry.after)}
                                </div>
                            </li>
                        ))}
                </ul>
            </details>
            {translationLosses.length > 0 && (
                <div
                    role="alert"
                    className="mt-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950"
                >
                    <p className="font-bold">
                        {sprintf(
                            _n(
                                '%d previously published translations would be removed.',
                                '%d previously published translations would be removed.',
                                translationLosses.length,
                                'iarf-network',
                            ),
                            translationLosses.length,
                        )}
                    </p>
                    <p className="mt-1">
                        {__(
                            'The original text has changed since these translations were approved, or it was removed. Review them again before publishing, or accept that they go. Until you publish, they stay available.',
                            'iarf-network',
                        )}
                    </p>
                    <details className="mt-2">
                        <summary className="cursor-pointer font-semibold">
                            {__('Show affected translations', 'iarf-network')}
                        </summary>
                        <ul className="mt-2 list-disc pl-5">
                            {translationLosses.map((row) => (
                                <li key={`${row.entity_type}:${row.entity_id}:${row.language}`}>
                                    {lostTranslationName(row, course)}·{' '}
                                    {languageName(row.language, row.language)}
                                </li>
                            ))}
                        </ul>
                    </details>
                    <label className="mt-3 flex cursor-pointer items-start gap-2">
                        <input
                            type="checkbox"
                            checked={acknowledgeRemoval}
                            onChange={(event) => setAcknowledgeRemoval(event.target.checked)}
                        />
                        <span>
                            {__(
                                'Publish anyway. The translations listed above will no longer be shown.',
                                'iarf-network',
                            )}
                        </span>
                    </label>
                </div>
            )}
        </Dialog>
    );
}
