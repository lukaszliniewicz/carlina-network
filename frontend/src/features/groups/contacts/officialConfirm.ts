import { confirmDialog } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';

/**
 * Taking a record out of the group, in the words the single record has always used. A record from a
 * source of official records is named with its source; a record a steward included is not.
 */
export const confirmRemoveFromGroup = (providerName = '') =>
    confirmDialog({
        title: __('Remove from this group?', 'iarf-network'),
        message: providerName
            ? sprintf(
                  /* translators: %s: the name of a source of official records, such as "IARF records". */
                  __(
                      'The group stops holding this record and its copy goes to the trash as no longer shared. %s keeps the record. A manager can restore the copy as the group’s own within 30 days.',
                      'iarf-network',
                  ),
                  providerName,
              )
            : __(
                  'The group stops holding this record and its copy goes to the trash as no longer shared. A manager can restore the copy as the group’s own within 30 days.',
                  'iarf-network',
              ),
        confirmLabel: __('Remove', 'iarf-network'),
    });

/** Opening a record to the people who can see the group's contacts. */
export const confirmIncludeRecord = () =>
    confirmDialog({
        title: __('Include this record in the group?', 'iarf-network'),
        message: __(
            'People who can see the group’s contacts will be able to see this record and its history.',
            'iarf-network',
        ),
        confirmLabel: __('Include', 'iarf-network'),
    });

/** Approving a request to include a record in the group. */
export const confirmApproveRequest = () =>
    confirmDialog({
        title: __('Approve this request?', 'iarf-network'),
        message: __(
            'The record is included in the group, and the group keeps it until someone stops including it.',
            'iarf-network',
        ),
        confirmLabel: __('Approve', 'iarf-network'),
    });
