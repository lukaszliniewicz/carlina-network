import type { MeetingPublicationPreview, MeetingPublicationReceipt } from '@/api/meetingDrafts';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatList } from '@/shared/i18n/locale';
import { formatDisplayDate, inputToUTC } from '@/shared/utils/timezone';
import type { MeetingDraftPayload } from '@/api/meetingDrafts';
const message = (value: string | { message: string }) =>
    typeof value === 'string' ? value : value.message;
type PollOption = NonNullable<MeetingDraftPayload['poll']>['poll_options'][number];
/** A proposed time read as the clock time it was typed as, in the zone of the draft. */
const proposedTime = (option: PollOption, zone: string): string => {
    const raw =
        typeof option === 'string' ? option : option.label || option.value || option.start_at || '';
    const clock = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/.exec(raw);
    const instant = clock ? inputToUTC(`${clock[1]}T${clock[2]}`, zone) : '';
    return (instant && formatDisplayDate(instant, zone)?.full) || raw;
};
const postText = (html: string | undefined): string =>
    new DOMParser().parseFromString(html || '', 'text/html').body.textContent?.trim() ?? '';
const EXCERPT_LENGTH = 160;
const excerpt = (text: string): string =>
    text.length > EXCERPT_LENGTH ? `${text.slice(0, EXCERPT_LENGTH).trimEnd()}…` : text;
