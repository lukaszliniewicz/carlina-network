import Heading from '@/shared/components/ui/Heading';
import { useEffect, useId, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    buildCourseDraftPreviewUrl,
    grantCoursePreviewAccess,
    listCoursePreviewAccess,
    revokeCoursePreviewAccess,
    searchCourseStaffCandidates,
    type CoursePreviewDurationDays,
} from '@/api';
import type { Course, CoursePreviewGrant } from '@/types';
import Icon from '@/shared/components/Icon';
import ScopedPortal from '@/shared/components/ScopedPortal';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { formatStoredUtcTime } from '@/features/lms/utils/storedUtcTime';

type Props = { course: Course };

const DURATIONS: CoursePreviewDurationDays[] = [1, 7, 30];

function formatExpiry(iso: string): string {
    return (
        formatStoredUtcTime(iso, displayLocale(), { dateStyle: 'medium', timeStyle: 'short' }) ??
        (iso || __('unknown', 'iarf-network'))
    );
}

function GrantRow({ courseId, grant }: { courseId: number; grant: CoursePreviewGrant }) {
    const queryClient = useQueryClient();
    const [confirming, setConfirming] = useState(false);
    const [error, setError] = useState('');
    const revoke = useMutation({
        mutationFn: () => revokeCoursePreviewAccess(courseId, grant.user_id),
        onSuccess: async () => {
            await queryClient.invalidateQueries({
                queryKey: ['lms-course-preview-access', courseId],
            });
            setConfirming(false);
            toast.success(
                grant.display_name
                    ? sprintf(
                          /* translators: %s: the member whose preview access was revoked. */
                          __(
                              'Preview access for %s revoked. It stops working on their next request.',
                              'iarf-network',
                          ),
                          grant.display_name,
                      )
                    : sprintf(
                          /* translators: %d: the member ID. */
                          __(
                              'Preview access for user %d revoked. It stops working on their next request.',
                              'iarf-network',
                          ),
                          grant.user_id,
                      ),
            );
        },
        onError: (failure: unknown) =>
            setError(
                getApiErrorMessage(failure, __('The grant could not be revoked.', 'iarf-network')),
            ),
    });
    return (
        <li className="flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 px-3 py-2.5">
            <div className="min-w-0 flex-1">
                <p className="m-0 truncate text-sm font-bold">
                    {grant.display_name ||
                        sprintf(
                            /* translators: %d: the member ID. */
                            __('User %d', 'iarf-network'),
                            grant.user_id,
                        )}
                </p>
                <p className="m-0 text-xs text-gray-600">
                    {grant.status === 'active'
                        ? sprintf(
                              /* translators: %s: the date and time the preview access expires. */
                              __('Expires %s', 'iarf-network'),
                              formatExpiry(grant.expires_at),
                          )
                        : grant.status === 'expired'
                          ? sprintf(
                                /* translators: %s: the date and time the preview access expired. */
                                __('Expired %s', 'iarf-network'),
                                formatExpiry(grant.expires_at),
                            )
                          : __('Revoked', 'iarf-network')}
                    {' · '}
                    {__('read-only draft preview only', 'iarf-network')}
                </p>
            </div>
            {grant.status === 'active' &&
                (confirming ? (
                    <>
                        <button
                            type="button"
                            onClick={() => revoke.mutate()}
                            disabled={revoke.isPending}
                            className="rounded-lg bg-red-700 px-3 py-1.5 text-xs font-bold text-white disabled:opacity-50"
                        >
                            {revoke.isPending
                                ? __('Revoking…', 'iarf-network')
                                : __('Confirm revoke', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setConfirming(false);
                                setError('');
                            }}
                            disabled={revoke.isPending}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-bold disabled:opacity-50"
                        >
                            {__('Keep', 'iarf-network')}
                        </button>
                    </>
                ) : (
                    <button
                        type="button"
                        onClick={() => {
                            setError('');
                            setConfirming(true);
                        }}
                        className="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-bold hover:bg-gray-50"
                    >
                        {__('Revoke', 'iarf-network')}
                    </button>
                ))}
            {error && (
                <p role="alert" className="m-0 w-full text-xs text-red-800">
                    {error}
                </p>
            )}
        </li>
    );
}

