import { publicRoleLabel } from '../../../utils/contributorLabels';
import React, { useState } from 'react';
import { useFieldArray, useWatch, type Control, type UseFormRegister } from 'react-hook-form';
import { useMutation, useQuery } from '@tanstack/react-query';
import {
    saveLibraryAuthor,
    discoverLibraryAuthors,
    ensureNetworkAuthor,
    type LibraryAuthorCreationPreview,
    type LibraryAuthorSearchResult,
} from '@/api';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    PUBLIC_COURSE_CONTRIBUTOR_ROLES,
    type CourseBasicFormValues,
    type CourseManagerSummary,
} from '../courseWizardTypes';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    control: Control<CourseBasicFormValues>;
    register: UseFormRegister<CourseBasicFormValues>;
    isAdmin: boolean;
    manager?: CourseManagerSummary | null;
    courseId?: string | number | null;
    courseType?: CourseBasicFormValues['type'];
    onManagerSearch: () => void;
    /** Speakers are Library authors: without the Library their sections are not offered. */
    libraryConnected: boolean;
}

interface AuthorDraft {
    name: string;
    network_user_id: string;
    entity_type: 'person' | 'corporate';
    bio: string;
}

export default function CourseIdentityEditor({
    control,
    register,
    isAdmin,
    manager,
    courseId,
    courseType,
    onManagerSearch,
    libraryConnected,
}: Props) {
    const [search, setSearch] = useState('');
    const [target, setTarget] = useState<'contributors' | 'organisers'>('contributors');
    const [showCreate, setShowCreate] = useState(false);
    const [draft, setDraft] = useState<AuthorDraft>({
        name: '',
        network_user_id: '',
        entity_type: 'person',
        bio: '',
    });
    const [duplicatePreview, setDuplicatePreview] = useState<LibraryAuthorCreationPreview | null>(
        null,
    );
    // A changed draft is not the one that was checked for duplicates, so the check is dropped.
    const updateDraft = (update: (current: AuthorDraft) => AuthorDraft) => {
        setDraft(update);
        setDuplicatePreview(null);
    };

    const contributors = useFieldArray({ control, name: 'contributors', keyName: 'fieldKey' });
    const organisers = useFieldArray({ control, name: 'organisers', keyName: 'fieldKey' });
    const contributorValues = useWatch({ control, name: 'contributors' }) || [];
    const organiserValues = useWatch({ control, name: 'organisers' }) || [];
    const managerId = Number(useWatch({ control, name: 'manager_user_id' }) || 0);

    const authorsQuery = useQuery({
        queryKey: ['lms-library-author-discovery', search, courseId],
        queryFn: () => discoverLibraryAuthors(search.trim(), courseId || undefined),
        enabled: search.trim().length >= 2,
        staleTime: 30_000,
    });

    const networkAuthorMutation = useMutation({
        mutationFn: (userId: number) => ensureNetworkAuthor(userId, courseId || undefined),
        onSuccess: (result) => {
            const author = result.author;
            if (
                !Number.isSafeInteger(author?.id) ||
                author.id < 1 ||
                author.id !== result.identity?.library_author_id
            ) {
                toast.error(
                    __(
                        'The Library author could not be verified. Search again before selecting.',
                        'iarf-network',
                    ),
                );
                return;
            }
            addAuthor({
                library_author_id: author.id,
                name: author.name,
                author_type: 'network',
                entity_type: 'person',
                network_user_id: result.identity.network_user_id,
            });
            toast.success(__('Library author selected.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not select this Network user.', 'iarf-network'),
                ),
            ),
    });
    const networkCandidates = (authorsQuery.data?.network_candidates || []).filter(
        (candidate) =>
            !candidate.library_author_id ||
            !authorsQuery.data?.authors.some(
                (author) => author.library_author_id === candidate.library_author_id,
            ),
    );

    const authorMutation = useMutation({
        mutationFn: (apply: boolean) =>
            saveLibraryAuthor({
                ...draft,
                network_user_id: Number(draft.network_user_id || 0),
                course_id: courseId || undefined,
                apply,
            }),
        onSuccess: (result, apply) => {
            if (!apply) {
                if ('dry_run' in result) setDuplicatePreview(result);
                return;
            }
            if (!('author' in result)) return;
            const authorId = Number(result?.author?.id || 0);
            if (!authorId) return;
            addAuthor({
                library_author_id: authorId,
                name: result.author.name || draft.name,
                author_type:
                    result.author.author_type || (draft.network_user_id ? 'network' : 'custom'),
                entity_type: result.author.entity_type || draft.entity_type,
                network_user_id:
                    result.author.network_user_id ?? Number(draft.network_user_id || 0),
            });
            setShowCreate(false);
            setDuplicatePreview(null);
            setDraft({ name: '', network_user_id: '', entity_type: 'person', bio: '' });
            toast.success(__('Library author created and selected.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Could not create Library author.', 'iarf-network')),
            ),
    });

    const addAuthor = (author: LibraryAuthorSearchResult) => {
        if (target === 'organisers') {
            if (
                organiserValues.some(
                    (row) => Number(row.library_author_id) === Number(author.library_author_id),
                )
            )
                return;
            organisers.append({
                ...author,
                role: 'organiser',
                display_name: '',
                sort_order: organiserValues.length,
                grant_access: false,
                receive_notifications: false,
            });
        } else {
            if (
                contributorValues.some(
                    (row) => Number(row.library_author_id) === Number(author.library_author_id),
                )
            )
                return;
            const defaultRole = ['webinar', 'event'].includes(courseType || '')
                ? 'speaker'
                : courseType === 'series'
                  ? 'leader'
                  : 'instructor';
            contributors.append({
                ...author,
                role: defaultRole,
                display_name: '',
                sort_order: contributorValues.length,
                grant_access: false,
                receive_notifications: false,
            });
        }
        setSearch('');
    };

    const renderRows = (kind: 'contributors' | 'organisers') => {
        const fieldArray = kind === 'contributors' ? contributors : organisers;
        const values = kind === 'contributors' ? contributorValues : organiserValues;
        if (!fieldArray.fields.length) {
            return (
                <p className="rounded-lg border border-dashed border-gray-200 p-4 text-sm text-gray-500">
                    {kind === 'organisers'
                        ? __('No organisers selected.', 'iarf-network')
                        : __('No contributors selected.', 'iarf-network')}
                </p>
            );
        }
        return fieldArray.fields.map((field, index) => {
            const value = values[index] || field;
            const registeredPerson =
                value.author_type === 'network' && value.entity_type !== 'corporate';
            return (
                <div
                    key={field.fieldKey}
                    className="rounded-lg border border-gray-200 bg-white p-4"
                >
                    <div className="flex items-start gap-3">
                        {value.photo_url ? (
                            <img
                                src={value.photo_url}
                                alt=""
                                className="h-11 w-11 rounded-full object-cover"
                            />
                        ) : (
                            <div className="flex h-11 w-11 items-center justify-center rounded-full bg-gray-100 text-gray-600">
                                <Icon name={kind === 'organisers' ? 'building' : 'user'} />
                            </div>
                        )}
                        <div className="min-w-0 flex-1">
                            <div className="font-bold text-gray-900">
                                {value.name ||
                                    sprintf(
                                        __('Library author #%s', 'iarf-network'),
                                        value.library_author_id,
                                    )}
                            </div>
                            <div className="text-xs text-gray-500">
                                {__('Linked Library profile', 'iarf-network')}
                            </div>
                        </div>
                        <div className="flex gap-1">
                            <button
                                type="button"
                                disabled={index === 0}
                                onClick={() => fieldArray.move(index, index - 1)}
                                className="rounded p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-30"
                                aria-label={__('Move up', 'iarf-network')}
                            >
                                <Icon name="chevron-up" />
                            </button>
                            <button
                                type="button"
                                disabled={index === fieldArray.fields.length - 1}
                                onClick={() => fieldArray.move(index, index + 1)}
                                className="rounded p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-30"
                                aria-label={__('Move down', 'iarf-network')}
                            >
                                <Icon name="chevron-down" />
                            </button>
                            <button
                                type="button"
                                onClick={() => fieldArray.remove(index)}
                                className="rounded p-2 text-red-500 hover:bg-red-50"
                                aria-label={__('Remove', 'iarf-network')}
                            >
                                <Icon name="trash" />
                            </button>
                        </div>
                    </div>
                    <input
                        type="hidden"
                        {...register(`${kind}.${index}.library_author_id`, { valueAsNumber: true })}
                    />
                    <input
                        type="hidden"
                        {...register(`${kind}.${index}.sort_order`, { valueAsNumber: true })}
                        value={index}
                    />
                    <div className="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                        {kind === 'contributors' && (
                            <label className="text-xs font-bold text-gray-600">
                                {__('Public role', 'iarf-network')}
                                <select
                                    {...register(`${kind}.${index}.role`)}
                                    className="mt-1 w-full rounded border border-gray-300 bg-white p-2 text-sm"
                                >
                                    {PUBLIC_COURSE_CONTRIBUTOR_ROLES.map((role) => (
                                        <option key={role} value={role}>
                                            {publicRoleLabel(role)}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        )}
                        <label className="text-xs font-bold text-gray-600">
                            {__('Course display name', 'iarf-network')}
                            <input
                                {...register(`${kind}.${index}.display_name`)}
                                className="mt-1 w-full rounded border border-gray-300 p-2 text-sm"
                                placeholder={__(
                                    'Optional; does not edit the Library profile',
                                    'iarf-network',
                                )}
                            />
                        </label>
                    </div>
                    {registeredPerson && (
                        <div className="mt-3 flex flex-wrap gap-5 text-sm">
                            <label
                                className={`flex items-center gap-2 ${registeredPerson ? '' : 'text-gray-500'}`}
                            >
                                <input
                                    type="checkbox"
                                    disabled={!registeredPerson}
                                    {...register(`${kind}.${index}.grant_access`)}
                                />{' '}
                                {__('Course access', 'iarf-network')}
                            </label>
                            <label
                                className={`flex items-center gap-2 ${registeredPerson ? '' : 'text-gray-500'}`}
                            >
                                <input
                                    type="checkbox"
                                    disabled={!registeredPerson}
                                    {...register(`${kind}.${index}.receive_notifications`)}
                                />{' '}
                                {__('Operational notifications', 'iarf-network')}
                            </label>
                        </div>
                    )}
                </div>
            );
        });
    };

    return (
        <div className="space-y-6 border-t border-gray-100 pt-6">
            <section className="rounded-xl border border-slate-200 bg-slate-50 p-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h4 className="font-bold text-slate-900">
                            {__('Private course manager', 'iarf-network')}
                        </h4>
                        <p className="mt-1 text-xs text-slate-600">
                            {__(
                                'Can manage this course and receives operational notices, but is never public or automatically enrolled.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    {isAdmin && (
                        <button
                            type="button"
                            onClick={onManagerSearch}
                            className="inline-flex items-center gap-1.5 rounded border border-slate-300 bg-white px-3 py-2 text-sm font-bold text-primary"
                        >
                            <Icon name="search" /> {__('Reassign', 'iarf-network')}
                        </button>
                    )}
                </div>
                <div className="mt-3 flex items-center gap-3">
                    {manager?.avatar ? (
                        <img
                            src={manager.avatar}
                            alt=""
                            className="h-10 w-10 rounded-full object-cover"
                        />
                    ) : (
                        <div className="flex h-10 w-10 items-center justify-center rounded-full bg-white text-gray-500">
                            <Icon name="shield" />
                        </div>
                    )}
                    <div>
                        <div className="font-bold text-slate-900">
                            {manager?.id === managerId
                                ? manager.name
                                : managerId
                                  ? sprintf(__('User #%s', 'iarf-network'), managerId)
                                  : __('Assigned on save', 'iarf-network')}
                        </div>
                        <div className="text-xs text-slate-500">
                            {__('Private — omitted from public APIs and pages', 'iarf-network')}
                        </div>
                    </div>
                </div>
                <input type="hidden" {...register('manager_user_id', { valueAsNumber: true })} />
            </section>

            {libraryConnected && (
                <>
                    <section>
                        <h4 className="text-lg font-bold text-gray-800">
                            {__('Public contributors', 'iarf-network')}
                        </h4>
                        <p className="mb-3 text-xs text-gray-500">
                            {__(
                                'People credited on this course, in display order. Reuse their Library profiles to keep names and biographies consistent.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="space-y-3">{renderRows('contributors')}</div>
                    </section>

                    <section>
                        <h4 className="text-lg font-bold text-gray-800">
                            {__('Public organisers', 'iarf-network')}
                        </h4>
                        <p className="mb-3 text-xs text-gray-500">
                            {__(
                                'People and organisations credited with arranging or supporting this course.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="space-y-3">{renderRows('organisers')}</div>
                    </section>
                </>
            )}

            <section className="rounded-xl border border-blue-100 bg-blue-50 p-4">
                <div className="flex gap-2">
                    <button
                        type="button"
                        disabled={networkAuthorMutation.isPending}
                        onClick={() => setTarget('contributors')}
                        className={`rounded px-3 py-2 text-sm font-bold ${target === 'contributors' ? 'bg-primary text-white' : 'bg-white text-primary'}`}
                    >
                        {__('Add contributor', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        disabled={networkAuthorMutation.isPending}
                        onClick={() => setTarget('organisers')}
                        className={`rounded px-3 py-2 text-sm font-bold ${target === 'organisers' ? 'bg-primary text-white' : 'bg-white text-primary'}`}
                    >
                        {__('Add organiser', 'iarf-network')}
                    </button>
                </div>
                <input
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    className="mt-3 w-full rounded-lg border border-blue-200 bg-white p-3"
                    aria-label={__('Search Library authors and Network users', 'iarf-network')}
                    placeholder={__('Search Library authors and Network users…', 'iarf-network')}
                />
                {authorsQuery.isFetching && (
                    <div className="mt-2 text-xs text-blue-700">
                        <Icon name="spinner" className="animate-spin" />{' '}
                        {__('Searching…', 'iarf-network')}
                    </div>
                )}
                {!!authorsQuery.data?.authors.length && (
                    <div className="mt-2 max-h-56 overflow-y-auto rounded-lg border border-blue-100 bg-white">
                        {authorsQuery.data.authors.map((author) => (
                            <button
                                key={author.library_author_id}
                                type="button"
                                disabled={networkAuthorMutation.isPending}
                                onClick={() => addAuthor(author)}
                                className="flex w-full items-center gap-3 border-b border-gray-100 p-3 text-left last:border-0 hover:bg-blue-50"
                            >
                                {author.photo_url ? (
                                    <img
                                        src={author.photo_url}
                                        className="h-9 w-9 rounded-full object-cover"
                                        alt=""
                                    />
                                ) : (
                                    <div className="h-9 w-9 rounded-full bg-gray-100" />
                                )}
                                <div>
                                    <div className="font-bold text-gray-900">{author.name}</div>
                                    <div className="text-xs text-gray-500">
                                        #{author.library_author_id} · {author.author_type}
                                    </div>
                                </div>
                            </button>
                        ))}
                    </div>
                )}
                {authorsQuery.isError && (
                    <p role="alert" className="mt-2 text-sm text-red-700">
                        {__('Author search failed.', 'iarf-network')}{' '}
                        <button
                            type="button"
                            onClick={() => void authorsQuery.refetch()}
                            className="underline"
                        >
                            {__('Try again', 'iarf-network')}
                        </button>
                    </p>
                )}
                {!!networkCandidates.length && (
                    <div className="mt-3 rounded-lg border border-blue-100 bg-white">
                        <h5 className="px-3 pt-3 text-xs font-bold text-gray-600">
                            {__('Network users', 'iarf-network')}
                        </h5>
                        {networkCandidates.map((candidate) => (
                            <button
                                key={candidate.network_user_id}
                                type="button"
                                disabled={
                                    networkAuthorMutation.isPending ||
                                    candidate.mapping_status === 'conflict'
                                }
                                onClick={() =>
                                    networkAuthorMutation.mutate(candidate.network_user_id)
                                }
                                className="block w-full border-b border-gray-100 p-3 text-left last:border-0 hover:bg-blue-50 disabled:opacity-50"
                            >
                                <span className="block font-bold text-gray-900">
                                    {candidate.display_name}
                                </span>
                                <span className="block text-xs text-gray-500">
                                    {candidate.mapping_status === 'conflict'
                                        ? __(
                                              'Conflicting Library profiles — an editor must review this identity.',
                                              'iarf-network',
                                          )
                                        : candidate.library_author_id
                                          ? __('Select linked Library profile', 'iarf-network')
                                          : __(
                                                'Select and create a Library profile for attribution',
                                                'iarf-network',
                                            )}
                                </span>
                            </button>
                        ))}
                    </div>
                )}
                {networkAuthorMutation.isPending && (
                    <p role="status" className="mt-2 text-xs text-blue-700">
                        {__('Resolving Library author…', 'iarf-network')}
                    </p>
                )}
                <button
                    type="button"
                    onClick={() => setShowCreate((value) => !value)}
                    className="inline-flex items-center gap-1.5 mt-3 text-sm font-bold text-primary"
                >
                    <Icon name="plus" /> {__('Create a missing author', 'iarf-network')}
                </button>
                {showCreate && (
                    <div className="mt-3 space-y-3 rounded-lg border border-blue-100 bg-white p-4">
                        <input
                            value={draft.name}
                            onChange={(event) =>
                                updateDraft((current) => ({ ...current, name: event.target.value }))
                            }
                            className="w-full rounded border border-gray-300 p-2"
                            placeholder={__('Public name', 'iarf-network')}
                        />
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <select
                                value={draft.entity_type}
                                onChange={(event) =>
                                    updateDraft((current) => ({
                                        ...current,
                                        entity_type: event.target
                                            .value as AuthorDraft['entity_type'],
                                    }))
                                }
                                className="rounded border border-gray-300 bg-white p-2"
                            >
                                <option value="person">{__('Person', 'iarf-network')}</option>
                                <option value="corporate">
                                    {__('Organisation', 'iarf-network')}
                                </option>
                            </select>
                            <input
                                value={draft.network_user_id}
                                onChange={(event) =>
                                    updateDraft((current) => ({
                                        ...current,
                                        network_user_id: event.target.value,
                                    }))
                                }
                                type="number"
                                min="1"
                                className="rounded border border-gray-300 p-2"
                                placeholder={__('Network user ID (optional)', 'iarf-network')}
                            />
                        </div>
                        <textarea
                            value={draft.bio}
                            onChange={(event) =>
                                updateDraft((current) => ({ ...current, bio: event.target.value }))
                            }
                            className="w-full rounded border border-gray-300 p-2"
                            rows={3}
                            placeholder={__('Biography', 'iarf-network')}
                        />
                        <button
                            type="button"
                            disabled={!draft.name || authorMutation.isPending}
                            onClick={() => authorMutation.mutate(false)}
                            className="rounded border border-primary px-3 py-2 text-sm font-bold text-primary"
                        >
                            {__('Preview duplicates', 'iarf-network')}
                        </button>
                        {duplicatePreview && (
                            <div className="rounded border border-amber-200 bg-amber-50 p-3 text-sm">
                                <div className="font-bold text-amber-900">
                                    {__('Duplicate preview', 'iarf-network')}
                                </div>
                                {duplicatePreview.network_mapping_conflict && (
                                    <p className="mt-1 text-red-700">
                                        {sprintf(
                                            /* translators: %s: the number of the author record that already uses this network account. */
                                            __(
                                                'This network account is already author #%s. Select that profile instead.',
                                                'iarf-network',
                                            ),
                                            duplicatePreview.network_mapping_conflict.id,
                                        )}
                                    </p>
                                )}
                                <ul className="mt-1 text-amber-900">
                                    {duplicatePreview.likely_duplicates.map((item) => (
                                        <li key={item.id}>
                                            #{item.id} {item.name}
                                        </li>
                                    ))}
                                </ul>
                                {!duplicatePreview.network_mapping_conflict && (
                                    <button
                                        type="button"
                                        disabled={authorMutation.isPending}
                                        onClick={() => authorMutation.mutate(true)}
                                        className="mt-2 rounded bg-primary px-3 py-2 font-bold text-white"
                                    >
                                        {__('Create canonical author', 'iarf-network')}
                                    </button>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </section>
        </div>
    );
}