interface Props {
    preview: MeetingPublicationPreview;
    receipt: MeetingPublicationReceipt | null;
    busy: boolean;
    onBack: () => void;
    onGoToField?: (field: string) => void;
    onPublish: () => void;
}
export function MeetingPublishReview({
    preview,
    receipt,
    busy,
    onBack,
    onPublish,
    onGoToField,
}: Props) {
    const v = preview.effective_payload;
    // The blockers name the field each problem is in; an answer from before them lists the same problems as errors.
    const problems: Array<{ code: string; message: string; field?: string }> =
        preview.blockers ??
        preview.errors.map((e) => ({ code: e.code, message: e.message, field: e.field ?? e.path }));
    const effects = preview.effects;
    const sharedArtifacts = (v.artifacts ?? []).filter((artifact) => artifact.shared_with_calendar);
    const zone = v.timezone || 'UTC';
    const startText = formatDisplayDate(v.start_at, zone);
    return (
        <section className="space-y-5" aria-labelledby="meeting-publish-review">
            <div>
                <h4 id="meeting-publish-review" className="text-xl font-bold text-meeting-heading">
                    {__('Review and publish', 'iarf-network')}
                </h4>
                <p className="text-sm text-meeting-muted mt-1">
                    {__(
                        'Your draft is saved. Publishing creates the meeting and starts the actions below.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {problems.length > 0 && (
                <div
                    role="alert"
                    className="rounded-xl border border-red-300 bg-meeting-surface p-4 text-meeting-body"
                >
                    <p className="font-bold">
                        {__('A few details still need attention', 'iarf-network')}
                    </p>
                    <ul className="list-disc pl-5 mt-2 text-sm">
                        {problems.map((problem) => {
                            const field = problem.field;
                            return (
                                <li key={`${field}:${problem.code}:${problem.message}`}>
                                    {onGoToField && field ? (
                                        <button
                                            type="button"
                                            onClick={() => onGoToField(field)}
                                            className="text-left underline underline-offset-2 hover:no-underline"
                                        >
                                            {problem.message}
                                        </button>
                                    ) : (
                                        problem.message
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
            <div className="rounded-xl border border-meeting-line bg-meeting-surface p-4 space-y-3 text-sm text-meeting-body">
                <h5 className="text-lg font-bold text-meeting-heading">
                    {v.title || __('Untitled meeting', 'iarf-network')}
                </h5>
                <p>
                    {v.schedule_mode === 'poll'
                        ? sprintf(
                              /* translators: %d: number of proposed times in the scheduling poll. */
                              _n(
                                  'Scheduling poll · %d proposed time',
                                  'Scheduling poll · %d proposed times',
                                  v.poll?.poll_options.length || 0,
                                  'iarf-network',
                              ),
                              v.poll?.poll_options.length || 0,
                          )
                        : v.start_at
                          ? startText
                              ? `${startText.full} (${startText.zone})`
                              : v.start_at
                          : __('Date not decided', 'iarf-network')}{' '}
                    {'· '}
                    {sprintf(
                        _n('%d minute', '%d minutes', v.duration_minutes || 60, 'iarf-network'),
                        v.duration_minutes || 60,
                    )}
                </p>
                {!!v.repeat?.also_at.length && (
                    <div>
                        <p>
                            {sprintf(
                                /* translators: %d: number of meetings. */
                                _n(
                                    'Followed by %d further meeting, without an announcement of its own:',
                                    'Followed by %d further meetings, without announcements of their own:',
                                    v.repeat.also_at.length,
                                    'iarf-network',
                                ),
                                v.repeat.also_at.length,
                            )}
                        </p>
                        <ul className="list-disc pl-5 mt-1">
                            {v.repeat.also_at.map((date) => (
                                <li key={date}>{formatDisplayDate(date, zone)?.full ?? date}</li>
                            ))}
                        </ul>
                    </div>
                )}
                {v.schedule_mode === 'poll' && !!v.poll?.poll_options.length && (
                    <div>
                        <p>
                            {sprintf(
                                /* translators: %s: the time zone that the proposed times are written in, such as Europe/Warsaw. */
                                __('Proposed times in %s', 'iarf-network'),
                                zone,
                            )}
                        </p>
                        <ul className="list-disc pl-5 mt-1">
                            {v.poll.poll_options.map((option) => (
                                <li key={proposedTime(option, zone)}>
                                    {proposedTime(option, zone)}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                <p>
                    {v.notification_audience === 'selected'
                        ? sprintf(
                              _n(
                                  'Selected people only · %d participant',
                                  'Selected people only · %d participants',
                                  v.participant_user_ids?.length || 0,
                                  'iarf-network',
                              ),
                              v.participant_user_ids?.length || 0,
                          )
                        : v.participant_user_ids?.length
                          ? sprintf(
                                _n(
                                    'Whole group + %d invited person',
                                    'Whole group + %d invited people',
                                    v.participant_user_ids?.length || 0,
                                    'iarf-network',
                                ),
                                v.participant_user_ids?.length || 0,
                            )
                          : __('Whole group', 'iarf-network')}
                </p>
                <ul className="space-y-2 border-t border-meeting-line pt-3">
                    <li>
                        {effects.activity
                            ? __('Publish a group feed announcement.', 'iarf-network')
                            : __('Create the meeting without a feed announcement.', 'iarf-network')}
                    </li>
                    <li>
                        {effects.notifications
                            ? v.send_email_notifications
                                ? __(
                                      'Queue notifications, including email for the chosen audience.',
                                      'iarf-network',
                                  )
                                : __('Queue notifications for the chosen audience.', 'iarf-network')
                            : __('No publication notifications.', 'iarf-network')}
                    </li>
                    <li>
                        {effects.storage === 'gdrive'
                            ? __(
                                  'Prepare Google Drive storage and the selected documents.',
                                  'iarf-network',
                              )
                            : __(
                                  'Use private local storage and the selected document links.',
                                  'iarf-network',
                              )}
                    </li>
                    {!!effects.zoom && <li>{__('Create a Zoom meeting.', 'iarf-network')}</li>}
                    {v.reminders?.enabled && (
                        <li>
                            {sprintf(
                                /* translators: 1: day counts before the meeting, 2: delivery channels, 3: who receives the reminders. */
                                __(
                                    'Schedule reminders %1$s days before the meeting, through %2$s, for %3$s. Recipients’ preferences apply.',
                                    'iarf-network',
                                ),
                                formatList(v.reminders.days_before.map(String)),
                                v.reminders.channels
                                    .map((c) =>
                                        c === 'in_app'
                                            ? __('in the Network', 'iarf-network')
                                            : c === 'email'
                                              ? __('email', 'iarf-network')
                                              : __('push', 'iarf-network'),
                                    )
                                    .join(', '),
                                v.reminders.audience === 'selected' ||
                                    v.notification_audience === 'selected'
                                    ? __('meeting participants', 'iarf-network')
                                    : __('the whole group', 'iarf-network'),
                            )}
                        </li>
                    )}
                    {!!effects.calendar && (
                        <li>
                            {v.schedule_mode === 'poll'
                                ? __(
                                      'Publish to the calendar after the final date is chosen.',
                                      'iarf-network',
                                  )
                                : __('Publish to the Network calendar.', 'iarf-network')}
                        </li>
                    )}
                </ul>
                <div className="space-y-2 border-t border-meeting-line pt-3">
                    <p>
                        {postText(v.announcement)
                            ? sprintf(
                                  /* translators: %s: the opening of the post text, shortened to about 160 characters. */
                                  __('Post text: %s', 'iarf-network'),
                                  excerpt(postText(v.announcement)),
                              )
                            : __('No post text.', 'iarf-network')}
                    </p>
                    {!!v.artifacts?.length && (
                        <>
                            <p>
                                {sprintf(
                                    _n(
                                        '%d document',
                                        '%d documents',
                                        v.artifacts.length,
                                        'iarf-network',
                                    ),
                                    v.artifacts.length,
                                )}
                            </p>
                            <ul className="list-disc pl-5">
                                {v.artifacts.map((artifact) => (
                                    <li key={`${artifact.kind}:${artifact.title}`}>
                                        {artifact.title || __('Untitled document', 'iarf-network')}
                                    </li>
                                ))}
                            </ul>
                            {!!sharedArtifacts.length && (
                                <p>
                                    {sprintf(
                                        /* translators: %s: the titles of the documents shared with the calendar, as a list such as "A and B". */
                                        __('Shared with the calendar: %s', 'iarf-network'),
                                        formatList(
                                            sharedArtifacts.map(
                                                (artifact) =>
                                                    artifact.title ||
                                                    __('Untitled document', 'iarf-network'),
                                            ),
                                        ),
                                    )}
                                </p>
                            )}
                        </>
                    )}
                </div>
                <p className="text-meeting-muted">
                    {__(
                        'Meeting visibility follows the group and any calendar publication settings. The notification selection does not restrict who can see the meeting.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {!!preview.warnings.length && (
                <ul className="text-sm text-meeting-muted space-y-2">
                    {[...new Map(preview.warnings.map((w) => [message(w), w])).values()].map(
                        (w) => (
                            <li key={message(w)}>{message(w)}</li>
                        ),
                    )}
                </ul>
            )}
            {!receipt && (
                <div className="flex justify-end gap-3">
                    <button
                        type="button"
                        disabled={busy}
                        onClick={onBack}
                        className="px-4 py-2 rounded-lg border border-meeting-outline text-sm font-bold text-meeting-body"
                    >
                        {__('Back to draft', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        disabled={busy || !preview.ready}
                        onClick={onPublish}
                        className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-bold disabled:opacity-50"
                    >
                        {busy
                            ? __('Starting publication…', 'iarf-network')
                            : __('Publish meeting', 'iarf-network')}
                    </button>
                </div>
            )}
        </section>
    );
}
