import { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    createCertificateTemplate,
    getCertificateAwards,
    getCertificateTemplates,
    getLearningProfile,
    issueCertificate,
    publishCertificateTemplate,
    renderCertificate,
    reviseCertificateTemplate,
    revokeCertificate,
    updateLearningProfile,
    uploadMedia,
    type CertificateAward,
    type CertificateArtwork,
    type CertificateTemplate,
} from '@/api';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import CertificateViewer from '@/features/lms/learning/CertificateViewer';
import { EmptyState, Notice, SectionHeading } from '../components/WorkspacePrimitives';
import ParticipantPicker, { type ChosenParticipant } from './ParticipantPicker';
import { displayLocale } from '@/shared/i18n';
import { formatDateTime } from '../components/workspaceFormatters';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';

type TemplateDraft = Pick<
    CertificateTemplate,
    'title' | 'template_html' | 'template_styles' | 'locale' | 'issuer_snapshot'
>;

const draftOf = (template: CertificateTemplate): TemplateDraft => ({
    title: template.title,
    template_html: template.template_html,
    template_styles: template.template_styles,
    locale: template.locale,
    issuer_snapshot: template.issuer_snapshot,
});

const draftSnapshot = (draft: TemplateDraft) =>
    JSON.stringify([
        draft.title,
        draft.template_html,
        draft.template_styles,
        draft.locale,
        draft.issuer_snapshot,
    ]);

const confirmDiscardTemplate = () =>
    confirmDialog({
        title: __('Discard unsaved template changes?', 'iarf-network'),
        message: __('Save this template first to keep your edits.', 'iarf-network'),
        confirmLabel: __('Discard unsaved changes', 'iarf-network'),
        cancelLabel: __('Keep editing', 'iarf-network'),
        tone: 'danger',
    });

// Sample values for what the course and the issuer do not supply to the preview.
const demoValues: Record<string, string> = {
    recipient_name: 'Alex Morgan',
    issued_date: new Intl.DateTimeFormat(displayLocale(), {
        dateStyle: 'long',
    }).format(new Date()),
    verification_code: 'DEMO-VERIFY-2026',
    public_code: 'DEMO-VERIFY-2026',
    verification_url: '#',
};

// The credential a course awards, named as the learning design names it.
/** The credential a course awards, named as the learning design names it. */
const credentialLabels = (): Record<string, string> => ({
    attendance: __('Attendance', 'iarf-network'),
    completion: __('Completion', 'iarf-network'),
    achievement: __('Achievement', 'iarf-network'),
});

const emptyArtwork: CertificateArtwork = { attachment_id: 0, url: '', alt: '' };
const escapeMarkup = (value: string) =>
    value.replace(
        /[&<>"']/g,
        (character) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;',
            })[character] || character,
    );

/** The label of an artwork button. The words change with the kind, so each label is a whole string. */
const artworkActionLabel = (kind: 'logo' | 'signature', replacing: boolean) => {
    if (kind === 'logo')
        return replacing ? __('Replace logo', 'iarf-network') : __('Upload logo', 'iarf-network');
    return replacing
        ? __('Replace signature', 'iarf-network')
        : __('Upload signature', 'iarf-network');
};

const previewDocument = (
    draft: TemplateDraft,
    course: { title: string; credentialMode: string },
) => {
    const logo = draft.issuer_snapshot.logo || emptyArtwork;
    const signature = draft.issuer_snapshot.signature || emptyArtwork;
    const signatoryName = draft.issuer_snapshot.signatory_name || '';
    const credentialLabel = credentialLabels()[course.credentialMode] ?? '';
    const values = {
        ...demoValues,
        course_title: course.title,
        credential_mode: credentialLabel,
        credential_label: credentialLabel,
        issuer_name: draft.issuer_snapshot.name,
        issuer_website: draft.issuer_snapshot.website,
        issuer_logo_url: logo.url,
        issuer_signature_url: signature.url,
        signatory_name: signatoryName,
    };
    const replace = (input: string) =>
        Object.entries(values).reduce(
            (value, [key, replacement]) =>
                value.replaceAll(`{{${key}}}`, escapeMarkup(replacement)),
            input,
        );
    const logoMarkup = logo.url
        ? `<img class="certificate-logo" src="${escapeMarkup(logo.url)}" alt="${escapeMarkup(logo.alt || draft.issuer_snapshot.name)}">`
        : '';
    const signatureMarkup = signature.url
        ? `<img class="certificate-signature-image" src="${escapeMarkup(signature.url)}" alt="${escapeMarkup(signature.alt)}">`
        : '';
    const signatureBlock =
        signatureMarkup || signatoryName
            ? `<div class="certificate-signature">${signatureMarkup}${signatoryName ? `<p class="certificate-signatory">${escapeMarkup(signatoryName)}</p>` : ''}</div>`
            : '';
    const html = replace(draft.template_html)
        .replaceAll('{{issuer_logo}}', logoMarkup)
        .replaceAll('{{issuer_signature}}', signatureMarkup)
        .replaceAll('{{signature_block}}', signatureBlock);
    return `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>html,body{margin:0;background:#f8fafc;font-family:system-ui,sans-serif}.certificate-preview{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box}${draft.template_styles}</style></head><body><div class="certificate-preview">${html}</div></body></html>`;
};