function PreviewAccessDialog({ course, onClose }: Props & { onClose: () => void }) {
    const queryClient = useQueryClient();
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const searchId = useId();
    const [search, setSearch] = useState('');
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [duration, setDuration] = useState<CoursePreviewDurationDays>(7);
    const [formError, setFormError] = useState('');
    const [copied, setCopied] = useState(false);
    useDocumentScrollLock();

    useEffect(() => {
        const dialog = dialogRef.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);

    const close = () => {
        dialogRef.current?.close();
        onClose();
    };

    const draftLink = buildCourseDraftPreviewUrl(course.id);
    const queryKey = ['lms-course-preview-access', course.id];
    const grantsQuery = useQuery({
        queryKey,
        queryFn: () => listCoursePreviewAccess(course.id),
        staleTime: 30_000,
    });
    const candidatesQuery = useQuery({
        queryKey: ['lms-course-preview-candidates', course.id, search],
        queryFn: () => searchCourseStaffCandidates(course.id, search),
        enabled: search.trim().length >= 3,
        staleTime: 60_000,
    });

    const grant = useMutation({
        mutationFn: () => {
            if (!selectedId) throw new Error(__('Choose a person first.', 'iarf-network'));
            return grantCoursePreviewAccess(course.id, selectedId, duration);
        },
        onSuccess: async (response) => {
            await queryClient.invalidateQueries({ queryKey });
            setSelectedId(null);
            setSearch('');
            setFormError('');
            toast.success(
                sprintf(
                    /* translators: %s: the date and time the preview access expires. */
                    __(
                        'Read-only preview granted until %s. It never allows editing.',
                        'iarf-network',
                    ),
                    formatExpiry(response.grant.expires_at),
                ),
            );
        },
        onError: (failure: unknown) =>
            setFormError(
                getApiErrorMessage(failure, __('The grant could not be created.', 'iarf-network')),
            ),
    });

    const copyLink = async () => {
        try {
            await navigator.clipboard.writeText(draftLink);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2500);
        } catch {
            setFormError(__('Copy failed. Select the link text manually.', 'iarf-network'));
        }
    };

    const candidates = candidatesQuery.data?.users ?? [];
    const grants = grantsQuery.data?.grants ?? [];

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                onCancel={(event) => {
                    event.preventDefault();
                    close();
                }}
                className="fixed inset-0 m-auto max-h-[calc(100dvh-24px)] w-[calc(100vw-24px)] max-w-2xl overflow-y-auto rounded-2xl border border-gray-200 bg-white p-0 text-gray-900 shadow-2xl backdrop:bg-slate-950/60"
            >
                <header className="flex items-center justify-between gap-3 border-b border-gray-100 px-5 py-4">
                    <Heading
                        as="h2"
                        size="card"
                        weight="bold"
                        id={titleId}
                        className="m-0 text-lg font-bold"
                    >
                        {__('Draft preview access', 'iarf-network')}
                    </Heading>
                    <button
                        type="button"
                        onClick={close}
                        aria-label={__('Close draft preview access', 'iarf-network')}
                        className="rounded-lg p-2 text-gray-500 hover:bg-gray-100"
                    >
                        <Icon name="xmark" />
                    </button>
                </header>
                <div className="space-y-5 p-5">
                    <p className="m-0 rounded-xl bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-950">
                        {__(
                            'Read-only. Grantees see the working draft exactly as learners would, including unpublished changes. They cannot edit, publish, translate, manage, or see rosters or emails.',
                            'iarf-network',
                        )}
                    </p>

                    <section
                        aria-label={__('Draft share link', 'iarf-network')}
                        className="space-y-2"
                    >
                        <Heading
                            as="h3"
                            size="widget"
                            weight="bold"
                            className="m-0 text-sm font-bold"
                        >
                            {__('Draft share link', 'iarf-network')}
                        </Heading>
                        <div className="flex flex-wrap items-stretch gap-2">
                            <input
                                type="text"
                                readOnly
                                value={draftLink}
                                aria-label={__('Read-only draft preview link', 'iarf-network')}
                                onFocus={(event) => event.currentTarget.select()}
                                className="min-w-0 flex-1 rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm"
                            />
                            <button
                                type="button"
                                onClick={() => {
                                    void copyLink();
                                }}
                                className="rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90"
                            >
                                {copied
                                    ? __('Copied', 'iarf-network')
                                    : __('Copy link', 'iarf-network')}
                            </button>
                        </div>
                        <p className="m-0 text-xs text-gray-600">
                            {__(
                                'The link only works when signed in to a manager or actively granted account, and stops working when the grant expires or is revoked.',
                                'iarf-network',
                            )}
                        </p>
                    </section>

                    <section
                        aria-label={__('Granted accounts', 'iarf-network')}
                        className="space-y-2"
                    >
                        <Heading
                            as="h3"
                            size="widget"
                            weight="bold"
                            className="m-0 text-sm font-bold"
                        >
                            {__('Granted accounts', 'iarf-network')}
                        </Heading>
                        {grantsQuery.isPending && (
                            <p role="status" className="m-0 text-sm text-gray-600">
                                {__('Loading grants…', 'iarf-network')}
                            </p>
                        )}
                        {grantsQuery.isError && (
                            <div
                                role="alert"
                                className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
                            >
                                {getApiErrorMessage(
                                    grantsQuery.error,
                                    __('Grants could not be loaded.', 'iarf-network'),
                                )}
                                <p className="mb-0 mt-2">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            void grantsQuery.refetch();
                                        }}
                                        className="font-bold underline"
                                    >
                                        {__('Try again', 'iarf-network')}
                                    </button>
                                </p>
                            </div>
                        )}
                        {grantsQuery.isSuccess && grants.length === 0 && (
                            <p className="m-0 text-sm text-gray-600">
                                {__('No preview grants yet.', 'iarf-network')}
                            </p>
                        )}
                        {grants.length > 0 && (
                            <ul className="m-0 list-none space-y-2 p-0">
                                {grants.map((item) => (
                                    <GrantRow
                                        key={item.user_id}
                                        courseId={course.id}
                                        grant={item}
                                    />
                                ))}
                            </ul>
                        )}
                    </section>

                    <section
                        aria-label={__('Grant preview access', 'iarf-network')}
                        className="space-y-3 rounded-xl border border-gray-200 p-4"
                    >
                        <Heading
                            as="h3"
                            size="widget"
                            weight="bold"
                            className="m-0 text-sm font-bold"
                        >
                            {__('Grant preview access', 'iarf-network')}
                        </Heading>
                        <div>
                            <label
                                htmlFor={searchId}
                                className="mb-1 block text-xs font-bold text-gray-700"
                            >
                                {__('Find an approved Network account', 'iarf-network')}
                            </label>
                            <input
                                id={searchId}
                                type="search"
                                value={search}
                                autoComplete="off"
                                onChange={(event) => {
                                    setSearch(event.target.value);
                                    setSelectedId(null);
                                    setFormError('');
                                }}
                                placeholder={__('Type at least 3 characters', 'iarf-network')}
                                className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                            />
                        </div>
                        {candidatesQuery.isPending && search.trim().length >= 3 && (
                            <p role="status" className="m-0 text-xs text-gray-600">
                                {__('Searching…', 'iarf-network')}
                            </p>
                        )}
                        {candidates.length > 0 && (
                            <ul className="m-0 max-h-44 list-none space-y-1 overflow-y-auto p-0">
                                {candidates.map((user) => (
                                    <li key={user.id}>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSelectedId(user.id);
                                                setFormError('');
                                            }}
                                            aria-pressed={selectedId === user.id}
                                            className={`w-full rounded-lg border px-3 py-2 text-left text-sm ${selectedId === user.id ? 'border-primary bg-blue-50 font-bold' : 'border-gray-200 hover:bg-gray-50'}`}
                                        >
                                            {user.display_name}{' '}
                                            <span className="text-xs text-gray-500">
                                                ({user.slug})
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <fieldset className="m-0 border-0 p-0">
                            <legend className="mb-1 px-0 text-xs font-bold text-gray-700">
                                {__('Grant lasts', 'iarf-network')}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {DURATIONS.map((days) => (
                                    <button
                                        key={days}
                                        type="button"
                                        onClick={() => setDuration(days)}
                                        aria-pressed={duration === days}
                                        className={`rounded-lg border px-3 py-1.5 text-sm font-bold ${duration === days ? 'border-primary bg-blue-50' : 'border-gray-300 hover:bg-gray-50'}`}
                                    >
                                        {sprintf(
                                            /* translators: %d: the number of days the preview access lasts. */
                                            _n('%d day', '%d days', days, 'iarf-network'),
                                            days,
                                        )}
                                    </button>
                                ))}
                            </div>
                        </fieldset>
                        {formError && (
                            <p role="alert" className="m-0 text-sm text-red-800">
                                {formError}
                            </p>
                        )}
                        <button
                            type="button"
                            onClick={() => {
                                setFormError('');
                                grant.mutate();
                            }}
                            disabled={!selectedId || grant.isPending}
                            className="rounded-lg bg-primary px-4 py-2.5 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                        >
                            {grant.isPending
                                ? __('Granting…', 'iarf-network')
                                : __('Grant read-only preview', 'iarf-network')}
                        </button>
                    </section>
                </div>
                <footer className="flex justify-end border-t border-gray-100 bg-gray-50 px-5 py-4">
                    <button
                        type="button"
                        onClick={close}
                        className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold"
                    >
                        {__('Done', 'iarf-network')}
                    </button>
                </footer>
            </dialog>
        </ScopedPortal>
    );
}

/**
 * Manager trigger plus dialog. The parent imports this into the course
 * header; the panel hides itself without preview-management permission and
 * never touches CourseView, CourseContext, or the getCourse wiring.
 */
export default function CoursePreviewAccessPanel({
    course,
    triggerClassName,
}: Props & { triggerClassName?: string }) {
    const [open, setOpen] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);
    if (!course.capabilities?.can_manage_preview_access) return null;
    const close = () => {
        setOpen(false);
        triggerRef.current?.focus();
    };
    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                onClick={() => setOpen(true)}
                className={
                    triggerClassName ||
                    'inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-gray-800 hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary'
                }
            >
                <Icon name="eye" />
                {__('Preview access', 'iarf-network')}
            </button>
            {open && <PreviewAccessDialog course={course} onClose={close} />}
        </>
    );
}
