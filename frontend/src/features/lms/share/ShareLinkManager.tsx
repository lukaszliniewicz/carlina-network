import { useId, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { createCourseShareLink, endCourseShareLink, listCourseShareLinks } from '@/api/lms';
import type { Course, CourseShareLink, CourseSyllabusItem } from '@/types';
import Heading from '@/shared/components/ui/Heading';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { upcomingCourseMeetings } from '../utils/liveMeetings';
import CopyAddress from './CopyAddress';
import { wholeItemWords } from './itemWords';
import { withShareToken } from './shareLinks';

type ShareRights = NonNullable<NonNullable<Course['capabilities']>['share_links']>;

const DAYS = [7, 30, 90, 365];
/** A year is for those who manage the course; a speaker's links last at most 90 days. */
const SPEAKER_MAX_DAYS = 90;
const DEFAULT_DAYS = 30;
const WHOLE = 0;

const lasts = (days: number): string =>
    days === 365
        ? __('1 year', 'iarf-network')
        : sprintf(
              /* translators: %d: the number of days the link works. */
              _n('%d day', '%d days', days, 'iarf-network'),
              days,
          );

const shareDate = (iso: string): string =>
    new Date(iso).toLocaleDateString(displayLocale(), { dateStyle: 'medium' });

/** What a result said, shown above the list where the person can read it. */
type Notice = { alert: boolean; text: string };

function LinkRow({
    course,
    link,
    opens,
    address,
    onNotice,
}: {
    course: Course;
    link: CourseShareLink;
    /** The session or item it opens, by name. */
    opens: string;
    address: string;
    onNotice: (notice: Notice) => void;
}) {
    const queryClient = useQueryClient();
    const [confirming, setConfirming] = useState(false);
    const [addressShown, setAddressShown] = useState(false);
    // The manager shows the result: an ended link leaves this list, and a toast would sit behind the dialog.
    const end = useMutation({
        mutationFn: () => endCourseShareLink(Number(course.id), link.id),
        onSuccess: async () => {
            onNotice({ alert: false, text: __('The link has ended.', 'iarf-network') });
            await queryClient.invalidateQueries({
                queryKey: ['lms-course-share-links', course.id],
            });
        },
        onError: (error: unknown) =>
            onNotice({
                alert: true,
                text: getApiErrorMessage(error, __('The link could not be ended.', 'iarf-network')),
            }),
    });
    const facts = [
        link.works
            ? sprintf(
                  /* translators: %s: the date until which the link works. */
                  __('Works until %s', 'iarf-network'),
                  shareDate(link.expires_at),
              )
            : __('Stopped: the person who made it can no longer share this', 'iarf-network'),
        link.open_count > 0
            ? sprintf(
                  /* translators: %d: how many times the link was opened. */
                  _n('opened once', 'opened %d times', link.open_count, 'iarf-network'),
                  link.open_count,
              )
            : __('not opened yet', 'iarf-network'),
        ...(link.include_live ? [__('includes live meetings', 'iarf-network')] : []),
        ...(link.own || !link.created_by
            ? []
            : [
                  sprintf(
                      /* translators: %s: the name of the person who made the link. */
                      __('made by %s', 'iarf-network'),
                      link.created_by,
                  ),
              ]),
    ];
    return (
        <li className="course-share-link">
            <div className="course-share-link-facts">
                <strong>{link.note || opens}</strong>
                {link.note && <span>{opens}</span>}
                <span>{facts.join(' · ')}</span>
            </div>
            <div className="course-share-link-actions">
                {confirming ? (
                    <>
                        <button
                            type="button"
                            autoFocus
                            onClick={() => end.mutate()}
                            disabled={end.isPending}
                            className="course-dialog-button is-ending"
                        >
                            {end.isPending
                                ? __('Ending…', 'iarf-network')
                                : __('Yes, end it', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={() => setConfirming(false)}
                            disabled={end.isPending}
                            className="course-dialog-button"
                        >
                            {__('Keep it', 'iarf-network')}
                        </button>
                    </>
                ) : (
                    <>
                        {link.works && (
                            <CopyAddress
                                address={address}
                                label={__('Copy', 'iarf-network')}
                                description={link.note || opens}
                                className="course-dialog-button"
                                onRefused={() => setAddressShown(true)}
                            />
                        )}
                        <button
                            type="button"
                            onClick={() => setConfirming(true)}
                            className="course-dialog-button"
                        >
                            {__('End link', 'iarf-network')}
                        </button>
                    </>
                )}
            </div>
            {addressShown && (
                <input
                    type="text"
                    readOnly
                    value={address}
                    aria-label={__('Copy this link by hand', 'iarf-network')}
                    onFocus={(event) => event.currentTarget.select()}
                />
            )}
        </li>
    );
}

/** Make, copy and end the links that open this item's content without signing in. */
export default function ShareLinkManager({
    course,
    rights,
    unit,
    addressOf,
}: {
    course: Course;
    rights: ShareRights;
    /** The session the reader is on, if any. */
    unit: CourseSyllabusItem | null;
    addressOf: (unit: CourseSyllabusItem | null) => string;
}) {
    const queryClient = useQueryClient();
    const id = useId();
    const units = course.syllabus ?? [];
    const mine = new Set(rights.units.map(Number));
    const choices = rights.whole ? units : units.filter((row) => mine.has(Number(row.id)));
    const first =
        unit && choices.some((row) => row.id === unit.id)
            ? Number(unit.id)
            : rights.whole
              ? WHOLE
              : Number(choices[0]?.id ?? WHOLE);
    const [unitId, setUnitId] = useState(first);
    const [days, setDays] = useState(DEFAULT_DAYS);
    const [withLive, setWithLive] = useState(false);
    const [note, setNote] = useState('');

    const queryKey = ['lms-course-share-links', course.id];
    const links = useQuery({
        queryKey,
        queryFn: () => listCourseShareLinks(Number(course.id)),
        staleTime: 30_000,
    });

    const named = (id: number): CourseSyllabusItem | null =>
        units.find((row) => Number(row.id) === id) ?? null;
    const nameOf = (id: number): string =>
        id === WHOLE
            ? wholeItemWords(course.type)
            : (named(id)?.title ?? __('A session that is no longer here', 'iarf-network'));
    const addressFor = (link: CourseShareLink) =>
        withShareToken(addressOf(named(link.unit_id)), link.token);

    const [openedAt] = useState(() => Date.now());
    const liveAhead =
        rights.live &&
        upcomingCourseMeetings(course, openedAt).some(
            (meeting) => unitId === WHOLE || Number(meeting.unit.id) === unitId,
        );

    // What the last make or end said, shown above the list where it can be read.
    const [notice, setNotice] = useState<Notice | null>(null);
    const create = useMutation({
        // The manager shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: () =>
            createCourseShareLink(Number(course.id), {
                unit_id: unitId,
                days,
                include_live: liveAhead && withLive,
                note: note.trim(),
            }),
        onSuccess: async (link) => {
            queryClient.setQueryData<CourseShareLink[]>(queryKey, (rows) => [
                link,
                ...(rows ?? []),
            ]);
            setNote('');
            setWithLive(false);
            // Some browsers only copy at the very moment of the click; the row has its own button.
            const copied = await navigator.clipboard.writeText(addressFor(link)).then(
                () => true,
                () => false,
            );
            setNotice({
                alert: false,
                text: copied
                    ? __('The link is ready and has been copied.', 'iarf-network')
                    : __('The link is ready. Copy it from the list.', 'iarf-network'),
            });
            void queryClient.invalidateQueries({ queryKey });
        },
    });

    if (!rights.whole && choices.length === 0) return null;
    const submit = (event: FormEvent) => {
        event.preventDefault();
        setNotice(null);
        create.mutate();
    };
    const rows = links.data ?? [];

    return (
        <section className="course-share-open" aria-labelledby={`${id}-title`}>
            <Heading as="h3" size="card" weight="bold" id={`${id}-title`} className="m-0">
                {__('Links that open without signing in', 'iarf-network')}
            </Heading>
            <p className="course-share-help">
                {__(
                    'Anyone who has such a link can watch, read and download what it opens, without an account, until it ends. Discussion and participants stay private.',
                    'iarf-network',
                )}
            </p>

            <form onSubmit={submit} className="course-share-form">
                <div>
                    <label htmlFor={`${id}-unit`}>{__('Opens', 'iarf-network')}</label>
                    <select
                        id={`${id}-unit`}
                        value={unitId}
                        onChange={(event) => setUnitId(Number(event.target.value))}
                    >
                        {rights.whole && (
                            <option value={WHOLE}>{wholeItemWords(course.type)}</option>
                        )}
                        {choices.map((row) => (
                            <option key={row.id} value={row.id}>
                                {row.title}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="course-share-form-pair">
                    <div>
                        <label htmlFor={`${id}-days`}>{__('Works for', 'iarf-network')}</label>
                        <select
                            id={`${id}-days`}
                            value={days}
                            onChange={(event) => setDays(Number(event.target.value))}
                        >
                            {DAYS.filter((value) => rights.live || value <= SPEAKER_MAX_DAYS).map(
                                (value) => (
                                    <option key={value} value={value}>
                                        {lasts(value)}
                                    </option>
                                ),
                            )}
                        </select>
                    </div>
                    <div>
                        <label htmlFor={`${id}-note`}>
                            {__('Who it is for (optional)', 'iarf-network')}
                        </label>
                        <input
                            id={`${id}-note`}
                            type="text"
                            maxLength={190}
                            value={note}
                            autoComplete="off"
                            onChange={(event) => setNote(event.target.value)}
                        />
                    </div>
                </div>
                {liveAhead && (
                    <label className="course-share-live">
                        <input
                            type="checkbox"
                            checked={withLive}
                            onChange={(event) => setWithLive(event.target.checked)}
                        />
                        <span>
                            {__('Let them join the live meeting too', 'iarf-network')}
                            <small>
                                {__('They will see the Zoom link and passcode.', 'iarf-network')}
                            </small>
                        </span>
                    </label>
                )}
                {create.isError && (
                    <p role="alert" className="course-share-error">
                        {getApiErrorMessage(
                            create.error,
                            __('The link could not be made. Please try again.', 'iarf-network'),
                        )}
                    </p>
                )}
                <button type="submit" disabled={create.isPending} className="course-dialog-primary">
                    {create.isPending
                        ? __('Making the link…', 'iarf-network')
                        : __('Make a link', 'iarf-network')}
                </button>
            </form>
            {notice && (
                <p
                    role={notice.alert ? 'alert' : 'status'}
                    className={notice.alert ? 'course-share-error' : 'course-share-status'}
                >
                    {notice.text}
                </p>
            )}

            {links.isError && (
                <p role="alert" className="course-share-error">
                    {__('Your links could not be loaded.', 'iarf-network')}{' '}
                    <button type="button" onClick={() => void links.refetch()}>
                        {__('Try again', 'iarf-network')}
                    </button>
                </p>
            )}
            {rows.length > 0 && (
                <>
                    <Heading as="h4" size="widget" weight="bold" className="m-0">
                        {__('Links in use', 'iarf-network')}
                    </Heading>
                    <ul className="course-share-links" role="list">
                        {rows.map((link) => (
                            <LinkRow
                                key={link.id}
                                course={course}
                                link={link}
                                opens={nameOf(link.unit_id)}
                                address={addressFor(link)}
                                onNotice={setNotice}
                            />
                        ))}
                    </ul>
                    <p className="course-share-help">
                        {__(
                            'Ending a link closes the content at once. The address of a YouTube video or an outside page that someone has already opened stays known to them.',
                            'iarf-network',
                        )}
                    </p>
                </>
            )}
        </section>
    );
}
