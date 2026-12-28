import { useState } from 'react';
import type { CourseTranslationInvitation } from '@/api';
import type { ContentLanguage, CourseLanguageAvailability } from '@/types';
import { Heading } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { normalizeLanguage, languageName } from './translationLanguages';
import type { useTranslationInvitations } from './useTranslationInvitations';
import { displayLocale } from '@/shared/i18n/locale';
import { formatStoredUtcTime } from '@/features/lms/utils/storedUtcTime';
import { confirmDialog } from '@/shared/feedback';
import { localCalendarDate } from '@/shared/utils/calendarDates';
import TranslationAssigneeSelect from './TranslationAssigneeSelect';

const ACCESS_UNTIL_MAX = localCalendarDate(new Date(Date.now() + 365 * 86400000));

type Props = ReturnType<typeof useTranslationInvitations> & {
    configuredTargets: CourseLanguageAvailability[];
    registry: ContentLanguage[];
    inviteLanguage: string;
    setInviteLanguage: (value: string) => void;
    inviteExpiryHours: number;
    setInviteExpiryHours: (value: number) => void;
    inviteSourceSubtitles: boolean;
    setInviteSourceSubtitles: (value: boolean) => void;
    sourceSubtitleInviteAvailable: boolean;
    invitations: CourseTranslationInvitation[];
    courseId: number;
};

