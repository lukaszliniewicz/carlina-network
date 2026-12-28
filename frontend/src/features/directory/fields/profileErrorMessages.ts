import { __ } from '@/shared/i18n/wordpress';

/** The app's sentence for a refused profile value, by the code the server gives beside it. */
export function profileFieldSentence(code: string | undefined): string {
    switch (code) {
        case 'profile_field_unavailable':
            return __('This field is unavailable.', 'iarf-network');
        case 'profile_field_type_unsupported':
            return __('This field type is not supported for editing.', 'iarf-network');
        case 'profile_field_required':
            return __('This field is required.', 'iarf-network');
        case 'profile_date_invalid':
            return __('Enter a valid calendar date.', 'iarf-network');
        case 'profile_constraint_invalid':
            return __('This value does not meet the field constraints.', 'iarf-network');
        case 'profile_email_invalid':
            return __('Enter a valid email address.', 'iarf-network');
        case 'profile_option_invalid':
            return __('Choose a configured option.', 'iarf-network');
        case 'profile_visibility_invalid':
            return __('Choose a configured visibility level.', 'iarf-network');
        case 'profile_link_unknown_type':
            return __('This link type is unavailable.', 'iarf-network');
        case 'profile_link_too_long':
            return __('This link is too long.', 'iarf-network');
        case 'profile_link_empty':
            return __('Enter a link.', 'iarf-network');
        case 'profile_link_scheme_not_allowed':
            return __('Enter an http or https address.', 'iarf-network');
        case 'profile_link_credentials':
            return __('Enter a link without a user name or password.', 'iarf-network');
        case 'profile_link_wrong_host':
            return __('Enter an address for this service.', 'iarf-network');
        case 'profile_link_ip_address':
        case 'profile_link_local_host':
            return __('Enter a public web address.', 'iarf-network');
        case 'profile_link_full_address_required':
            return __('Enter the full address for this service.', 'iarf-network');
        case 'profile_link_invalid_checksum':
            return __('Enter a valid ORCID iD.', 'iarf-network');
        case 'profile_link_idn_unavailable':
            return __(
                'Web addresses with accented or non-Latin letters cannot be checked right now.',
                'iarf-network',
            );
        case '':
        case 'profile_link_invalid_input':
        case 'profile_link_invalid_characters':
        case 'profile_link_contains_spaces':
        case 'profile_link_missing_host':
        case 'profile_link_invalid_host':
        case 'profile_link_invalid_port':
        case 'profile_link_missing_identifier':
        case 'profile_link_invalid_identifier':
            return __('Enter a valid link for this field.', 'iarf-network');
        default:
            return __('Enter a valid value for this field.', 'iarf-network');
    }
}

/** The app's sentence for a refused profile save, by the error code of the response. */
export function profileRequestSentences(): Record<string, string> {
    return {
        profile_values_conflict: __(
            'Profile fields changed. Reload the profile before saving.',
            'iarf-network',
        ),
        profile_values_unavailable: __(
            'Profile values are unavailable. Please try again.',
            'iarf-network',
        ),
        profile_values_invalid: __('Check the highlighted fields.', 'iarf-network'),
        profile_owner_unavailable: __('The profile owner is unavailable.', 'iarf-network'),
        rest_forbidden: __('You cannot edit this profile.', 'iarf-network'),
    };
}
