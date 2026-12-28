import { lazy, Suspense } from 'react';
import type { CourseTranslationInvitation } from '@/api';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import type { ContentLanguage, CourseDeliveryLevel, CourseLanguageAvailability } from '@/types';
import { languageName, normalizeLanguage } from '../translationLanguages';
import type { useTranslationInvitations } from '../useTranslationInvitations';
import type { useTranslationTargetCommands } from '../useTranslationTargetCommands';
import type { useTranslationTargetDraft } from '../useTranslationTargetDraft';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import TranslationAssigneeSelect from '../TranslationAssigneeSelect';

const TranslationTargetSettings = lazy(() =>
    loadChunkWithRecovery(() => import('../TranslationTargetSettings')),
);
const TranslationInvitationPanel = lazy(() =>
    loadChunkWithRecovery(() => import('../TranslationInvitationPanel')),
);

export type InviteForm = {
    inviteLanguage: string;
    setInviteLanguage: (language: string) => void;
    inviteExpiryHours: number;
    setInviteExpiryHours: (hours: number) => void;
    inviteSourceSubtitles: boolean;
    setInviteSourceSubtitles: (value: boolean) => void;
    sourceSubtitleInviteAvailable: boolean;
};

/** Course languages: adding one, inviting people to it and assigning it. */
export default function LanguageManagerDialog({
    canManage,
    sourceLanguage,
    targetLanguage,
    registry,
    configuredTargets,
    courseId,
    invitations,
    targetDraft,
    commands,
    invitationCommands,
    invite,
    switchTarget,
    onClose,
}: {
    canManage: boolean;
    sourceLanguage: string;
    targetLanguage: string;
    registry: ContentLanguage[];
    configuredTargets: CourseLanguageAvailability[];
    courseId: number;
    invitations: CourseTranslationInvitation[];
    targetDraft: ReturnType<typeof useTranslationTargetDraft>;
    commands: ReturnType<typeof useTranslationTargetCommands>;
    invitationCommands: ReturnType<typeof useTranslationInvitations>;
    invite: InviteForm;
    switchTarget: (language: string) => Promise<void>;
    onClose: () => void;
}) {
    const { targetEdits, updateTargetEdit, newTarget, updateNewTarget } = targetDraft;
    const {
        language: newTargetLanguage,
        delivery_level: deliveryLevel,
        translator_user_id: newTranslatorUserId,
        reviewer_user_id: newReviewerUserId,
    } = newTarget;
    const setNewTargetLanguage = (language: string) => updateNewTarget({ language });
    const setDeliveryLevel = (delivery_level: CourseDeliveryLevel) =>
        updateNewTarget({ delivery_level });
    const setNewTranslatorUserId = (translator_user_id: number) =>
        updateNewTarget({ translator_user_id });
    const setNewReviewerUserId = (reviewer_user_id: number) =>
        updateNewTarget({ reviewer_user_id });
    const { addTarget, saveTarget, removeTarget, isPending: isUpdatingTargets } = commands;
    const {
        inviteLanguage,
        setInviteLanguage,
        inviteExpiryHours,
        setInviteExpiryHours,
        inviteSourceSubtitles,
        setInviteSourceSubtitles,
        sourceSubtitleInviteAvailable,
    } = invite;
    const dialog = useModalDialog(onClose, { closeOnBackdrop: false });

    return (
        <div
            {...dialog.backdrop}
            className="fixed inset-0 z-[10080] flex items-center justify-center bg-slate-950/55 p-3 backdrop-blur-sm"
        >
            <div
                {...dialog.frame}
                aria-labelledby="language-manager-title"
                className="flex max-h-[92vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
            >
                <div className="flex items-start gap-3 border-b border-gray-200 bg-gradient-to-r from-indigo-50 via-white to-white p-5">
                    <span className="flex h-10 w-10 flex-none items-center justify-center rounded-xl bg-indigo-600 text-white">
                        <Icon name="globe" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            id="language-manager-title"
                            className="text-lg text-gray-950"
                        >
                            {__('Course languages', 'iarf-network')}
                        </Heading>
                        <p className="mt-0.5 text-sm text-gray-600">
                            {__(
                                'Choose what learners receive, then assign translation and review responsibility.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-2 text-gray-500 hover:bg-white hover:text-gray-700"
                        aria-label={__('Close language settings', 'iarf-network')}
                    >
                        <Icon name="xmark" />
                    </button>
                </div>

                <div className="min-h-0 flex-1 overflow-y-auto p-5">
                    <div className="mb-5 rounded-xl border border-blue-100 bg-blue-50/60 px-4 py-3 text-xs leading-5 text-blue-950">
                        <span className="font-bold">
                            {__('Learner language rule:', 'iarf-network')}
                        </span>{' '}
                        {__(
                            'a target can publish as soon as at least one complete session or occurrence is learner-ready. A session without recording media can be text-only; a recorded session needs every source recording localized with at least subtitles or dubbed audio. A dubbed target still requires dubbing. Translated materials remain linked to their exact source-file versions.',
                            'iarf-network',
                        )}
                    </div>
                    {canManage && (
                        <section className="mb-6 rounded-xl border border-dashed border-indigo-200 bg-indigo-50/40 p-4">
                            <div className="mb-3 text-sm font-bold text-indigo-950">
                                {__('Add a target language', 'iarf-network')}
                            </div>
                            <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
                                <label className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                    {__('Language', 'iarf-network')}
                                    <select
                                        value={newTargetLanguage}
                                        onChange={(event) =>
                                            setNewTargetLanguage(event.target.value)
                                        }
                                        className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium normal-case tracking-normal text-gray-900"
                                    >
                                        <option value="">
                                            {__('Choose language…', 'iarf-network')}
                                        </option>
                                        {registry
                                            .filter(
                                                (language) =>
                                                    normalizeLanguage(language) !==
                                                        sourceLanguage &&
                                                    (normalizeLanguage(language) ===
                                                        newTargetLanguage ||
                                                        !configuredTargets.some(
                                                            (entry) =>
                                                                normalizeLanguage(entry) ===
                                                                normalizeLanguage(language),
                                                        )),
                                            )
                                            .map((language) => (
                                                <option
                                                    key={normalizeLanguage(language)}
                                                    value={normalizeLanguage(language)}
                                                >
                                                    {languageName(language)}
                                                </option>
                                            ))}
                                    </select>
                                </label>
                                <label className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                    {__('Learner delivery', 'iarf-network')}
                                    <select
                                        value={deliveryLevel}
                                        onChange={(event) =>
                                            setDeliveryLevel(
                                                event.target.value as CourseDeliveryLevel,
                                            )
                                        }
                                        className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium normal-case tracking-normal text-gray-900"
                                    >
                                        <option value="text">
                                            {__('Translated text', 'iarf-network')}
                                        </option>
                                        <option value="subtitled">
                                            {__('Text + subtitles', 'iarf-network')}
                                        </option>
                                        <option value="dubbed">
                                            {__('Text + dubbed audio', 'iarf-network')}
                                        </option>
                                    </select>
                                </label>
                                <TranslationAssigneeSelect
                                    courseId={courseId}
                                    label={__('Translator', 'iarf-network')}
                                    value={newTranslatorUserId}
                                    onChange={setNewTranslatorUserId}
                                    emptyLabel={__('Unassigned', 'iarf-network')}
                                    enabled={canManage}
                                />
                                <TranslationAssigneeSelect
                                    courseId={courseId}
                                    label={__('Reviewer', 'iarf-network')}
                                    value={newReviewerUserId}
                                    onChange={setNewReviewerUserId}
                                    emptyLabel={__('Unassigned', 'iarf-network')}
                                    enabled={canManage}
                                />
                            </div>
                            <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                                <p className="text-xs leading-4 text-indigo-800">
                                    {__(
                                        'The delivery level is an honest publication promise. Subtitled and dubbed targets cannot publish until their required ready media exists.',
                                        'iarf-network',
                                    )}
                                </p>
                                <button
                                    type="button"
                                    onClick={() => void addTarget()}
                                    disabled={!newTargetLanguage || isUpdatingTargets}
                                    className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-bold text-white shadow-sm disabled:opacity-40"
                                >
                                    {isUpdatingTargets
                                        ? __('Adding…', 'iarf-network')
                                        : __('Add language', 'iarf-network')}
                                </button>
                            </div>
                        </section>
                    )}

                    {canManage && (
                        <Suspense
                            fallback={
                                <div role="status">
                                    {__('Loading invitations…', 'iarf-network')}
                                </div>
                            }
                        >
                            <TranslationInvitationPanel
                                configuredTargets={configuredTargets}
                                registry={registry}
                                inviteLanguage={inviteLanguage}
                                setInviteLanguage={setInviteLanguage}
                                inviteExpiryHours={inviteExpiryHours}
                                setInviteExpiryHours={setInviteExpiryHours}
                                inviteSourceSubtitles={inviteSourceSubtitles}
                                setInviteSourceSubtitles={setInviteSourceSubtitles}
                                sourceSubtitleInviteAvailable={sourceSubtitleInviteAvailable}
                                copyableInvitation={invitationCommands.copyableInvitation}
                                manualInvitationCopy={invitationCommands.manualInvitationCopy}
                                isCreatingInvitation={invitationCommands.isCreatingInvitation}
                                isRevokingInvitation={invitationCommands.isRevokingInvitation}
                                createInvitation={invitationCommands.createInvitation}
                                revokeInvitation={invitationCommands.revokeInvitation}
                                copyInvitationLink={invitationCommands.copyInvitationLink}
                                discardInvitation={invitationCommands.discardInvitation}
                                invitations={invitations}
                                courseId={courseId}
                            />
                        </Suspense>
                    )}

                    <Suspense
                        fallback={
                            <div role="status">
                                {__('Loading language settings…', 'iarf-network')}
                            </div>
                        }
                    >
                        <TranslationTargetSettings
                            configuredTargets={configuredTargets}
                            registry={registry}
                            courseId={courseId}
                            targetLanguage={targetLanguage}
                            targetEdits={targetEdits}
                            canManage={canManage}
                            isPending={isUpdatingTargets}
                            updateTargetEdit={updateTargetEdit}
                            switchTarget={switchTarget}
                            saveTarget={saveTarget}
                            removeTarget={removeTarget}
                        />
                    </Suspense>
                    {!configuredTargets.length && (
                        <div className="rounded-xl border border-dashed border-gray-300 p-10 text-center text-sm text-gray-500">
                            {__(
                                'No target languages yet. Add the first one above.',
                                'iarf-network',
                            )}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