export default function CertificatesModule({
    course,
    courseRevision,
    onRevision,
    canSelectForCourse = false,
    onDirtyChange,
}: {
    course: Course;
    courseRevision: number;
    onRevision: (revision: number) => void;
    canSelectForCourse?: boolean;
    onDirtyChange?: (dirty: boolean) => void;
}) {
    const queryClient = useQueryClient();
    const templatesQuery = useQuery({
        queryKey: ['lms-certificate-templates', course.id],
        queryFn: () => getCertificateTemplates(course.id),
        staleTime: 60_000,
    });
    const awardsQuery = useQuery({
        queryKey: ['lms-certificate-awards', course.id],
        queryFn: () => getCertificateAwards(course.id, { per_page: 100 }),
        staleTime: 15_000,
    });
    const profileQuery = useQuery({
        queryKey: ['lms-learning-profile', course.id],
        queryFn: () => getLearningProfile(course.id),
        staleTime: 60_000,
    });
    const [selectedId, setSelectedId] = useState(0);
    const [draft, setDraft] = useState<TemplateDraft | null>(null);
    // The template the server last gave or took: the draft is unsaved while it differs.
    const [savedSnapshot, setSavedSnapshot] = useState('');
    // The draft the last save sent, so a save answered after more typing keeps that typing.
    const sentDraftRef = useRef<TemplateDraft | null>(null);
    const [recipient, setRecipient] = useState<ChosenParticipant | null>(null);
    const [override, setOverride] = useState(false);
    const [reason, setReason] = useState('');
    const [uploadingArtwork, setUploadingArtwork] = useState<'logo' | 'signature' | null>(null);
    const [viewing, setViewing] = useState<{
        title: string;
        html: string;
        filename: string;
    } | null>(null);

    const templates = useMemo(
        () => templatesQuery.data?.templates || [],
        [templatesQuery.data?.templates],
    );
    const selected = templates.find((template) => template.id === selectedId);
    useEffect(() => {
        if (!templatesQuery.data || draft) return;
        const initial =
            templates.find(
                (template) => template.id === profileQuery.data?.certificate_template_id,
            ) || templates[0];
        const next = initial ? draftOf(initial) : templatesQuery.data.starter;
        // eslint-disable-next-line react-hooks/set-state-in-effect -- initialize the editor from the selected immutable template revision.
        setSelectedId(initial?.id || 0);
        setDraft(next);
        setSavedSnapshot(draftSnapshot(next));
    }, [draft, profileQuery.data?.certificate_template_id, templates, templatesQuery.data]);

    const dirty = draft !== null && draftSnapshot(draft) !== savedSnapshot;
    useEffect(() => {
        onDirtyChange?.(dirty);
    }, [dirty, onDirtyChange]);
    useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);

    const chooseTemplate = async (template: CertificateTemplate) => {
        if (dirty && !(await confirmDiscardTemplate())) return;
        const next = draftOf(template);
        setSelectedId(template.id);
        setDraft(next);
        setSavedSnapshot(draftSnapshot(next));
    };

    const startNewTemplate = async () => {
        if (!templatesQuery.data) return;
        if (dirty && !(await confirmDiscardTemplate())) return;
        setSelectedId(0);
        setDraft(templatesQuery.data.starter);
        setSavedSnapshot(draftSnapshot(templatesQuery.data.starter));
    };

    const saveTemplateMutation = useMutation({
        mutationFn: () => {
            if (!draft) throw new Error(__('The template is not loaded.', 'iarf-network'));
            sentDraftRef.current = draft;
            return selectedId
                ? reviseCertificateTemplate(course.id, selectedId, {
                      ...draft,
                      reason: 'Revised in course management workspace',
                  })
                : createCertificateTemplate(course.id, draft);
        },
        onSuccess: (saved) => {
            queryClient.invalidateQueries({ queryKey: ['lms-certificate-templates', course.id] });
            const sent = sentDraftRef.current;
            sentDraftRef.current = null;
            const next = draftOf(saved);
            setSelectedId(saved.id);
            // Text typed while the save was being answered stays; the saved revision is the baseline.
            setDraft((current) =>
                current && sent && draftSnapshot(current) !== draftSnapshot(sent) ? current : next,
            );
            setSavedSnapshot(draftSnapshot(next));
            toast.success(__('The design is saved as a new draft.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('The template could not be saved.', 'iarf-network')),
            ),
    });

    const publishMutation = useMutation({
        mutationFn: () => publishCertificateTemplate(course.id, selectedId),
        onSuccess: (published) => {
            queryClient.invalidateQueries({ queryKey: ['lms-certificate-templates', course.id] });
            setSelectedId(published.id);
            toast.success(
                __(
                    'Certificate template revision published. Select it for this course before publishing the course revision.',
                    'iarf-network',
                ),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The template could not be published.', 'iarf-network'),
                ),
            ),
    });

    const selectForCourseMutation = useMutation({
        mutationFn: () => {
            const profile = profileQuery.data;
            if (!profile)
                throw new Error(__('The learning profile is not loaded.', 'iarf-network'));
            return updateLearningProfile(course.id, {
                progress_mode: profile.progress_mode,
                quizzes_enabled: profile.quizzes_enabled,
                assignments_enabled: profile.assignments_enabled,
                credential_mode: profile.credential_mode,
                certificate_template_id: selectedId,
                expected_config_revision: profile.config_revision,
                expected_revision: courseRevision,
                reason: 'Selected certificate template in course management workspace',
            });
        },
        onSuccess: (profile) => {
            queryClient.setQueryData(['lms-learning-profile', course.id], profile);
            if (profile.content_revision) onRevision(profile.content_revision);
            toast.success(
                __('Published template selected for the next course revision.', 'iarf-network'),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The template could not be selected.', 'iarf-network'),
                ),
            ),
    });

    const issueMutation = useMutation({
        mutationFn: () =>
            issueCertificate(course.id, { user_id: recipient?.user_id ?? 0, override, reason }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['lms-certificate-awards', course.id] });
            queryClient.invalidateQueries({ queryKey: ['lms-learning-participants', course.id] });
            setRecipient(null);
            setReason('');
            setOverride(false);
            toast.success(
                __('Certificate issued from the published course snapshot.', 'iarf-network'),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The certificate could not be issued.', 'iarf-network'),
                ),
            ),
    });

    const revokeMutation = useMutation({
        mutationFn: ({
            awardId,
            revocationReason,
        }: {
            awardId: number;
            revocationReason: string;
        }) => revokeCertificate(course.id, awardId, revocationReason),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['lms-certificate-awards', course.id] });
            queryClient.invalidateQueries({ queryKey: ['lms-learning-participants', course.id] });
            toast.success(
                __(
                    'Certificate revoked; the public verifier will show its new status.',
                    'iarf-network',
                ),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The certificate could not be revoked.', 'iarf-network'),
                ),
            ),
    });

    const openAward = async (award: CertificateAward) => {
        try {
            const rendered = await renderCertificate(course.id, award.id);
            setViewing({
                title: sprintf(
                    __('Certificate for %s', 'iarf-network'),
                    award.recipient_name_snapshot || __('Protected participant', 'iarf-network'),
                ),
                html: rendered.html,
                filename: rendered.filename,
            });
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The certificate could not be rendered.', 'iarf-network'),
                ),
            );
        }
    };

    const selectedForCourse = profileQuery.data?.certificate_template_id === selectedId;
    const credentialMode = profileQuery.data?.credential_mode ?? 'none';
    const preview = useMemo(
        () => (draft ? previewDocument(draft, { title: course.title, credentialMode }) : ''),
        [course.title, credentialMode, draft],
    );
    const awards = awardsQuery.data?.awards || [];

    const uploadArtwork = async (kind: 'logo' | 'signature', file?: File) => {
        if (!file || !draft) return;
        if (!file.type.startsWith('image/')) {
            toast.error(__('Certificate artwork must be an image.', 'iarf-network'));
            return;
        }
        if (file.size > 8 * 1024 * 1024) {
            toast.error(__('Certificate artwork must be 8 MB or smaller.', 'iarf-network'));
            return;
        }
        setUploadingArtwork(kind);
        try {
            const media = await uploadMedia(file);
            const artwork: CertificateArtwork = {
                attachment_id: Number(media.id),
                url: media.source_url || media.url || '',
                alt: media.alt_text || (kind === 'logo' ? draft.issuer_snapshot.name : ''),
            };
            setDraft((current) =>
                current
                    ? {
                          ...current,
                          issuer_snapshot: { ...current.issuer_snapshot, [kind]: artwork },
                      }
                    : current,
            );
            toast.success(
                kind === 'logo'
                    ? __(
                          'Logo uploaded. Save the template to include it in the next revision.',
                          'iarf-network',
                      )
                    : __(
                          'Signature uploaded. Save the template to include it in the next revision.',
                          'iarf-network',
                      ),
            );
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The certificate artwork could not be uploaded.', 'iarf-network'),
                ),
            );
        } finally {
            setUploadingArtwork(null);
        }
    };

    const removeArtwork = (kind: 'logo' | 'signature') =>
        setDraft((current) =>
            current
                ? {
                      ...current,
                      issuer_snapshot: { ...current.issuer_snapshot, [kind]: emptyArtwork },
                  }
                : current,
        );

    return (
        <div>
            <SectionHeading
                title={__('Certificates', 'iarf-network')}
                description={__(
                    'Design the certificate people receive when they complete this course, and see who has been given one. A certificate already awarded does not change when you edit the design.',
                    'iarf-network',
                )}
                actions={
                    <button
                        type="button"
                        onClick={() => void startNewTemplate()}
                        className="inline-flex items-center gap-1.5 rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700"
                    >
                        <Icon name="plus" /> {__('New template', 'iarf-network')}
                    </button>
                }
            />

            <div className="grid grid-cols-1 gap-5 xl:grid-cols-[240px_minmax(0,1fr)]">
                <aside className="rounded-2xl border border-gray-200 bg-gray-50 p-3">
                    <Heading
                        as="h3"
                        size="caption"
                        weight="bold"
                        className="px-2 py-2 text-xs font-bold uppercase tracking-wider text-gray-500"
                    >
                        {__('Template revisions', 'iarf-network')}
                    </Heading>
                    <div className="space-y-1">
                        {templates.map((template) => (
                            <button
                                key={template.id}
                                type="button"
                                onClick={() => void chooseTemplate(template)}
                                className={`w-full rounded-xl p-3 text-left ${selectedId === template.id ? 'bg-white shadow-sm ring-1 ring-blue-100' : 'hover:bg-white'}`}
                            >
                                <span className="block truncate text-sm font-bold text-gray-900">
                                    {template.title}
                                </span>
                                <span className="mt-1 flex items-center justify-between text-[11px] font-semibold uppercase text-gray-500">
                                    <span>
                                        {sprintf(
                                            __('Revision %d', 'iarf-network'),
                                            template.revision_number,
                                        )}
                                    </span>
                                    <span
                                        className={
                                            template.status === 'published'
                                                ? 'text-emerald-600'
                                                : ''
                                        }
                                    >
                                        {template.status}
                                    </span>
                                </span>
                            </button>
                        ))}
                    </div>
                    {templatesQuery.isSuccess && !templates.length && (
                        <p className="p-3 text-xs leading-5 text-gray-500">
                            {__(
                                'Create the first template from the secure starter.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </aside>

                <main className="min-w-0">
                    {!draft && templatesQuery.isLoadingError ? (
                        <LoadFailed
                            query={templatesQuery}
                            message={__(
                                'The certificate templates could not be loaded.',
                                'iarf-network',
                            )}
                        />
                    ) : !draft ? (
                        <div className="h-80 animate-pulse rounded-2xl bg-gray-100" />
                    ) : (
                        <div className="grid grid-cols-1 gap-5 2xl:grid-cols-[minmax(420px,0.85fr)_minmax(500px,1.15fr)]">
                            <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <p className="text-xs font-bold uppercase tracking-wide text-primary">
                                            {__('Template editor', 'iarf-network')}
                                        </p>
                                        <Heading
                                            as="h3"
                                            size="card"
                                            weight="bold"
                                            className="mt-1 font-bold text-gray-900"
                                        >
                                            {selected
                                                ? sprintf(
                                                      __('Revision %d', 'iarf-network'),
                                                      selected.revision_number,
                                                  )
                                                : __('New template', 'iarf-network')}
                                        </Heading>
                                    </div>
                                    {selectedForCourse && (
                                        <span className="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">
                                            <Icon name="check-circle" />{' '}
                                            {__('Selected for course', 'iarf-network')}
                                        </span>
                                    )}
                                </div>
                                <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <label className="text-xs font-bold text-gray-600 sm:col-span-2">
                                        {__('Template title', 'iarf-network')}
                                        <input
                                            value={draft.title}
                                            onChange={(event) =>
                                                setDraft({ ...draft, title: event.target.value })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                        />
                                    </label>
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Issuer name', 'iarf-network')}
                                        <input
                                            value={draft.issuer_snapshot.name}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    issuer_snapshot: {
                                                        ...draft.issuer_snapshot,
                                                        name: event.target.value,
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                        />
                                    </label>
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Issuer website', 'iarf-network')}
                                        <input
                                            value={draft.issuer_snapshot.website}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    issuer_snapshot: {
                                                        ...draft.issuer_snapshot,
                                                        website: event.target.value,
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                        />
                                    </label>
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Recipient display', 'iarf-network')}
                                        <select
                                            value={draft.issuer_snapshot.recipient_display}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    issuer_snapshot: {
                                                        ...draft.issuer_snapshot,
                                                        recipient_display: event.target.value as
                                                            'full_name' | 'initials' | 'hidden',
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2"
                                        >
                                            <option value="full_name">
                                                {__('Full name', 'iarf-network')}
                                            </option>
                                            <option value="initials">
                                                {__('Initials', 'iarf-network')}
                                            </option>
                                            <option value="hidden">
                                                {__('Hidden publicly', 'iarf-network')}
                                            </option>
                                        </select>
                                    </label>
                                    <label className="text-xs font-bold text-gray-600">
                                        {__('Validity days (0 = no expiry)', 'iarf-network')}
                                        <input
                                            type="number"
                                            min={0}
                                            max={36500}
                                            value={draft.issuer_snapshot.validity_days}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    issuer_snapshot: {
                                                        ...draft.issuer_snapshot,
                                                        validity_days: Number(event.target.value),
                                                    },
                                                })
                                            }
                                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-xs leading-4"
                                        />
                                    </label>
                                    <label className="text-xs font-bold text-gray-600 sm:col-span-2">
                                        {__('Signatory name', 'iarf-network')}{' '}
                                        <span className="font-normal text-gray-500">
                                            {__('(optional)', 'iarf-network')}
                                        </span>
                                        <input
                                            value={draft.issuer_snapshot.signatory_name || ''}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    issuer_snapshot: {
                                                        ...draft.issuer_snapshot,
                                                        signatory_name: event.target.value,
                                                    },
                                                })
                                            }
                                            maxLength={190}
                                            placeholder={__(
                                                'Name shown below the signature',
                                                'iarf-network',
                                            )}
                                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2"
                                        />
                                    </label>
                                    <div className="grid grid-cols-1 gap-3 sm:col-span-2 sm:grid-cols-2">
                                        {(['logo', 'signature'] as const).map((kind) => {
                                            const artwork =
                                                draft.issuer_snapshot[kind] || emptyArtwork;
                                            const label =
                                                kind === 'logo'
                                                    ? __('Certificate logo', 'iarf-network')
                                                    : __('Signature image', 'iarf-network');
                                            return (
                                                <div
                                                    key={kind}
                                                    className="rounded-xl border border-gray-200 bg-gray-50 p-3"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="text-xs font-bold text-gray-700">
                                                            {label}{' '}
                                                            <span className="font-normal text-gray-500">
                                                                {__('(optional)', 'iarf-network')}
                                                            </span>
                                                        </span>
                                                        {artwork.url && (
                                                            <button
                                                                type="button"
                                                                onClick={() => removeArtwork(kind)}
                                                                className="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs font-bold text-red-600 hover:bg-red-50"
                                                            >
                                                                <Icon name="trash" />{' '}
                                                                {__('Remove', 'iarf-network')}
                                                            </button>
                                                        )}
                                                    </div>
                                                    {artwork.url ? (
                                                        <div className="mt-3 flex h-24 items-center justify-center rounded-lg border border-gray-200 bg-white p-3">
                                                            <img
                                                                src={artwork.url}
                                                                alt={artwork.alt || label}
                                                                className="max-h-full max-w-full object-contain"
                                                            />
                                                        </div>
                                                    ) : (
                                                        <div className="mt-3 flex h-24 items-center justify-center rounded-lg border-2 border-dashed border-gray-200 bg-white text-xs text-gray-500">
                                                            {kind === 'logo'
                                                                ? __(
                                                                      'No logo uploaded',
                                                                      'iarf-network',
                                                                  )
                                                                : __(
                                                                      'No signature uploaded',
                                                                      'iarf-network',
                                                                  )}
                                                        </div>
                                                    )}
                                                    <label
                                                        className={`mt-3 inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-bold text-gray-700 hover:bg-gray-50 ${uploadingArtwork ? 'pointer-events-none opacity-60' : ''}`}
                                                    >
                                                        <Icon
                                                            name={
                                                                uploadingArtwork === kind
                                                                    ? 'spinner'
                                                                    : 'upload'
                                                            }
                                                            className={
                                                                uploadingArtwork === kind
                                                                    ? 'animate-spin'
                                                                    : ''
                                                            }
                                                        />{' '}
                                                        {uploadingArtwork === kind
                                                            ? __('Uploading…', 'iarf-network')
                                                            : artworkActionLabel(
                                                                  kind,
                                                                  Boolean(artwork.url),
                                                              )}
                                                        <input
                                                            type="file"
                                                            accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml"
                                                            className="sr-only"
                                                            disabled={Boolean(uploadingArtwork)}
                                                            onChange={(event) => {
                                                                void uploadArtwork(
                                                                    kind,
                                                                    event.target.files?.[0],
                                                                );
                                                                event.target.value = '';
                                                            }}
                                                        />
                                                    </label>
                                                    {artwork.url && (
                                                        <label className="mt-3 block text-xs font-bold text-gray-500">
                                                            {__('Alternative text', 'iarf-network')}
                                                            <input
                                                                value={artwork.alt || ''}
                                                                onChange={(event) =>
                                                                    setDraft({
                                                                        ...draft,
                                                                        issuer_snapshot: {
                                                                            ...draft.issuer_snapshot,
                                                                            [kind]: {
                                                                                ...artwork,
                                                                                alt: event.target
                                                                                    .value,
                                                                            },
                                                                        },
                                                                    })
                                                                }
                                                                maxLength={250}
                                                                className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-xs font-normal text-gray-700"
                                                            />
                                                        </label>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                    <label className="text-xs font-bold text-gray-600 sm:col-span-2">
                                        {__('HTML', 'iarf-network')}
                                        <textarea
                                            rows={10}
                                            value={draft.template_html}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    template_html: event.target.value,
                                                })
                                            }
                                            spellCheck={false}
                                            className="mt-1 w-full rounded-lg border border-gray-300 p-3 font-mono text-xs"
                                        />
                                    </label>
                                    <label className="text-xs font-bold text-gray-600 sm:col-span-2">
                                        {__('Styles', 'iarf-network')}
                                        <textarea
                                            rows={7}
                                            value={draft.template_styles}
                                            onChange={(event) =>
                                                setDraft({
                                                    ...draft,
                                                    template_styles: event.target.value,
                                                })
                                            }
                                            spellCheck={false}
                                            className="mt-1 w-full rounded-lg border border-gray-300 p-3 font-mono text-xs"
                                        />
                                    </label>
                                </div>
                                <p className="mt-3 text-xs leading-5 text-gray-500">
                                    {interpolate(
                                        /* translators: the <code> tags mark token names that the template fills in. The token names are code and stay as written. */
                                        __(
                                            'Required tokens: <code>{{recipient_name}}</code> and <code>{{course_title}}</code>. Optional: issued_date, credential_label, issuer_name, issuer_website, issuer_logo, issuer_logo_url, issuer_signature, issuer_signature_url, signature_block, signatory_name, public_code, and verification_url.',
                                            'iarf-network',
                                        ),
                                        { code: <code /> },
                                    )}
                                </p>
                                <div className="mt-4 flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() => saveTemplateMutation.mutate()}
                                        disabled={saveTemplateMutation.isPending}
                                        className="inline-flex items-center gap-1.5 rounded-xl bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                                    >
                                        <Icon name="save" />{' '}
                                        {selectedId
                                            ? __('Save as new revision', 'iarf-network')
                                            : __('Create template', 'iarf-network')}
                                    </button>
                                    {selected?.status === 'draft' && (
                                        <button
                                            type="button"
                                            onClick={() => publishMutation.mutate()}
                                            disabled={publishMutation.isPending || dirty}
                                            className="inline-flex items-center gap-1.5 rounded-xl border border-emerald-200 px-4 py-2 text-sm font-bold text-emerald-700 disabled:opacity-50"
                                        >
                                            <Icon name="check-circle" />{' '}
                                            {__('Publish template', 'iarf-network')}
                                        </button>
                                    )}
                                    {selected?.status === 'draft' && dirty && (
                                        <p className="text-xs text-gray-500">
                                            {__(
                                                'Save the changes first. Publishing sends the saved revision.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    )}
                                    {selected?.status === 'published' && canSelectForCourse && (
                                        <button
                                            type="button"
                                            onClick={() => selectForCourseMutation.mutate()}
                                            disabled={
                                                selectedForCourse ||
                                                selectForCourseMutation.isPending
                                            }
                                            className="inline-flex items-center gap-1.5 rounded-xl border border-blue-200 px-4 py-2 text-sm font-bold text-primary disabled:opacity-50"
                                        >
                                            <Icon name="link" />{' '}
                                            {selectedForCourse
                                                ? __('Selected', 'iarf-network')
                                                : __('Use for this course', 'iarf-network')}
                                        </button>
                                    )}
                                </div>
                                {selected?.status === 'published' &&
                                    !canSelectForCourse &&
                                    !selectedForCourse && (
                                        <p className="mt-3 rounded-lg bg-blue-50 p-3 text-xs text-blue-900">
                                            {__(
                                                'A course manager can select this published template for the course profile.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    )}
                            </section>

                            <section className="overflow-hidden rounded-2xl border border-gray-200 bg-gray-100 shadow-inner">
                                <div className="flex items-center justify-between border-b border-gray-200 bg-white px-4 py-3">
                                    <div>
                                        <Heading
                                            as="h3"
                                            size="body"
                                            weight="bold"
                                            className="text-sm font-bold text-gray-800"
                                        >
                                            {__('Sandboxed preview', 'iarf-network')}
                                        </Heading>
                                        <p className="text-xs text-gray-500">
                                            {__(
                                                'Scripts, forms, popups, and parent access are disabled',
                                                'iarf-network',
                                            )}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setViewing({
                                                    title: __(
                                                        'Certificate preview',
                                                        'iarf-network',
                                                    ),
                                                    html: preview,
                                                    filename: 'certificate-preview.html',
                                                })
                                            }
                                            className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-700 hover:bg-gray-50"
                                        >
                                            {__('Open full size', 'iarf-network')}
                                        </button>
                                        <Icon name="shield-alt" className="text-emerald-600" />
                                    </div>
                                </div>
                                <iframe
                                    title={__('Certificate template preview', 'iarf-network')}
                                    sandbox=""
                                    srcDoc={preview}
                                    className="h-[700px] w-full border-0 bg-gray-50"
                                />
                            </section>
                        </div>
                    )}
                </main>
            </div>

            <section className="mt-8 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <Heading
                            as="h3"
                            size="subsection"
                            weight="bold"
                            className="text-lg font-bold text-gray-900"
                        >
                            {__('Issued credentials', 'iarf-network')}
                        </Heading>
                        <p className="mt-1 text-xs leading-5 text-gray-500">
                            {__(
                                'Normal issuance requires completion of the currently published rules. Overrides require an explicit reason.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <ParticipantPicker
                            courseId={course.id}
                            chosen={recipient}
                            label={__('Recipient', 'iarf-network')}
                            onChoose={setRecipient}
                        />
                        <label className="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-xs font-bold text-gray-600">
                            <input
                                type="checkbox"
                                checked={override}
                                onChange={(event) => setOverride(event.target.checked)}
                            />{' '}
                            {__('Override eligibility', 'iarf-network')}
                        </label>
                        {override && (
                            <input
                                value={reason}
                                onChange={(event) => setReason(event.target.value)}
                                placeholder={__('Required override reason', 'iarf-network')}
                                className="min-w-56 rounded-lg border border-amber-300 px-3 py-2 text-sm"
                            />
                        )}
                        <button
                            type="button"
                            onClick={() => issueMutation.mutate()}
                            disabled={
                                issueMutation.isPending ||
                                !recipient ||
                                (override && reason.trim().length < 5)
                            }
                            className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                        >
                            <Icon name="graduation-cap" /> {__('Issue', 'iarf-network')}
                        </button>
                    </div>
                </div>
                <div className="mt-5 overflow-x-auto">
                    {awards.length ? (
                        <table className="min-w-[760px] w-full text-left text-sm">
                            <thead className="bg-gray-50 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                <tr>
                                    <th className="px-3 py-2">{__('Recipient', 'iarf-network')}</th>
                                    <th className="px-3 py-2">
                                        {__('Credential', 'iarf-network')}
                                    </th>
                                    <th className="px-3 py-2">{__('Issued', 'iarf-network')}</th>
                                    <th className="px-3 py-2">{__('Code', 'iarf-network')}</th>
                                    <th className="px-3 py-2">{__('Status', 'iarf-network')}</th>
                                    <th className="px-3 py-2">
                                        <span className="sr-only">
                                            {__('Actions', 'iarf-network')}
                                        </span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {awards.map((award) => (
                                    <tr key={award.id}>
                                        <td className="px-3 py-3 font-bold text-gray-800">
                                            {award.recipient_name_snapshot ||
                                                __('Protected participant', 'iarf-network')}
                                        </td>
                                        <td className="px-3 py-3 capitalize text-gray-600">
                                            {award.credential_mode}
                                        </td>
                                        <td className="px-3 py-3 text-gray-500">
                                            {formatDateTime(award.issued_at)}
                                            {award.expires_at && (
                                                <span className="block text-xs text-gray-500">
                                                    {sprintf(
                                                        __('Expires on %s.', 'iarf-network'),
                                                        formatDateTime(award.expires_at),
                                                    )}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-3 py-3 font-mono text-xs text-gray-500">
                                            {award.public_code.slice(0, 10)}…
                                        </td>
                                        <td className="px-3 py-3">
                                            <span
                                                className={`rounded-full px-2 py-1 text-[11px] font-bold uppercase ${award.status === 'issued' ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700'}`}
                                            >
                                                {award.status}
                                            </span>
                                            {award.replaces_award_uuid && (
                                                <span className="mt-1 block text-xs text-gray-500">
                                                    {__(
                                                        'Replaces an earlier certificate.',
                                                        'iarf-network',
                                                    )}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-3 py-3 text-right">
                                            <button
                                                type="button"
                                                onClick={() => void openAward(award)}
                                                className="rounded-lg p-2 text-primary hover:bg-blue-50"
                                                aria-label={__('Open certificate', 'iarf-network')}
                                            >
                                                <Icon name="external-link-alt" />
                                            </button>
                                            {award.status === 'issued' && (
                                                <button
                                                    type="button"
                                                    onClick={async () => {
                                                        const revocationReason = await promptDialog(
                                                            {
                                                                title: __(
                                                                    'Revoke this certificate?',
                                                                    'iarf-network',
                                                                ),
                                                                message: __(
                                                                    'The public verification page will show this credential as revoked. Enter an audit reason of at least five characters.',
                                                                    'iarf-network',
                                                                ),
                                                                inputLabel: __(
                                                                    'Revocation reason',
                                                                    'iarf-network',
                                                                ),
                                                                placeholder: __(
                                                                    'Why is this credential being revoked?',
                                                                    'iarf-network',
                                                                ),
                                                                confirmLabel: __(
                                                                    'Revoke certificate',
                                                                    'iarf-network',
                                                                ),
                                                                required: true,
                                                                multiline: true,
                                                                tone: 'danger',
                                                            },
                                                        );
                                                        if (revocationReason === null) return;
                                                        if (revocationReason.trim().length < 5) {
                                                            toast.warning(
                                                                __(
                                                                    'Please provide a revocation reason of at least five characters.',
                                                                    'iarf-network',
                                                                ),
                                                            );
                                                            return;
                                                        }
                                                        revokeMutation.mutate({
                                                            awardId: award.id,
                                                            revocationReason:
                                                                revocationReason.trim(),
                                                        });
                                                    }}
                                                    className="rounded-lg p-2 text-red-500 hover:bg-red-50"
                                                    aria-label={__(
                                                        'Revoke certificate',
                                                        'iarf-network',
                                                    )}
                                                >
                                                    <Icon name="circle-exclamation" />
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    ) : awardsQuery.isLoadingError ? (
                        <LoadFailed
                            query={awardsQuery}
                            message={__(
                                'The certificates issued could not be loaded.',
                                'iarf-network',
                            )}
                        />
                    ) : !awardsQuery.isSuccess ? (
                        <div className="m-4 h-32 animate-pulse rounded-xl bg-gray-100" />
                    ) : (
                        <EmptyState
                            icon="graduation-cap"
                            title={__('No certificates issued', 'iarf-network')}
                            description={__(
                                'Eligible certificates can be issued automatically after completion or explicitly from this audited management surface.',
                                'iarf-network',
                            )}
                        />
                    )}
                </div>
            </section>

            {profileQuery.data?.credential_mode !== 'none' &&
                !profileQuery.data?.certificate_template_id && (
                    <div className="mt-5">
                        <Notice
                            tone="amber"
                            title={__(
                                'Choose a published certificate design before you publish the course.',
                                'iarf-network',
                            )}
                        >
                            {__(
                                'This course gives certificates, so it needs a design that is no longer a draft.',
                                'iarf-network',
                            )}
                        </Notice>
                    </div>
                )}
            {viewing && (
                <CertificateViewer
                    title={viewing.title}
                    html={viewing.html}
                    filename={viewing.filename}
                    onClose={() => setViewing(null)}
                />
            )}
        </div>
    );
}
