import { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    deleteRegister,
    getRegister,
    saveRegister,
    type RegisterPerson,
    type SessionRegister as Register,
} from '@/api/lms/registers';
import { Button, Heading } from '@/shared/components/ui';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import TextField from '@/shared/components/ui/TextField';
import { confirmDialog, toast } from '@/shared/feedback';
import { formatMinutes } from '@/shared/i18n/locale';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorCode, getApiErrorMessage } from '@/shared/utils/errors';
import { nameInitials } from '@/shared/utils/nameInitials';
import { Notice } from '../components/WorkspacePrimitives';
import { formatDateTime } from '../components/workspaceFormatters';
import {
    everyoneExpected,
    marksOf,
    possible,
    presentLine,
    sameTicks,
    savedTicks,
    typedLine,
    type Ticks,
} from './registerDraft';

const LONG_LIST = 15;
const DAY_MINUTES = 1440;

/** The register on the screen is no longer the one that is stored, so it has to be read again. */
const isOutdated = (error: unknown) =>
    ['register_changed', 'register_unknown_person'].includes(getApiErrorCode(error) ?? '');

/** The picture beside the name. It carries no online dot: who is online now says nothing about then. */
function Face({ person }: { person: RegisterPerson }) {
    const shape = 'h-9 w-9 shrink-0 rounded-full';
    return person.avatar_url ? (
        <img
            src={person.avatar_url}
            alt=""
            loading="lazy"
            className={`${shape} bg-gray-100 object-cover`}
        />
    ) : (
        <span
            aria-hidden="true"
            className={`${shape} flex items-center justify-center bg-blue-50 text-xs font-medium text-primary`}
        >
            {nameInitials(person.name)}
        </span>
    );
}

function PersonRow({
    person,
    minutes,
    whole,
    editMinutes,
    disabled,
    change,
}: {
    person: RegisterPerson;
    minutes: number | undefined;
    whole: number;
    editMinutes: boolean;
    disabled: boolean;
    change: (minutes: number | undefined) => void;
}) {
    const present = minutes !== undefined;
    const note = person.left
        ? __('No longer in the course', 'iarf-network')
        : person.joined_later
          ? __('Enrolled after this session', 'iarf-network')
          : '';
    return (
        <li className="flex items-center gap-3 pe-4 sm:pe-5">
            <label className="flex min-w-0 flex-1 cursor-pointer items-center gap-3 py-3 ps-4 sm:ps-5">
                <input
                    type="checkbox"
                    checked={present}
                    disabled={disabled}
                    onChange={(event) => change(event.target.checked ? whole : undefined)}
                    className="h-5 w-5 shrink-0 accent-primary"
                />
                <Face person={person} />
                <span className="min-w-0">
                    <span className="block break-words text-sm font-semibold text-gray-900">
                        {person.name}
                    </span>
                    {note && <span className="block text-xs text-gray-600">{note}</span>}
                </span>
            </label>
            {present && editMinutes ? (
                <label className="flex shrink-0 items-center gap-2 text-sm text-gray-600">
                    <span className="sr-only">
                        {sprintf(
                            /* translators: %s: name of a person who was at the session. */
                            __('Minutes for %s', 'iarf-network'),
                            person.name,
                        )}
                    </span>
                    <input
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={DAY_MINUTES}
                        value={minutes || ''}
                        disabled={disabled}
                        onChange={(event) =>
                            change(
                                Math.min(
                                    DAY_MINUTES,
                                    Math.max(0, Math.round(Number(event.target.value))),
                                ),
                            )
                        }
                        // An emptied field means the whole session again.
                        onBlur={() => minutes === 0 && change(whole)}
                        className="w-20 rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-end text-gray-900"
                    />
                    <span aria-hidden="true">{_x('min', 'minutes', 'iarf-network')}</span>
                </label>
            ) : (
                present &&
                minutes !== whole && (
                    <span className="shrink-0 text-sm text-gray-600">{formatMinutes(minutes)}</span>
                )
            )}
        </li>
    );
}

