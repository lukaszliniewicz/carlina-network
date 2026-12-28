import type {
    ContactOfficial,
    ContactOfficialView,
    ContactStewardView,
} from '../../../api/groupContacts.ts';
import { __, sprintf } from '../../../shared/i18n/wordpress.ts';
import { formatLocalDateTime } from './contactDates.ts';

const KEY_CONSTANT = 'IARF_GROUP_CONTACTS_HMAC_KEY';

/** What a condition means and what to do about it, in the administrator's terms. */
export function conditionText(code: string, providerName: string): string {
    switch (code) {
        case 'contacts_unavailable':
            return __(
                'Contacts are switched off for the site. Switch them on in Admin > Contacts.',
                'iarf-network',
            );
        case 'schema_not_current':
            return __('The contacts tables are not up to date.', 'iarf-network');
        case 'provider_missing':
            return providerName
                ? sprintf(
                      /* translators: %s: the name of a source of official records. */
                      __(
                          '%s is not active on this site. Nothing is changed until it is back.',
                          'iarf-network',
                      ),
                      providerName,
                  )
                : __('No source of official records is active on this site.', 'iarf-network');
        case 'group_public':
            return __(
                'The group is public. Make it private or hidden in its settings: while it holds official records, its membership decides who can see them.',
                'iarf-network',
            );
        case 'group_has_parent':
            return __(
                'The group sits under another group. Remove the parent in its settings, so that nobody reaches official records through the group above.',
                'iarf-network',
            );
        case 'include_inherited':
            return __(
                'The group’s contacts count members inherited from groups above it. Turn that off in the group’s contacts settings.',
                'iarf-network',
            );
        case 'key_not_dedicated':
            return sprintf(
                /* translators: %s: the name of a configuration constant. */
                __(
                    'Erased people are kept out with a key derived from the site’s salts, which stops matching if the salts change. Define %s in wp-config.php first.',
                    'iarf-network',
                ),
                KEY_CONSTANT,
            );
        case 'suppression_off':
            return __(
                'Keeping erased people out is switched off. Switch it on in Admin > Contacts.',
                'iarf-network',
            );
        case 'group_contacts_off':
            return __(
                'The group has not turned contacts on. Official records are kept, but nobody in the group sees them until a group admin turns contacts on.',
                'iarf-network',
            );
        default:
            return code;
    }
}

/** One sentence on where keeping in step stands. */
export function reconcileText(official: NonNullable<ContactOfficialView['official']>): string {
    const { reconcile, provider_name: provider } = official;
    switch (reconcile.status) {
        case 'provider_unavailable':
            return sprintf(
                /* translators: %s: the name of a source of official records. */
                __(
                    '%s could not be read at the last attempt. Nothing was changed; it will try again by itself.',
                    'iarf-network',
                ),
                provider,
            );
        case 'provider_missing':
            return conditionText('provider_missing', provider);
        case 'unknown_scopes':
            return sprintf(
                /* translators: %s: the name of a source of official records. */
                __(
                    'Some of the chosen categories no longer exist in %s. Records are still added and updated, but none is removed until the categories are corrected below.',
                    'iarf-network',
                ),
                provider,
            );
        case 'empty_answer':
            return sprintf(
                /* translators: %s: the name of a source of official records. */
                __(
                    '%s answered with no records at all, while the group holds some. Nothing was removed. Check the categories below.',
                    'iarf-network',
                ),
                provider,
            );
        case '':
            return __(
                'The group is being filled in the background. It can take a few minutes.',
                'iarf-network',
            );
        default:
            if (reconcile.due || reconcile.status === 'incomplete')
                return __(
                    'Catching up: some records are still to be brought in or updated.',
                    'iarf-network',
                );
            return reconcile.reconciled_at
                ? sprintf(
                      /* translators: %s: a date and time. */
                      __('Up to date. Last checked %s.', 'iarf-network'),
                      formatLocalDateTime(reconcile.reconciled_at),
                  )
                : __('Up to date.', 'iarf-network');
    }
}

/** The fields the official source owns on this record while it is linked; none otherwise. */
export function ownedFields(
    record: { official?: ContactOfficial | null } | null | undefined,
): string[] {
    return record?.official?.status === 'linked' ? record.official.owned : [];
}

/** One line under a record's name on how it relates to the official source. */
export function officialStatusText(official: ContactOfficial): string {
    if (official.status === 'departed')
        return __(
            'No longer shared with this group. Restoring it keeps the name and the group’s own notes and history, without the official details.',
            'iarf-network',
        );
    if (official.status === 'remembered')
        return __('Once shared from the official records; now the group’s own.', 'iarf-network');
    if ((official.writable ?? []).length > 0)
        return __(
            'Its details are kept in step with the official record. When you change them here, the official record changes too.',
            'iarf-network',
        );
    return __(
        'Its details are kept in step with the official record and are changed there, not here.',
        'iarf-network',
    );
}

/** For stewards: one short sentence on whether the group's official records are up to date. */
export function stewardStatusText(
    view: Pick<ContactStewardView, 'provider_name' | 'reconcile'>,
): string {
    const { reconcile } = view;
    if (reconcile.status === 'provider_unavailable' || reconcile.status === 'provider_missing')
        return sprintf(
            /* translators: %s: the name of a source of official records. */
            __('%s could not be read just now; nothing was changed.', 'iarf-network'),
            view.provider_name,
        );
    if (reconcile.status === '' || reconcile.due || reconcile.status === 'incomplete')
        return __('Some changes are still on their way.', 'iarf-network');
    return reconcile.reconciled_at
        ? sprintf(
              /* translators: %s: a date and time. */
              __('Last checked %s.', 'iarf-network'),
              formatLocalDateTime(reconcile.reconciled_at),
          )
        : '';
}
