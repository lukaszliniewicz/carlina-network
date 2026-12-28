import ProfileAppAvailability from '@/features/directory/components/ProfileAppAvailability';
import { getSelectedProfileApps } from '@/features/directory/components/profileContactApps';
import SafeHtml from '@/shared/components/SafeHtml';
import { __ } from '@/shared/i18n/wordpress';
import type { XProfileField, XProfileFieldValue } from '@/api';
import { countryName } from '@/shared/i18n/countryNames';
import { answerAddress, answerText } from '../profile/memberFields';

interface XProfileFieldDisplayProps {
    field: XProfileField;
    allFields?: XProfileField[];
}

const fieldValueToText = (value: XProfileFieldValue): string => {
    if (Array.isArray(value)) return value.join(', ');
    return value === null ? '' : String(value);
};

const fieldValueToList = (value: XProfileFieldValue): string[] => {
    if (Array.isArray(value)) return value.map(String);
    return value === null || value === '' ? [] : [String(value)];
};

export const XProfileFieldDisplay = ({ field }: XProfileFieldDisplayProps) => {
    // 1. Handle Empty Values
    if (
        field.value === null ||
        field.value === undefined ||
        field.value === '' ||
        (Array.isArray(field.value) && field.value.length === 0)
    ) {
        return <span className="text-muted italic">{__('Not provided', 'iarf-network')}</span>;
    }

    // 2. Handle Telephone
    if (field.type === 'telephone') {
        const rawNum = fieldValueToText(field.value).replace(/<[^>]*>?/gm, '');
        return (
            <a href={`tel:${rawNum}`} className="text-primary hover:underline">
                {rawNum}
            </a>
        );
    }

    // 2b. Handle declared contact apps. These are availability indicators, not
    // destinations: a phone number alone cannot safely identify a user on an
    // external service.
    if (field.semantic_role === 'apps' || (!field.field_key && field.name === 'Apps')) {
        const apps = getSelectedProfileApps(field);
        return apps.length > 0 ? <ProfileAppAvailability apps={apps} /> : null;
    }

    // 2c. A country in the reader's language, as on the profile header and directory cards.
    // English and unknown values keep the stored text and render as before.
    if (field.semantic_role === 'country' || (!field.semantic_role && field.name === 'Country')) {
        const stored = fieldValueToList(field.value).map((item) =>
            item.replace(/<[^>]*>?/gm, '').trim(),
        );
        const shown = stored.map((item) => countryName(item));
        if (shown.some((name, index) => name !== stored[index])) {
            return <span>{shown.join(', ')}</span>;
        }
    }

    // 3. Handle URLs
    if (field.type === 'url') {
        const address = answerAddress(field);
        if (!address) return <span className="break-all">{answerText(field)}</span>;
        return (
            <a
                href={address.href}
                target="_blank"
                rel="nofollow ugc noopener"
                className="break-all text-primary underline"
            >
                {address.href.replace(/^https?:\/\//, '').replace(/\/$/, '')}
            </a>
        );
    }

    // 4. Handle Arrays (Checkboxes / MultiSelects)
    // The API fix might make field.value an array, or BP might return a comma-sep string
    if (Array.isArray(field.value)) {
        const shown = Array.isArray(field.display_value) ? field.display_value : field.value;
        return <span>{shown.join(', ')}</span>;
    }

    // 4b. A choice answer in the reader's language (plain text)
    if (typeof field.display_value === 'string' && field.display_value !== '') {
        return <span>{field.display_value}</span>;
    }

    // 5. Handle Rich Text / Textarea
    if (field.type === 'textarea' || field.type === 'wp-biography') {
        return (
            <SafeHtml
                as="div"
                className="prose prose-sm max-w-none text-gray-800 break-words"
                html={fieldValueToText(field.value)}
            />
        );
    }

    return <SafeHtml html={fieldValueToText(field.value)} policy="inline" />;
};