export default function TranslationInvitationPanel({
    configuredTargets,
    registry,
    inviteLanguage,
    setInviteLanguage,
    inviteExpiryHours,
    setInviteExpiryHours,
    inviteSourceSubtitles,
    setInviteSourceSubtitles,
    sourceSubtitleInviteAvailable,
    copyableInvitation,
    manualInvitationCopy,
    isCreatingInvitation,
    isRevokingInvitation,
    createInvitation,
    revokeInvitation,
    copyInvitationLink,
    discardInvitation,
    invitations,
    courseId,
}: Props) {
    const [recipientUserId, setRecipientUserId] = useState(0);
    const [accessUntil, setAccessUntil] = useState('');
    /** Revoking a claimed invitation ends a working translator's access, so it asks first. */
    const revokeOne = async (invitation: CourseTranslationInvitation) => {
        if ('claimed' !== invitation.status) {
            revokeInvitation(invitation.id);
            return;
        }
        const languageEntry = registry.find(
            (candidate) => normalizeLanguage(candidate) === invitation.language,
        );
        const language = languageEntry
            ? languageName(languageEntry)
            : invitation.language.toUpperCase();
        const confirmed = await confirmDialog({
            title: __('Revoke this translator invitation?', 'iarf-network'),
            message: invitation.recipient_name
                ? sprintf(
                      /* translators: 1: the translator's name, 2: the language they translate into. */
                      __(
                          '%1$s loses access to the %2$s translation at once. A new invitation is needed to bring them back.',
                          'iarf-network',
                      ),
                      invitation.recipient_name,
                      language,
                  )
                : sprintf(
                      /* translators: %s: the language the translator works in. */
                      __(
                          'The translator loses access to the %s translation at once. A new invitation is needed to bring them back.',
                          'iarf-network',
                      ),
                      language,
                  ),
            confirmLabel: __('Revoke access', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) revokeInvitation(invitation.id);
    };
    return (
        <section
            className="mb-6 rounded-xl border border-blue-200 bg-blue-50/40 p-4"
            aria-labelledby="translator-invitations-title"
        >
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <Heading
                        as="h3"
                        size="widget"
                        weight="bold"
                        id="translator-invitations-title"
                        className="text-sm font-bold text-blue-950"
                    >
                        {__('Translator invitation', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 max-w-2xl text-xs leading-5 text-blue-900">
                        {__(
                            'Create a single-use link for one target language, for one named person. Only that person can claim it. Claiming it grants draft translation access only, until the access end date; it does not replace the assigned translator or grant course management.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <span className="rounded-full bg-white px-2 py-1 text-[11px] font-bold uppercase tracking-wide text-blue-700">
                    {inviteSourceSubtitles
                        ? __('Translation + source subtitle', 'iarf-network')
                        : __('Text & subtitle drafts', 'iarf-network')}
                </span>
            </div>
            <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                    {__('Language', 'iarf-network')}
                    <select
                        aria-label={__('Invitation target language', 'iarf-network')}
                        value={inviteLanguage}
                        onChange={(event) => setInviteLanguage(event.target.value)}
                        className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium normal-case tracking-normal text-gray-900"
                    >
                        <option value="">{__('Choose target…', 'iarf-network')}</option>
                        {configuredTargets.map((entry) => {
                            const language = normalizeLanguage(entry);
                            const languageEntry = registry.find(
                                (candidate) => normalizeLanguage(candidate) === language,
                            );
                            return (
                                <option key={language} value={language}>
                                    {languageEntry
                                        ? languageName(languageEntry)
                                        : language.toUpperCase()}
                                </option>
                            );
                        })}
                    </select>
                </label>
                <label className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                    {__('Expires', 'iarf-network')}
                    <select
                        aria-label={__('Invitation expiry', 'iarf-network')}
                        value={inviteExpiryHours}
                        onChange={(event) => setInviteExpiryHours(Number(event.target.value))}
                        className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium normal-case tracking-normal text-gray-900"
                    >
                        <option value={24}>{__('24 hours', 'iarf-network')}</option>
                        <option value={72}>{__('3 days', 'iarf-network')}</option>
                        <option value={168}>{__('7 days', 'iarf-network')}</option>
                    </select>
                </label>
                <TranslationAssigneeSelect
                    courseId={courseId}
                    label={__('Invited person', 'iarf-network')}
                    value={recipientUserId}
                    onChange={setRecipientUserId}
                    emptyLabel={__('Choose person…', 'iarf-network')}
                />
                <label className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
                    {__('Access until', 'iarf-network')}
                    <input
                        type="date"
                        max={ACCESS_UNTIL_MAX}
                        aria-label={__('Invitation access until', 'iarf-network')}
                        value={accessUntil}
                        onChange={(event) => setAccessUntil(event.target.value)}
                        className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium normal-case tracking-normal text-gray-900"
                    />
                </label>
                <div className="flex items-end">
                    <button
                        type="button"
                        onClick={() =>
                            createInvitation(
                                inviteLanguage,
                                inviteExpiryHours,
                                inviteSourceSubtitles,
                                recipientUserId,
                                accessUntil,
                            )
                        }
                        disabled={!inviteLanguage || !recipientUserId || isCreatingInvitation}
                        className="w-full rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                    >
                        {isCreatingInvitation
                            ? __('Creating…', 'iarf-network')
                            : __('Create invitation', 'iarf-network')}
                    </button>
                </div>
            </div>
            <label className="mt-3 flex items-start gap-2 text-xs leading-4 text-gray-700">
                <input
                    type="checkbox"
                    checked
                    readOnly
                    className="mt-0.5"
                    aria-label={__('Grant target translation draft access', 'iarf-network')}
                />
                <span>
                    {__(
                        'Grant target-language text and subtitle draft access. The course manager applies translated subtitles and publishes the results.',
                        'iarf-network',
                    )}
                </span>
            </label>
            {sourceSubtitleInviteAvailable && (
                <label className="mt-2 flex items-start gap-2 text-xs leading-4 text-gray-700">
                    <input
                        type="checkbox"
                        checked={inviteSourceSubtitles}
                        onChange={(event) => setInviteSourceSubtitles(event.target.checked)}
                        className="mt-0.5"
                        aria-label={__('Grant source subtitle replacement access', 'iarf-network')}
                    />
                    <span>
                        <strong>
                            {__('Also allow source subtitle replacement.', 'iarf-network')}
                        </strong>{' '}
                        {__(
                            'This permits only canonical VTT/SRT replacement for this course through the selected target-language grant. It cannot change canonical text, review/publish state, recordings, providers, or other course settings.',
                            'iarf-network',
                        )}
                    </span>
                </label>
            )}
            {copyableInvitation && (
                <div
                    className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-950"
                    role="status"
                >
                    {manualInvitationCopy && (
                        <label className="w-full font-bold">
                            {__('Invitation link', 'iarf-network')}
                            <input
                                aria-label={__(
                                    'Invitation link for manual copying',
                                    'iarf-network',
                                )}
                                readOnly
                                onFocus={(event) => event.currentTarget.select()}
                                value={copyableInvitation.link}
                                className="mt-1 block w-full rounded border border-amber-300 bg-white px-2 py-2 font-mono text-xs font-normal"
                            />
                        </label>
                    )}
                    <span>
                        {sprintf(
                            /* translators: 1: target language code, upper case. */
                            __(
                                'New %1$s invitation ready. Copy it now; its secret will not be shown again.',
                                'iarf-network',
                            ),
                            copyableInvitation.language.toUpperCase(),
                        )}
                    </span>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={() => void copyInvitationLink()}
                            className="rounded-md bg-amber-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-amber-800"
                        >
                            {__('Copy invitation link', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={discardInvitation}
                            className="rounded-md border border-amber-300 px-3 py-1.5 text-xs font-bold text-amber-900 hover:bg-amber-100"
                        >
                            {__('Discard', 'iarf-network')}
                        </button>
                    </div>
                </div>
            )}
            {invitations.length > 0 && (
                <ul
                    className="mt-4 divide-y divide-blue-100 rounded-lg border border-blue-100 bg-white"
                    aria-label={__('Translator invitation status', 'iarf-network')}
                >
                    {invitations.map((invitation) => (
                        <li
                            key={invitation.id}
                            className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                        >
                            <span className="font-bold text-gray-900">
                                {invitation.language.toUpperCase()}{' '}
                                <span className="ml-1 font-medium text-gray-500">
                                    · {invitation.status}
                                    {'pending' === invitation.status && (
                                        <>
                                            {' '}
                                            {sprintf(
                                                /* translators: 1: link expiry date and time. */
                                                __('· Link expires %1$s', 'iarf-network'),
                                                formatStoredUtcTime(
                                                    invitation.expires_at,
                                                    displayLocale(),
                                                ) ?? invitation.expires_at,
                                            )}
                                        </>
                                    )}
                                    {'claimed' === invitation.status && invitation.access_until && (
                                        <>
                                            {' '}
                                            {sprintf(
                                                /* translators: 1: access end date and time. */
                                                __('· Access until %1$s', 'iarf-network'),
                                                new Date(
                                                    `${invitation.access_until.replace(' ', 'T')}Z`,
                                                ).toLocaleString(displayLocale()),
                                            )}
                                        </>
                                    )}
                                    {invitation.recipient_name &&
                                        sprintf(
                                            /* translators: 1: invited person's display name. */
                                            __('· for %1$s', 'iarf-network'),
                                            invitation.recipient_name,
                                        )}
                                    {invitation.open_link && (
                                        <> · {__('Open link, no end date', 'iarf-network')}</>
                                    )}
                                </span>
                            </span>
                            {['pending', 'claimed'].includes(invitation.status) && (
                                <button
                                    type="button"
                                    onClick={() => void revokeOne(invitation)}
                                    disabled={isRevokingInvitation}
                                    className="rounded-md border border-red-200 px-2.5 py-1 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                                >
                                    {__('Revoke', 'iarf-network')}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
