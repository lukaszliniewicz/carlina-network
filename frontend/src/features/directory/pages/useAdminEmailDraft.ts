import { useState } from 'react';
import type { AdminEmailSettings } from '@/api';

const clone = (settings: AdminEmailSettings): AdminEmailSettings =>
    JSON.parse(JSON.stringify(settings));
const editableFingerprint = (settings: AdminEmailSettings) =>
    JSON.stringify([
        settings.schema_version,
        [
            settings.brand.organisation_name,
            settings.brand.legal_name,
            settings.brand.postal_address,
            settings.brand.logo_url,
            settings.brand.support_email,
            settings.brand.preference_center_url,
        ],
        Object.keys(settings.identities)
            .sort()
            .map((key) => [
                key,
                settings.identities[key].from_name,
                settings.identities[key].from_address,
                settings.identities[key].fixed_reply_to,
                settings.identities[key].list_id,
            ]),
        Object.keys(settings.streams)
            .sort()
            .map((key) => [
                key,
                settings.streams[key].identity,
                settings.streams[key].transport,
                settings.streams[key].enabled,
            ]),
    ]);
/** Diagnostics are not settings; host locks are part of the observed save boundary. */
export const emailSettingsSourceFingerprint = (settings: AdminEmailSettings) =>
    JSON.stringify([
        editableFingerprint(settings),
        settings.revision ?? null,
        Object.keys(settings.locks || {})
            .sort()
            .map((key) => [key, settings.locks[key]]),
    ]);
const fromSettings = (settings: AdminEmailSettings) => ({
    baseline: clone(settings),
    values: clone(settings),
});

export function useAdminEmailDraft(settings: AdminEmailSettings) {
    const [draft, setDraft] = useState(() => fromSettings(settings));
    const dirty = editableFingerprint(draft.values) !== editableFingerprint(draft.baseline);
    const changed =
        emailSettingsSourceFingerprint(settings) !== emailSettingsSourceFingerprint(draft.baseline);
    // Follow settings refreshes only while clean; diagnostic-only changes leave
    // the draft and its original settings snapshot together.
    if (!dirty && changed) setDraft(fromSettings(settings));
    return {
        values: draft.values,
        dirty,
        stale: dirty && changed,
        update: (values: AdminEmailSettings) => setDraft((current) => ({ ...current, values })),
        reloadLatest: () => setDraft(fromSettings(settings)),
        acknowledge: (saved: AdminEmailSettings) => setDraft(fromSettings(saved)),
    };
}