function RegisterForm({
    courseId,
    register,
    onDirtyChange,
    accept,
    reload,
    back,
}: {
    courseId: number;
    register: Register;
    onDirtyChange: (dirty: boolean) => void;
    accept: (register: Register) => void;
    reload: () => Promise<void>;
    back: () => void;
}) {
    const { people, session, revision } = register;
    const saved = useMemo(() => savedTicks(people), [people]);
    const [ticks, setTicks] = useState<Ticks>(saved);
    const [editMinutes, setEditMinutes] = useState(false);
    const [search, setSearch] = useState('');
    const dirty = !sameTicks(ticks, saved);
    useEffect(() => {
        onDirtyChange(dirty);
        return () => onDirtyChange(false);
    }, [dirty, onDirtyChange]);

    const change = (userId: number, minutes: number | undefined) =>
        setTicks((current) => {
            const next = new Map(current);
            if (minutes === undefined) next.delete(userId);
            else next.set(userId, minutes);
            return next;
        });

    const save = useMutation({
        mutationFn: () =>
            saveRegister(courseId, session.session_id, { revision, marks: marksOf(people, ticks) }),
        onSuccess: (result) => {
            toast.success(
                result.counts_for_completion
                    ? __(
                          'Register saved. Who has completed the course is worked out again within a few minutes.',
                          'iarf-network',
                      )
                    : __('Register saved.', 'iarf-network'),
            );
            accept(result);
        },
        onError: (error) => {
            if (isOutdated(error)) return;
            toast.error(
                getApiErrorMessage(error, __('The register could not be saved.', 'iarf-network')),
            );
        },
    });
    const remove = useMutation({
        mutationFn: () => deleteRegister(courseId, session.session_id, revision),
        onSuccess: (result) => {
            toast.success(__('Register deleted.', 'iarf-network'));
            if (result.session) accept(result);
            else back();
        },
        onError: (error) => {
            if (isOutdated(error)) return;
            toast.error(
                getApiErrorMessage(error, __('The register could not be deleted.', 'iarf-network')),
            );
        },
    });
    const askRemove = async () => {
        const sure = await confirmDialog({
            title: __('Delete this register?', 'iarf-network'),
            message: __(
                "Everyone's mark for this session is deleted and their attendance is added up again. This cannot be undone.",
                'iarf-network',
            ),
            confirmLabel: __('Delete register', 'iarf-network'),
            tone: 'danger',
        });
        if (sure) remove.mutate();
    };

    const busy = save.isPending || remove.isPending;
    const outdated = [save.error, remove.error].find(isOutdated);
    const locked = busy || Boolean(outdated) || !session.open;
    const everyone = everyoneExpected(register, ticks);
    const needle = search.trim().toLocaleLowerCase();
    const shown = needle
        ? people.filter((person) => person.name.toLocaleLowerCase().includes(needle))
        : people;

    if (people.length === 0)
        return (
            <p className="text-gray-600">
                {__('Nobody is enrolled in this course yet.', 'iarf-network')}
            </p>
        );

    return (
        <div className="space-y-4">
            {!session.open && (
                <Notice
                    title={sprintf(
                        /* translators: %s: date and time. */
                        __('You can take this register from %s.', 'iarf-network'),
                        formatDateTime(session.opens_at),
                    )}
                />
            )}
            {session.open && register.typed_minutes > 0 && (
                <Notice title={typedLine(register.typed_minutes)} />
            )}
            {!register.complete && (
                <Notice
                    tone="amber"
                    title={__('This course has more than 1,000 participants.', 'iarf-network')}
                >
                    {__('The first 1,000 by name are listed here.', 'iarf-network')}
                </Notice>
            )}
            <div className="flex flex-wrap items-center gap-2">
                {session.open && (
                    <>
                        <Button
                            variant="outline"
                            icon="check-double"
                            disabled={locked || everyone.size === ticks.size}
                            label={__('All present', 'iarf-network')}
                            onClick={() => setTicks(everyone)}
                        />
                        <Button
                            variant="ghost"
                            aria-pressed={editMinutes}
                            disabled={locked || ticks.size === 0}
                            label={
                                editMinutes
                                    ? __('Hide minutes', 'iarf-network')
                                    : __('Came late or left early?', 'iarf-network')
                            }
                            onClick={() => setEditMinutes(!editMinutes)}
                        />
                    </>
                )}
                {people.length > LONG_LIST && (
                    <div className="ms-auto w-full sm:w-56">
                        <TextField
                            icon="search"
                            fieldSize="sm"
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            aria-label={__('Find a person', 'iarf-network')}
                            placeholder={__('Find a person', 'iarf-network')}
                        />
                    </div>
                )}
            </div>
            <ul
                aria-label={__('Who was there', 'iarf-network')}
                className="m-0 list-none divide-y divide-gray-200 rounded-xl border border-gray-200 bg-white p-0"
            >
                {shown.map((person) => (
                    <PersonRow
                        key={person.user_id}
                        person={person}
                        minutes={ticks.get(person.user_id)}
                        whole={session.minutes}
                        editMinutes={editMinutes}
                        disabled={locked}
                        change={(minutes) => change(person.user_id, minutes)}
                    />
                ))}
                {shown.length === 0 && (
                    <li className="px-5 py-4 text-sm text-gray-600">
                        {__('Nobody here has that name.', 'iarf-network')}
                    </li>
                )}
            </ul>
            {Boolean(outdated) && (
                <div role="alert">
                    <Notice
                        tone="amber"
                        title={
                            getApiErrorCode(outdated) === 'register_changed'
                                ? __(
                                      'Somebody else saved this register in the meantime.',
                                      'iarf-network',
                                  )
                                : __(
                                      'Somebody on this list has left the course in the meantime.',
                                      'iarf-network',
                                  )
                        }
                    >
                        <p className="mb-3 mt-0">
                            {__(
                                'Your changes are not saved. Load the register again, then add what is missing.',
                                'iarf-network',
                            )}
                        </p>
                        <Button
                            label={__('Load the register again', 'iarf-network')}
                            onClick={() => void reload()}
                        />
                    </Notice>
                </div>
            )}
            {(session.open || revision > 0) && (
                <div className="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-3 border-t border-gray-200 bg-white px-1 py-3">
                    {session.open && (
                        <Button
                            variant="primary"
                            disabled={locked || (!dirty && revision > 0)}
                            label={
                                save.isPending
                                    ? __('Saving…', 'iarf-network')
                                    : __('Save register', 'iarf-network')
                            }
                            onClick={() => save.mutate()}
                        />
                    )}
                    <span role="status" className="text-sm font-semibold text-gray-900">
                        {presentLine(ticks.size, possible(people, ticks))}
                    </span>
                    {revision > 0 && (
                        <div className="ms-auto">
                            <Button
                                variant="danger"
                                disabled={busy || Boolean(outdated)}
                                label={__('Delete register', 'iarf-network')}
                                onClick={() => void askRemove()}
                            />
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/** The register of one session: everybody in the course with a tick box. */
export default function SessionRegister({
    courseId,
    sessionId,
    onDirtyChange,
    back,
}: {
    courseId: number;
    sessionId: number;
    onDirtyChange: (dirty: boolean) => void;
    back: () => void;
}) {
    const queryClient = useQueryClient();
    const pageRef = useRef<HTMLDivElement>(null);
    // The form starts again after a save, so the button that had the focus is gone. The page stays where it is.
    const startAgain = () => pageRef.current?.focus({ preventScroll: true });
    const queryKey = ['lms-register', courseId, sessionId];
    const query = useQuery({
        queryKey,
        queryFn: ({ signal }) => getRegister(courseId, sessionId, signal),
        // Ticks are entered over this answer, so it is fresh each time and never swapped meanwhile.
        staleTime: Infinity,
        gcTime: 0,
        refetchOnReconnect: false,
    });
    const accept = (register: Register) => {
        queryClient.setQueryData(queryKey, register);
        startAgain();
        for (const key of [
            'lms-registers',
            'lms-learning-participants',
            'lms-learning-participant',
            'lms-learning-summary',
        ])
            void queryClient.invalidateQueries({ queryKey: [key, courseId] });
    };
    const register = query.data;

    if (query.isLoadingError)
        return (
            <LoadFailed
                query={query}
                message={__('The register could not be loaded.', 'iarf-network')}
                refused={__('This session has no register.', 'iarf-network')}
            />
        );
    if (!register)
        return (
            <p role="status" className="text-gray-600">
                {__('Loading the register…', 'iarf-network')}
            </p>
        );
    const { session } = register;
    const by = register.updated_by ?? register.taken_by;
    return (
        <div
            ref={pageRef}
            tabIndex={-1}
            role="group"
            aria-label={session.title}
            className="outline-none"
        >
            <header className="mb-5">
                <Heading as="h2" size="section">
                    {session.title}
                </Heading>
                <p className="mt-1 text-sm text-gray-600">
                    {formatDateTime(session.start)} · {formatMinutes(session.minutes)}
                </p>
                {session.taken && session.updated_at && (
                    <p className="mt-1 text-sm text-gray-600">
                        {by
                            ? sprintf(
                                  /* translators: 1: date and time, 2: name of a person. */
                                  __('Last saved %1$s by %2$s', 'iarf-network'),
                                  formatDateTime(session.updated_at),
                                  by,
                              )
                            : sprintf(
                                  /* translators: %s: date and time. */
                                  __('Last saved %s', 'iarf-network'),
                                  formatDateTime(session.updated_at),
                              )}
                    </p>
                )}
                {!session.in_plan && (
                    <p className="mt-1 text-sm text-gray-600">
                        {__(
                            'This session is no longer in the course plan. Its attendance still counts.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </header>
            <RegisterForm
                // A saved or reloaded register starts the form again from what is stored.
                key={`${register.revision}-${query.dataUpdatedAt}`}
                courseId={courseId}
                register={register}
                onDirtyChange={onDirtyChange}
                accept={accept}
                reload={async () => {
                    const { isError } = await query.refetch();
                    if (isError)
                        toast.error(__('The register could not be loaded.', 'iarf-network'));
                    else startAgain();
                }}
                back={() => {
                    void queryClient.invalidateQueries({ queryKey: ['lms-registers', courseId] });
                    back();
                }}
            />
        </div>
    );
}
