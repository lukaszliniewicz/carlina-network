import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    deactivateCourseStaff,
    getCourseStaff,
    saveCourseStaff,
    searchCourseStaffCandidates,
    type CourseStaffMember,
} from '@/api';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import Heading from '@/shared/components/ui/Heading';
import TextField from '@/shared/components/ui/TextField';
import { promptDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { EmptyState, Notice, SectionHeading } from '../components/WorkspacePrimitives';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { __, sprintf } from '@/shared/i18n/wordpress';

/** The permissions a team member can hold, in the order the editor lists them. */
const capabilityLabels = (): Record<string, string> => ({
    can_edit_course_content: __('Edit course content', 'iarf-network'),
    can_manage_course_staff: __('Manage course team', 'iarf-network'),
    can_manage_assessments: __('Build assessments', 'iarf-network'),
    can_view_learning_analytics: __('View analytics', 'iarf-network'),
    can_view_participant_identity: __('View participant identity', 'iarf-network'),
    can_grade_assessments: __('Grade work and record attendance', 'iarf-network'),
    can_manage_completion_rules: __('Manage completion rules', 'iarf-network'),
    can_manage_certificates: __('Manage certificates', 'iarf-network'),
    can_export_learning_data: __('Export learning data', 'iarf-network'),
});

/** The same permissions, shortened for the chips on a team card. */
const capabilityChipLabels = (): Record<string, string> => ({
    can_edit_course_content: __('Edit course content', 'iarf-network'),
    can_manage_course_staff:
        /* translators: a chip on a team card: the course team permission, in lower case. */ __(
            'course team',
            'iarf-network',
        ),
    can_manage_assessments: __('Build assessments', 'iarf-network'),
    can_view_learning_analytics:
        /* translators: a chip on a team card: the analytics permission, in lower case. */ __(
            'analytics',
            'iarf-network',
        ),
    can_view_participant_identity:
        /* translators: a chip on a team card: the participant identity permission, in lower case. */ __(
            'participant identity',
            'iarf-network',
        ),
    can_grade_assessments: __('Grade work and record attendance', 'iarf-network'),
    can_manage_completion_rules:
        /* translators: a chip on a team card: the completion rules permission, in lower case. */ __(
            'completion rules',
            'iarf-network',
        ),
    can_manage_certificates:
        /* translators: a chip on a team card: the certificates permission, in lower case. */ __(
            'certificates',
            'iarf-network',
        ),
    can_export_learning_data: __('Export learning data', 'iarf-network'),
});

const roleLabels = (): Record<string, string> => ({
    course_manager: __('Course manager', 'iarf-network'),
    instructor: __('Instructor', 'iarf-network'),
    teaching_assistant: __('Teaching assistant', 'iarf-network'),
    grader: __('Grader', 'iarf-network'),
    analyst: __('Analyst', 'iarf-network'),
});

function StaffEditor({
    member,
    roles,
    presets,
    onClose,
    onSaved,
}: {
    member: CourseStaffMember;
    roles: string[];
    presets: Record<string, Record<string, boolean>>;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [role, setRole] = useState(member.role);
    const [notifications, setNotifications] = useState(member.receive_notifications);
    const [capabilities, setCapabilities] = useState<Record<string, boolean>>(member.capabilities);
    const [reason, setReason] = useState('');
    const mutation = useMutation({
        mutationFn: () =>
            saveCourseStaff(member.course_id, {
                user_id: member.user_id,
                role,
                receive_notifications: notifications,
                ...capabilities,
                reason: reason || 'Updated in course management workspace',
            }),
        onSuccess: () => {
            toast.success(__('Course team permissions updated.', 'iarf-network'));
            onSaved();
            onClose();
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Team permissions could not be updated.', 'iarf-network'),
                ),
            ),
    });
    const requestClose = useGuardedClose(
        role !== member.role ||
            notifications !== member.receive_notifications ||
            JSON.stringify(capabilities) !== JSON.stringify(member.capabilities) ||
            Boolean(reason),
        onClose,
    );
    const resetRole = (nextRole: string) => {
        setRole(nextRole);
        setCapabilities({ ...(presets[nextRole] || {}) });
    };
    const dialog = useModalDialog(() => void requestClose(), { closeOnBackdrop: false });

    return (
        <div
            {...dialog.backdrop}
            className="fixed inset-0 z-[10060] flex items-center justify-center bg-black/40 p-4"
        >
            <form
                {...dialog.frame}
                aria-label={sprintf(__('Edit %s', 'iarf-network'), member.display_name)}
                onSubmit={(event) => {
                    event.preventDefault();
                    mutation.mutate();
                }}
                className="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl"
            >
                <div className="flex items-start justify-between gap-3">
                    <div>
                        <p className="text-xs font-bold uppercase tracking-wide text-primary">
                            {__('Course team', 'iarf-network')}
                        </p>
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            className="mt-1 text-xl font-bold text-gray-950"
                        >
                            {member.display_name}
                        </Heading>
                        <p className="text-sm text-gray-500">{member.email}</p>
                    </div>
                    <button
                        type="button"
                        onClick={() => void requestClose()}
                        aria-label={__('Close', 'iarf-network')}
                        className="inline-flex items-center gap-1.5 rounded-lg p-2 text-gray-500 hover:bg-gray-100"
                    >
                        <Icon name="times" />
                    </button>
                </div>
                <label className="mt-5 block text-xs font-bold text-gray-600">
                    {__('Role preset', 'iarf-network')}
                    <select
                        value={role}
                        onChange={(event) => resetRole(event.target.value)}
                        className="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2"
                    >
                        {roles.map((value) => (
                            <option key={value} value={value}>
                                {roleLabels()[value] || value}
                            </option>
                        ))}
                    </select>
                    <span className="mt-1 block font-normal leading-5 text-gray-500">
                        {__(
                            'Changing the role resets permissions to its secure preset unless you make explicit adjustments below.',
                            'iarf-network',
                        )}
                    </span>
                </label>
                <div className="mt-5 space-y-2">
                    <Heading
                        as="h3"
                        size="caption"
                        weight="bold"
                        className="text-xs font-bold uppercase tracking-wider text-gray-500"
                    >
                        {__('Permissions', 'iarf-network')}
                    </Heading>
                    {Object.entries(capabilityLabels()).map(([capability, label]) => (
                        <label
                            key={capability}
                            className="flex items-center justify-between gap-3 rounded-xl bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-700"
                        >
                            <span>{label}</span>
                            <input
                                type="checkbox"
                                checked={capabilities[capability] ?? false}
                                onChange={(event) =>
                                    setCapabilities((current) => ({
                                        ...current,
                                        [capability]: event.target.checked,
                                    }))
                                }
                            />
                        </label>
                    ))}
                </div>
                <label className="mt-4 flex items-center gap-2 text-sm font-bold text-gray-700">
                    <input
                        type="checkbox"
                        checked={notifications}
                        onChange={(event) => setNotifications(event.target.checked)}
                    />{' '}
                    {__('Receive course operational notifications', 'iarf-network')}
                </label>
                <label className="mt-4 block text-xs font-bold text-gray-600">
                    {__('Audit reason', 'iarf-network')}
                    <input
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                        placeholder={__('Optional context for this change', 'iarf-network')}
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                    />
                </label>
                <div className="mt-6 flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={() => void requestClose()}
                        className="rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700"
                    >
                        {__('Cancel', 'iarf-network')}
                    </button>
                    <button
                        type="submit"
                        disabled={mutation.isPending}
                        className="rounded-xl bg-primary px-5 py-2 text-sm font-bold text-white disabled:opacity-50"
                    >
                        {mutation.isPending
                            ? __('Saving…', 'iarf-network')
                            : __('Save permissions', 'iarf-network')}
                    </button>
                </div>
            </form>
        </div>
    );
}

export default function TeamModule({ course }: { course: Course }) {
    const queryClient = useQueryClient();
    const [search, setSearch] = useState('');
    const [newRole, setNewRole] = useState('instructor');
    const [editing, setEditing] = useState<CourseStaffMember | null>(null);
    const staffQuery = useQuery({
        queryKey: ['lms-course-staff', course.id],
        queryFn: () => getCourseStaff(course.id),
        staleTime: 30_000,
    });
    const candidatesQuery = useQuery({
        queryKey: ['lms-course-staff-candidates', course.id, search],
        queryFn: () => searchCourseStaffCandidates(course.id, search),
        enabled: search.trim().length >= 3,
        staleTime: 60_000,
    });
    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: ['lms-course-staff', course.id] });
    const addMutation = useMutation({
        mutationFn: (userId: number) =>
            saveCourseStaff(course.id, {
                user_id: userId,
                role: newRole,
                status: 'active',
                reset_to_preset: true,
                receive_notifications: true,
                reason: 'Added in course management workspace',
            }),
        onSuccess: () => {
            refresh();
            setSearch('');
            toast.success(
                __('Course team member added with the selected role preset.', 'iarf-network'),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The team member could not be added.', 'iarf-network'),
                ),
            ),
    });
    const removeMutation = useMutation({
        mutationFn: ({ userId, reason }: { userId: number; reason: string }) =>
            deactivateCourseStaff(course.id, userId, reason),
        onSuccess: () => {
            refresh();
            toast.success(
                __(
                    'Course team access deactivated. Historical audit records were retained.',
                    'iarf-network',
                ),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The team member could not be deactivated.', 'iarf-network'),
                ),
            ),
    });
    const staff = staffQuery.data?.staff || [];
    const roles = staffQuery.data?.roles || Object.keys(roleLabels());
    const presets = staffQuery.data?.presets || {};
    const currentIds = new Set(staff.map((member) => member.user_id));
    const candidates = (candidatesQuery.data?.users || []).filter(
        (candidate) => !currentIds.has(candidate.id),
    );

    return (
        <div>
            <SectionHeading
                title={__('Course team', 'iarf-network')}
                description={__(
                    'The people who run this course with you. Give each person only what they need; a role here applies to this course alone.',
                    'iarf-network',
                )}
            />
            <Notice title={__('The last course manager cannot give up that role.', 'iarf-network')}>
                {__(
                    'Make somebody else a course manager first. Anyone you remove can be added again later.',
                    'iarf-network',
                )}
            </Notice>

            <section className="mt-5 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <Heading as="h3" size="card" weight="bold" className="font-bold text-gray-900">
                    {__('Add a team member', 'iarf-network')}
                </Heading>
                <div className="mt-3 flex flex-wrap gap-2">
                    <TextField
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={__(
                            'Search Network users by name, or type a full email address',
                            'iarf-network',
                        )}
                        icon="search"
                        shellClassName="min-w-64 flex-1"
                    />
                    <select
                        value={newRole}
                        onChange={(event) => setNewRole(event.target.value)}
                        className="rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm"
                    >
                        {roles.map((role) => (
                            <option key={role} value={role}>
                                {roleLabels()[role] || role}
                            </option>
                        ))}
                    </select>
                </div>
                {search.trim().length >= 3 && (
                    <div className="mt-3 grid grid-cols-1 gap-2 md:grid-cols-2 xl:grid-cols-3">
                        {candidates.map((candidate) => (
                            <button
                                key={candidate.id}
                                type="button"
                                onClick={() => addMutation.mutate(candidate.id)}
                                className="flex items-center gap-3 rounded-xl border border-gray-200 p-3 text-left hover:border-blue-300 hover:bg-blue-50"
                            >
                                {candidate.avatar_url ? (
                                    <img
                                        src={candidate.avatar_url}
                                        alt=""
                                        className="h-9 w-9 rounded-full object-cover"
                                    />
                                ) : (
                                    <span className="flex h-9 w-9 items-center justify-center rounded-full bg-gray-100 text-gray-600">
                                        <Icon name="user" />
                                    </span>
                                )}
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-bold text-gray-800">
                                        {candidate.display_name}
                                    </span>
                                    <span className="block truncate text-xs text-gray-500">
                                        {candidate.slug}
                                    </span>
                                </span>
                                <Icon name="plus" className="text-primary" />
                            </button>
                        ))}
                        {candidatesQuery.isError && (
                            <LoadFailed
                                query={candidatesQuery}
                                message={__('The people could not be searched.', 'iarf-network')}
                            />
                        )}
                        {candidatesQuery.isSuccess && !candidates.length && (
                            <p className="p-3 text-sm text-gray-500">
                                {__('No new users match.', 'iarf-network')}
                            </p>
                        )}
                    </div>
                )}
            </section>

            <div className="mt-5 grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
                {staff.map((member) => (
                    <article
                        key={member.id}
                        className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                    >
                        <div className="flex items-start gap-3">
                            {member.avatar_url ? (
                                <img
                                    src={member.avatar_url}
                                    alt=""
                                    className="h-12 w-12 rounded-full object-cover"
                                />
                            ) : (
                                <span className="flex h-12 w-12 items-center justify-center rounded-full bg-blue-50 text-primary">
                                    <Icon name="user" />
                                </span>
                            )}
                            <div className="min-w-0 flex-1">
                                <Heading
                                    as="h3"
                                    size="card"
                                    weight="bold"
                                    className="truncate font-bold text-gray-900"
                                >
                                    {member.display_name}
                                </Heading>
                                <p className="truncate text-xs text-gray-500">{member.email}</p>
                                <span className="mt-2 inline-flex rounded-full bg-blue-50 px-2 py-1 text-[11px] font-bold uppercase text-primary">
                                    {roleLabels()[member.role] || member.role}
                                </span>
                            </div>
                        </div>
                        <div className="mt-4 flex flex-wrap gap-1">
                            {Object.entries(member.capabilities)
                                .filter(([, enabled]) => enabled)
                                .map(([capability]) => (
                                    <span
                                        key={capability}
                                        title={capabilityLabels()[capability] || capability}
                                        className="rounded-full bg-gray-100 px-2 py-1 text-xs font-semibold text-gray-500"
                                    >
                                        {capabilityChipLabels()[capability] || capability}
                                    </span>
                                ))}
                        </div>
                        <div className="mt-5 flex items-center justify-between border-t border-gray-100 pt-3">
                            <span
                                className={`text-xs font-bold ${member.receive_notifications ? 'text-emerald-600' : 'text-gray-500'}`}
                            >
                                <Icon name={member.receive_notifications ? 'bell' : 'bell-slash'} />{' '}
                                {member.receive_notifications
                                    ? __('Notifications on', 'iarf-network')
                                    : __('Notifications off', 'iarf-network')}
                            </span>
                            <div>
                                <button
                                    type="button"
                                    onClick={() => setEditing(member)}
                                    className="rounded-lg p-2 text-primary hover:bg-blue-50"
                                    aria-label={sprintf(
                                        __('Edit %s', 'iarf-network'),
                                        member.display_name,
                                    )}
                                >
                                    <Icon name="sliders" />
                                </button>
                                <button
                                    type="button"
                                    onClick={async () => {
                                        const reason = await promptDialog({
                                            title: sprintf(
                                                __('Deactivate %s?', 'iarf-network'),
                                                member.display_name,
                                            ),
                                            message: __(
                                                'They will immediately lose their course-team permissions. Enter an audit reason of at least three characters.',
                                                'iarf-network',
                                            ),
                                            inputLabel: __('Audit reason', 'iarf-network'),
                                            placeholder: __(
                                                'Why is this team assignment ending?',
                                                'iarf-network',
                                            ),
                                            confirmLabel: __(
                                                'Deactivate team member',
                                                'iarf-network',
                                            ),
                                            required: true,
                                            multiline: true,
                                            tone: 'danger',
                                        });
                                        if (reason === null) return;
                                        if (reason.trim().length < 3) {
                                            toast.warning(
                                                __(
                                                    'Please provide an audit reason of at least three characters.',
                                                    'iarf-network',
                                                ),
                                            );
                                            return;
                                        }
                                        removeMutation.mutate({
                                            userId: member.user_id,
                                            reason: reason.trim(),
                                        });
                                    }}
                                    className="rounded-lg p-2 text-red-500 hover:bg-red-50"
                                    aria-label={sprintf(
                                        __('Deactivate %s', 'iarf-network'),
                                        member.display_name,
                                    )}
                                >
                                    <Icon name="user-minus" />
                                </button>
                            </div>
                        </div>
                    </article>
                ))}
            </div>
            {staffQuery.isSuccess && !staff.length && (
                <EmptyState
                    icon="users-cog"
                    title={__('Nobody is in the course team yet', 'iarf-network')}
                    description={__(
                        'Search for a member above to add the first person.',
                        'iarf-network',
                    )}
                />
            )}
            {staffQuery.isError && (
                <div className="mt-4">
                    <LoadFailed
                        query={staffQuery}
                        message={__('The course team could not be loaded.', 'iarf-network')}
                        refused={__(
                            'This surface is restricted to staff managers.',
                            'iarf-network',
                        )}
                    />
                </div>
            )}
            {editing && (
                <StaffEditor
                    member={editing}
                    roles={roles}
                    presets={presets}
                    onClose={() => setEditing(null)}
                    onSaved={refresh}
                />
            )}
        </div>
    );
}
